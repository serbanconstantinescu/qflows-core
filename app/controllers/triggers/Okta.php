<?php

/*
    CLD: 2026-11-26T02:00:00+02:00: the Okta event trigger's event hook (/trigger/okta/<token>, NodeTriggerOkta, Receive: an event hook):
	GET with x-okta-verification-challenge  Okta's one-time verification when the hook is made: { verification: the challenge }
	POST { data: { events: [ … ] } }         its Authorization header must be the step's secret; each event of the step's types and outcome (and not taken already): a run of
	                                         the published version; answered 200 at once (Okta waits 3 seconds, and retries once)
*/

namespace controllers\triggers;

use \models\node\NodeTriggerOkta;

trait Okta {

    protected function oktaReceive($req, $resp, $type) {
	[ $wf, $live, $node ] = $this->triggerOf($type, (string)($req->query['id'] ?? ''));
	$cfg = (array)$node['config'];
	if (($cfg['receive'] ?? 'poll') !== 'hook')
	    $this->refuse(409, 'The step does not receive an event hook (Receive: Read the System Log on a schedule)');
	if (!\util\vendor\Okta::verify((string)($req->headers['authorization'] ?? ''), (string)($cfg['secret'] ?? '')))
	    $this->refuse(401, 'Unauthorized (the Authorization header is not the step\'s secret)');
	if ($req->is('get')) {
	    $challenge = (string)($req->headers['x-okta-verification-challenge'] ?? '');
	    if ($challenge === '')
		$this->refuse(400, 'No verification challenge');
	    $resp->sendJSON([ 'verification' => mb_substr($challenge, 0, 500) ]);
	    return;
	}
	if (!$req->is('post')) {
	    $resp->addHeader('Allow', 'GET, POST');
	    $this->refuse(405, 'Method not allowed');
	}
	$data = json_decode($this->body($req), true);
	if (!is_array($data) || !is_array($data['data']['events'] ?? null))
	    $this->refuse(400, 'Not an Okta event hook\'s request');
	$this->requireRunnable($wf);
	$events = [];
	foreach(array_slice($data['data']['events'], 0, NodeTriggerOkta::MAX_RUNS) as $e)
	    if (is_array($e) && NodeTriggerOkta::wanted($cfg, $e) && !NodeTriggerOkta::seenEvent($wf, $node['wfid'], (string)($e['uuid'] ?? '')))
		$events[] = self::clean($e);
	$started = $events ? NodeTriggerOkta::startRuns($live, $node, $events) : [];
	$resp->sendJSON([ 'state' => $started ? 'accepted' : 'ignored', 'executions' => array_map(fn($x) => (string)$x->_id, $started), 'events' => count($data['data']['events']) ]);
    }
}
