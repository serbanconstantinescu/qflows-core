<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: the FortiSIEM notification triggers (/trigger/fortisiem/<token>, NodeTriggerFortiSiem), run by the core's controllers\TriggerController (bound to it):
    a FortiSIEM notification policy POSTs the incident's XML, signing in with the step's user and password (Basic; `Authorization: Bearer <password>` accepted too). One run of the
    published version per notification of a status chosen (New, Update, Clear), the incident in the step's variable (NodeTriggerFortiSiem::notification) with received_at; another
    status: answered 200, no run
*/

return function($req, $resp, $type) {
    [ $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
    $secret = (string)($cfg['secret'] ?? '');
    $auth = (string)($req->headers['authorization'] ?? '');
    $given = stripos($auth, 'Basic ') === 0 ? (string)base64_decode(trim(substr($auth, 6)), true) : '';
    if ($given === '' || $secret === '' || !hash_equals((string)($cfg['user'] ?? \plugins\Fortinet\models\node\NodeTriggerFortiSiem::USER) . ':' . $secret, $given)) {
	\V::app()->response->addHeader('WWW-Authenticate', 'Basic realm="qflows"');
	$this->requireBearer($secret);
    }
    $this->requireRunnable($wf);

    $value = \plugins\Fortinet\models\node\NodeTriggerFortiSiem::notification($raw);
    $status = strtolower(trim((string)($value['status'] ?? 'new')));
    if (!in_array($status, (array)($cfg['statuses'] ?? [ 'new' ]), true)) {
	$resp->sendJSON([ 'state' => 'ignored', 'status' => $status ]);
	return;
    }
    $value = self::clean($value) + [ 'received_at' => $this->receivedAt ];
    $exe = $this->startRun($live, 'fortisiem', $cfg, 'incident', $value, 'FortiSIEM notification' . (isset($value['incidentId']) ? " (incident {$value['incidentId']}, {$status})" : '')
	. (isset($value['name']) ? ': ' . mb_substr((string)$value['name'], 0, 200) : ''));
    $resp->sendJSON([ 'execution' => (string)$exe->_id, 'state' => 'accepted' ]);
};
