<?php

/*
    the FortiGate event triggers (/trigger/fortigate/<token>, NodeTriggerFortiGate), run by the core's controllers\TriggerController (bound to it): a FortiGate automation stitch's webhook
    action POSTs the log (%%log%%, JSON) with `Authorization: Bearer <the step's secret>`. One run of the published version per request, with the body in the step's variable
    (JSON as sent, else { raw }) and received_at; answered 200 when started
*/

return function($req, $resp, $type) {
    [ $entry, $wf, $live, $node ] = $this->triggerOf($type, (string)($req->query['id'] ?? ''));
    $cfg = (array)$node['config'];
    $this->requirePost();
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > \data\Constants::MAX_REQUEST_BODY)
	$this->refuse(413, 'Request body too large');
    $this->requireBearer($cfg['secret'] ?? '');
    $raw = $this->body($req);
    $this->requireRunnable($wf, $live);

    $data = json_decode($raw, true);
    $value = (is_array($data) && !array_is_list($data) ? self::clean($data) : [ 'raw' => mb_substr($raw, 0, 100000) ]) + [ 'received_at' => $this->receivedAt ];
    $exe = $this->startRun($live, $entry, 'fortigate', $cfg, 'fgt', $value, 'FortiGate event received' . (isset($value['logid']) ? " (log {$value['logid']})" : ''));
    $resp->sendJSON([ 'execution' => (string)$exe->_id, 'state' => 'accepted' ]);
};
