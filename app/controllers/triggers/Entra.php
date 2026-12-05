<?php

/*
    CLD: 2026-11-26T01:00:00+02:00: the Entra ID change trigger's Graph change notifications (/trigger/entra/<token>, NodeTriggerEntra, Receive: notifications):
	?validationToken=…  Graph checks the address when the step subscribes: the token answered as text, at once
	POST { value: [ … ] } the notifications: each one's clientState must be the step's secret; the step's check is queued (util\Scheduler::run, one per minute at most), which
	                      reads what changed with its delta queries; answered 202 at once (Graph wants an answer within 3 seconds)
*/

namespace controllers\triggers;

trait Entra {

    protected function entraReceive($req, $resp, $type) {
	//the validation comes before the workflow is checked: Graph sends it while the step subscribes, from its own check
	$validation = (string)($req->query['validationToken'] ?? '');
	[ $wf, , $node ] = $this->triggerOf($type, (string)($req->query['id'] ?? ''));
	$cfg = (array)$node['config'];
	if ($validation !== '') {
	    $resp->addHeader('Content-Type', 'text/plain; charset=utf-8');
	    $resp->write(mb_substr($validation, 0, 2000), true);
	    return;
	}
	if (!$req->is('post')) {
	    $resp->addHeader('Allow', 'POST');
	    $this->refuse(405, 'Method not allowed, use POST');
	}
	$data = $this->json($this->body($req), 'Not Graph\'s notifications');
	if (!is_array($data['value'] ?? null))
	    $this->refuse(400, 'Not Graph\'s notifications');
	$secret = (string)($cfg['secret'] ?? '');
	foreach($data['value'] as $n)
	    if (!is_array($n) || $secret === '' || !hash_equals($secret, (string)($n['clientState'] ?? '')))
		$this->refuse(401, 'Unauthorized (a clientState is not the step\'s)');
	$this->requireRunnable($wf);
	$id = \models\Job::submit('\util\Scheduler::run', [ 'wf' => (string)$wf->_id, 'node' => (string)$node['wfid'], 'at' => gmdate(DATE_ATOM) ], [
	    'aid' => $wf->aid,
	    'project' => $wf->project,
	    'key' => 'entra:' . $wf->_id . ':' . $node['wfid'] . ':' . gmdate('YmdHi'),
	    'delete_on_done' => true,
	    'notify' => false,
	]);
	$resp->sendJSON([ 'state' => $id !== null ? 'queued' : 'already queued', 'notifications' => count($data['value']) ], true, 202);
    }
}
