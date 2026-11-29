<?php

/*
    CLD: 2026-11-25T14:00:00+02:00: the Slack message trigger receiving events (/trigger/slack/<token>, NodeTriggerSlack): Slack POSTs JSON, signed with the app's signing secret
    (X-Slack-Signature, X-Slack-Request-Timestamp; the trigger's credential holds it):
	url_verification  Slack checks the address when it is entered (Event Subscriptions): its challenge answered
	event_callback    a message event (message, app_mention): a run of the published version when it is for the app (NodeTriggerSlack::startMessage), each message once
	                  (Slack retries an answer that took over 3 s; a mention comes as app_mention and as message)
    Anything else is answered 200 and starts nothing (Slack retries other answers, and turns the events off after many failures)
*/

namespace controllers\triggers;

use \models\node\NodeTriggerSlack;

trait Slack {

    protected function slackReceive($req, $resp, $type) {
	[ $entry, $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
	$cred = \models\Credential::findFor($wf, (string)($cfg['credential'] ?? ''), 'slack');
	if (!$cred)
	    $this->refuse(409, 'The trigger\'s Slack credential is no longer available');
	if (trim((string)$cred->signingSecret) === '')
	    $this->refuse(401, 'Unauthorized (the credential has no signing secret)');
	if (!\util\vendor\Slack::verify($raw, (string)($_SERVER['HTTP_X_SLACK_REQUEST_TIMESTAMP'] ?? ''), (string)($_SERVER['HTTP_X_SLACK_SIGNATURE'] ?? ''), trim((string)$cred->signingSecret)))
	    $this->refuse(401, 'Unauthorized (the signature does not match the signing secret, or the request is older than 5 minutes)');
	$data = $this->json($raw);

	if (($data['type'] ?? '') === 'url_verification') {
	    $resp->sendJSON([ 'challenge' => (string)($data['challenge'] ?? '') ]);
	    return;
	}
	$this->requireRunnable($wf, $live);
	$event = (array)($data['event'] ?? []);
	$kind = (string)($event['type'] ?? '');
	if (($data['type'] ?? '') !== 'event_callback' || !in_array($kind, [ 'message', 'app_mention' ], true) || ($cfg['receive'] ?? 'events') !== 'events') {
	    $resp->sendJSON([ 'state' => 'ignored', 'event' => mb_substr($kind !== '' ? $kind : (string)($data['type'] ?? ''), 0, 100) ]);
	    return;
	}
	$channel = (string)($event['channel'] ?? '');
	$ts = (string)($event['ts'] ?? '');
	//the app's user: the event's authorizations (Slack sends it), else asked
	$me = '';
	foreach((array)($data['authorizations'] ?? []) as $a)
	    if (!empty($a['is_bot']) && !empty($a['user_id']))
		$me = (string)$a['user_id'];
	if ($me === '') {
	    try {
		$me = (string)($cred->identity(5)['user_id'] ?? '');
	    } catch (\RuntimeException $e) {
		$this->refuse(502, 'Slack: ' . $e->getMessage());
	    }
	}
	if ($channel === '' || $ts === '' || !NodeTriggerSlack::isPersons($event, $me)) {
	    $resp->sendJSON([ 'state' => 'ignored', 'event' => $kind ]);
	    return;
	}
	if (NodeTriggerSlack::seenEvent($wf, $entry->node, "{$channel}:{$ts}")) {
	    $resp->sendJSON([ 'state' => 'duplicate' ]);
	    return;
	}
	$exe = NodeTriggerSlack::startMessage($live, $node, $cred, $me, self::clean($event), $channel);
	$resp->sendJSON($exe ? [ 'execution' => (string)$exe->_id, 'state' => 'accepted' ] : [ 'state' => 'ignored', 'event' => $kind ]);
    }
}
