<?php

/*
    CLD: 2026-11-20T12:00:00+02:00: the Synology notification triggers (/trigger/synology/<token>, NodeTriggerSynologyNotification), run by the core's controllers\TriggerController (bound
    to it): DSM's custom webhook POSTs a notification (JSON or a form; its message in a parameter) with the step's secret in the address (?key=) or as `Authorization: Bearer`.
    One run of the published version per notification of a category chosen, the notification in the step's variable (NodeTriggerSynologyNotification::notification) with
    received_at; another category: answered 200, no run
*/

return function($req, $resp, $type) {
    [ $entry, $wf, $live, $node ] = $this->triggerOf($type, (string)($req->query['id'] ?? ''));
    $cfg = (array)$node['config'];
    $this->requirePost();
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > \data\Constants::MAX_REQUEST_BODY)
	$this->refuse(413, 'Request body too large');
    $secret = (string)($cfg['secret'] ?? '');
    $key = is_string($req->query['key'] ?? null) ? $req->query['key'] : '';
    if ($key === '' || $secret === '' || !hash_equals($secret, $key))
	$this->requireBearer($secret);
    $raw = $this->body($req);
    $this->requireRunnable($wf, $live);

    $data = json_decode($raw, true);
    if (!is_array($data) || array_is_list($data)) {
	parse_str($raw, $form);
	$data = $form && str_contains($raw, '=') ? $form : [];
    }
    $value = \plugins\ITOps\models\node\NodeTriggerSynologyNotification::notification(self::clean($data), mb_substr($raw, 0, 20000));
    if (!in_array($value['category'], (array)($cfg['categories'] ?? []), true)) {
	$resp->sendJSON([ 'state' => 'ignored', 'category' => $value['category'] ]);
	return;
    }
    $value['received_at'] = $this->receivedAt;
    $exe = $this->startRun($live, $entry, 'synology-notification', $cfg, 'dsm', $value, "Synology notification ({$value['category']}): " . mb_substr($value['title'], 0, 200));
    $resp->sendJSON([ 'execution' => (string)$exe->_id, 'state' => 'accepted' ]);
};
