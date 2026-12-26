<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: the Stripe event triggers (/trigger/stripe/<token>, NodeTriggerStripe, Receive: webhook): Stripe POSTs an event (JSON), signed in
    Stripe-Signature with the endpoint's signing secret (the one kept when qflows made the endpoint, or the step's Signing secret). A test event must come to a test key's step and
    a live one to a live key's; with a connected account, only its events. One run of the published version per event of the types chosen, each event once (Stripe delivers again
    when unsure); others are answered 200 and start nothing (Stripe retries any other answer, for days)
*/

use plugins\Stripe\models\node\NodeTriggerStripe;

return function($req, $resp, $type) {
    [ $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
    if (($cfg['receive'] ?? 'webhook') !== 'webhook')
	$this->refuse(409, 'The step does not receive webhooks (Receive: Stripe sends each event)');
    $why = \plugins\Stripe\util\Stripe::verify($raw, (string)($req->headers['stripe-signature'] ?? ''), NodeTriggerStripe::secretOf($wf, $node));
    if ($why !== '')
	$this->refuse(401, "Unauthorized ({$why})");
    $event = $this->json($raw);
    $cred = NodeTriggerStripe::credentialOf($wf, $node);
    if ($cred && (bool)($event['livemode'] ?? false) !== $cred->isLive())
	$this->refuse(403, !empty($event['livemode']) ? 'A live event, the credential\'s key is a test key' : 'A test event, the credential\'s key is a live key');
    $this->requireRunnable($wf);

    $name = mb_substr((string)($event['type'] ?? ''), 0, 100);
    $account = $cred ? trim((string)$cred->account) : '';
    if (!in_array($name, NodeTriggerStripe::chosenEvents($cfg), true) || ($account !== '' && (string)($event['account'] ?? '') !== $account)) {
	$resp->sendJSON([ 'state' => 'ignored', 'event' => $name ]);
	return;
    }
    if (\models\TriggerState::seenDelivery($wf, $node['wfid'], (string)($event['id'] ?? ''))) {
	$resp->sendJSON([ 'state' => 'duplicate' ]);
	return;
    }
    $value = NodeTriggerStripe::valueOf(self::clean($event), $this->receivedAt);
    $exe = $this->startRun($live, 'stripe', $cfg, 'stripe', $value, NodeTriggerStripe::logOf($value));
    $resp->sendJSON([ 'execution' => (string)$exe->_id, 'state' => 'accepted' ]);
};
