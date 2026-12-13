<?php

/*
    the FortiGate event triggers (/trigger/fortigate/<token>, NodeTriggerFortiGate), run by the core's controllers\TriggerController (bound to it): a FortiGate automation stitch's webhook
    action POSTs the log (%%log%%, JSON) with `Authorization: Bearer <the step's secret>`. One run of the published version per request, with the body in the step's variable
    (JSON as sent, else { raw }) and received_at; answered 200 when started
*/

return function($req, $resp, $type) {
    [ $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
    $this->requireBearer($cfg['secret'] ?? '');
    $this->requireRunnable($wf);

    $data = json_decode($raw, true);
    $value = (is_array($data) && !array_is_list($data) ? self::clean($data) : [ 'raw' => mb_substr($raw, 0, 100000) ]) + [ 'received_at' => $this->receivedAt ];
    $exe = $this->startRun($live, 'fortigate', $cfg, 'fgt', $value, 'FortiGate event received' . (isset($value['logid']) ? " (log {$value['logid']})" : ''));
    $resp->sendJSON([ 'execution' => (string)$exe->_id, 'state' => 'accepted' ]);
};
