<?php

/*
    CLD: 2026-11-12T23:30:00+02:00: the Yousign event triggers (/trigger/yousign/<token>, NodeTriggerYousign): Yousign POSTs a webhook (JSON), signed in X-Yousign-Signature-256
    (sha256=<HMAC-SHA256 of the body>) with the subscription's secret key, the step's Secret key. With a credential, a sandbox event must come to a sandbox credential's step and
    a production one to a production credential's. One run of the published version per event chosen; other events are answered 200 and start nothing (Yousign retries any
    other answer)
*/

namespace controllers\triggers;

use \models\node\NodeTriggerYousign;

trait Yousign {

    protected function yousignReceive($req, $resp, $type) {
	[ $entry, $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
	if (!\util\vendor\Yousign::verify($raw, (string)($_SERVER['HTTP_X_YOUSIGN_SIGNATURE_256'] ?? ''), trim((string)($cfg['secretKey'] ?? ''))))
	    $this->refuse(401, 'Unauthorized (the signature does not match the secret key)');
	$data = $this->json($raw);
	$cred = (string)($cfg['credential'] ?? '') !== '' ? NodeTriggerYousign::credentialOf($wf, $node) : null;
	if ($cred && (bool)($data['sandbox'] ?? false) !== (bool)$cred->sandbox)
	    $this->refuse(403, ($data['sandbox'] ?? false) ? 'A sandbox event, the credential is production\'s' : 'A production event, the credential is the sandbox\'s');
	$this->requireRunnable($wf, $live);

	$event = (string)($data['event_name'] ?? '');
	if (!in_array($event, NodeTriggerYousign::chosenEvents($cfg), true)) {
	    $resp->sendJSON([ 'state' => 'ignored', 'event' => mb_substr($event, 0, 100) ]);
	    return;
	}
	$value = NodeTriggerYousign::valueOf(self::clean($data), $this->receivedAt);
	$sr = (array)($value['signatureRequest'] ?? []);
	$exe = $this->startRun($live, $entry, 'yousign', $cfg, 'yousign', $value, "Yousign {$event} received" . (isset($sr['name']) && is_scalar($sr['name']) ? " ({$sr['name']})" : ''));
	$resp->sendJSON([ 'execution' => (string)$exe->_id, 'state' => 'accepted' ]);
    }
}
