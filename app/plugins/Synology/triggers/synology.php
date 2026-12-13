<?php

/*
    CLD: 2026-11-20T12:00:00+02:00: the Synology notification triggers (/trigger/synology/<token>, NodeTriggerSynologyNotification), run by the core's controllers\TriggerController (bound
    to it): DSM's custom webhook POSTs a notification (JSON or a form; its message in a parameter) with the step's secret in the address (?key=) or as `Authorization: Bearer`.
    One run of the published version per notification of a category chosen, the notification in the step's variable (NodeTriggerSynologyNotification::notification) with
    received_at; another category: answered 200, no run
*/

return function($req, $resp, $type) {
    [ $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
    $secret = (string)($cfg['secret'] ?? '');
    $key = is_string($req->query['key'] ?? null) ? $req->query['key'] : '';
    if ($key === '' || $secret === '' || !hash_equals($secret, $key))
	$this->requireBearer($secret);
    $this->requireRunnable($wf);

    $data = json_decode($raw, true);
    if (!is_array($data) || array_is_list($data)) {
	parse_str($raw, $form);
	$data = $form && str_contains($raw, '=') ? $form : [];
    }
    $value = \plugins\Synology\models\node\NodeTriggerSynologyNotification::notification(self::clean($data), mb_substr($raw, 0, 20000));
    if (!in_array($value['category'], (array)($cfg['categories'] ?? []), true)) {
	$resp->sendJSON([ 'state' => 'ignored', 'category' => $value['category'] ]);
	return;
    }
    $value['received_at'] = $this->receivedAt;
    $exe = $this->startRun($live, 'synology-notification', $cfg, 'dsm', $value, "Synology notification ({$value['category']}): " . mb_substr($value['title'], 0, 200));
    $resp->sendJSON([ 'execution' => (string)$exe->_id, 'state' => 'accepted' ]);
};
