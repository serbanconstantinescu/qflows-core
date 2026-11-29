<?php

/*
    CLD: 2026-11-25T21:00:00+02:00: the GitHub event trigger receiving a webhook (/trigger/github/<token>, NodeTriggerGitHub, Receive: a webhook): GitHub POSTs JSON (content type
    application/json; a form's payload= is read too), signed with the step's secret (X-Hub-Signature-256), the event in X-GitHub-Event, the delivery's ID in X-GitHub-Delivery.
    ping (when the webhook is made) answered; an event chosen (and its actions, branches, repository): one run of the published version, each delivery once.
    Anything else is answered 200 and starts nothing
*/

namespace controllers\triggers;

use \models\node\NodeTriggerGitHub;

trait Github {

    protected function githubReceive($req, $resp, $type) {
	[ $entry, $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
	if (($cfg['receive'] ?? 'webhook') !== 'webhook')
	    $this->refuse(409, 'The step does not receive a webhook (Receive: Check a repository on a schedule)');
	if (!\util\vendor\GitHub::verify($raw, (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''), (string)($cfg['secret'] ?? '')))
	    $this->refuse(401, 'Unauthorized (the signature does not match the step\'s secret)');
	$body = $raw;
	if (str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/x-www-form-urlencoded')) {
	    parse_str($raw, $form);
	    $body = (string)($form['payload'] ?? '');
	}
	$data = $this->json($body);
	$event = (string)($_SERVER['HTTP_X_GITHUB_EVENT'] ?? '');
	if ($event === 'ping') {
	    $resp->sendJSON([ 'state' => 'pong', 'zen' => mb_substr((string)($data['zen'] ?? ''), 0, 200) ]);
	    return;
	}
	$this->requireRunnable($wf, $live);
	$delivery = (string)($_SERVER['HTTP_X_GITHUB_DELIVERY'] ?? '');
	$value = NodeTriggerGitHub::valueOf($event, $data, $delivery);
	if (!NodeTriggerGitHub::wanted($cfg, $value)) {
	    $resp->sendJSON([ 'state' => 'ignored', 'event' => mb_substr($event, 0, 100), 'action' => mb_substr((string)($value['action'] ?? ''), 0, 100) ]);
	    return;
	}
	if (NodeTriggerGitHub::seenDelivery($wf, $entry->node, $delivery)) {
	    $resp->sendJSON([ 'state' => 'duplicate' ]);
	    return;
	}
	$started = NodeTriggerGitHub::startRuns($live, $node, [ $value + [ 'data' => self::clean($data) ] ]);
	$resp->sendJSON([ 'execution' => (string)$started[0]->_id, 'state' => 'accepted' ]);
    }
}
