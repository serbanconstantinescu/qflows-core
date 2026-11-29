<?php

/*
    the GravityZone event triggers (/trigger/gravityzone/<token>, NodeTriggerGravityZone), run by the core's controllers\TriggerController (bound to it): GravityZone's Event Push Service
    POSTs batches of events (JSON-RPC 2.0: params.events; a list, or { events }, accepted too) with `Authorization: Bearer <the step's secret>`. The events of the types the step
    chose start runs of the published version: one per event, or one per batch (at most NodeTriggerGravityZone::MAX_RUNS runs per request: the others are logged as left out).
    Answered 200 with a JSON-RPC result (GravityZone counts any other answer as an error)
*/

use \plugins\ITOps\models\node\NodeTriggerGravityZone;

return function($req, $resp, $type) {
    [ $entry, $wf, $live, $node ] = $this->triggerOf($type, (string)($req->query['id'] ?? ''));
    $cfg = (array)$node['config'];
    $this->requirePost();
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > NodeTriggerGravityZone::MAX_BODY)
	$this->refuse(413, 'Request body too large');
    $this->requireBearer($cfg['secret'] ?? '');
    $data = $this->json($this->body($req, NodeTriggerGravityZone::MAX_BODY), 'Invalid JSON body');
    $events = NodeTriggerGravityZone::eventsOf($data);
    if ($events === null)
	$this->refuse(400, 'No events (expected params.events)');

    $this->requireRunnable($wf, $live);

    $types = NodeTriggerGravityZone::chosenTypes($cfg);
    $kept = array_values(array_filter($events, fn($e) => is_array($e) && (!$types || in_array((string)($e['module'] ?? ''), $types, true))));
    $runs = [];
    if ($kept && ($cfg['runs'] ?? 'each') === 'batch')
	$runs[] = [ 'events' => array_map(fn($e) => self::clean($e), $kept), 'count' => count($kept), 'received_at' => $this->receivedAt ];
    else
	foreach($kept as $e)
	    $runs[] = self::clean($e) + [ 'received_at' => $this->receivedAt ];
    $left = max(0, count($runs) - NodeTriggerGravityZone::MAX_RUNS);
    $started = 0;
    foreach(array_slice($runs, 0, NodeTriggerGravityZone::MAX_RUNS) as $value) {
	$this->startRun($live, $entry, 'gravityzone', $cfg, 'gz', $value,
	    'GravityZone ' . (isset($value['events']) ? \util\Format::plural($value['count'], 'event') : 'event ' . ($value['module'] ?? '?')) . ' received');
	$started++;
    }
    if ($left)
	\models\ExecutionLog::record('gravityzone.refused', $wf, "{$left} events left out: at most " . NodeTriggerGravityZone::MAX_RUNS . ' runs per request');
    $resp->sendJSON([ 'jsonrpc' => '2.0', 'id' => $data['id'] ?? null, 'result' => [ 'received' => count($events), 'runs' => $started ] ]);
};
