<?php

/*
    CLD: 2026-11-13T00:30:00+02:00: the Infobip message triggers (/trigger/infobip/<token>, NodeTriggerInfobip): Infobip POSTs JSON { results: [ … ] } - messages received (SMS,
    WhatsApp, other channels) or delivery reports. Infobip does not sign them: the token is the credential. One run of the published version per result of a kind chosen (or
    one per post: Runs), at most NodeTriggerInfobip::MAX_RESULTS; the others are answered 200 and start nothing (Infobip retries other answers)
*/

namespace controllers\triggers;

use \models\node\NodeTriggerInfobip;

trait Infobip {

    protected function infobipReceive($req, $resp, $type) {
	[ $entry, $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
	$data = $this->json($raw);
	$this->requireRunnable($wf, $live);

	$results = isset($data['results']) && is_array($data['results']) ? array_values($data['results']) : (array_is_list($data) ? $data : [ $data ]);
	$kinds = NodeTriggerInfobip::chosenKinds($cfg);
	$items = [];
	foreach(array_slice($results, 0, NodeTriggerInfobip::MAX_RESULTS) as $r) {
	    if (!is_array($r))
		continue;
	    $item = NodeTriggerInfobip::itemOf($r);
	    $kind = $item['_kind'];
	    unset($item['_kind']);
	    if (in_array($kind, $kinds, true))
		$items[] = $item + [ 'data' => self::clean($r) ];
	}
	if (!$items) {
	    $resp->sendJSON([ 'state' => 'ignored', 'results' => count($results) ]);
	    return;
	}
	$items = array_map(fn($i) => $i + [ 'received_at' => $this->receivedAt ], $items);
	$values = ($cfg['runs'] ?? 'each') === 'batch' ? [ [ 'items' => $items, 'count' => count($items) ] ] : $items;
	$ids = [];
	foreach($values as $v)
	    $ids[] = (string)$this->startRun($live, $entry, 'infobip', $cfg, 'message', $v, isset($v['items'])
		? 'Infobip: ' . \util\Format::plural($v['count'], 'message or report', 'messages or reports') . ' received'
		: 'Infobip ' . ($v['channel'] ?? '') . ' ' . $v['kind'] . ' received' . (isset($v['from']) ? " from {$v['from']}" : (isset($v['to']) ? " for {$v['to']}" : '')))->_id;
	$resp->sendJSON([ 'executions' => $ids, 'state' => 'accepted' ]);
    }
}
