<?php

/*
    CLD: 2026-11-12T10:00:00+02:00: the Shopify event triggers (/trigger/shopify/<token>, NodeTriggerShopify): Shopify POSTs a webhook (JSON), signed in
    X-Shopify-Hmac-Sha256 with the app's client secret or the store's signing key (NodeTriggerShopify::secretOf). With a credential, the store must be the credential's
    (X-Shopify-Shop-Domain: an app installed on several stores signs them all with one secret). One run of the published version per webhook of a topic chosen; other topics
    are answered 200 and start nothing (Shopify retries any other answer, and removes subscriptions that keep failing)
*/

namespace controllers\triggers;

use \models\node\NodeTriggerShopify;

trait Shopify {

    protected function shopifyReceive($req, $resp, $type) {
	[ $entry, $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
	if (!\util\vendor\Shopify::verifyHmac($raw, (string)($_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? ''), NodeTriggerShopify::secretOf($wf, $node)))
	    $this->refuse(401, 'Unauthorized (the signature does not match the client secret or signing key)');
	$shop = strtolower(trim((string)($_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] ?? '')));
	$cred = (string)($cfg['credential'] ?? '') !== '' ? NodeTriggerShopify::credentialOf($wf, $node) : null;
	if ($cred && $shop !== strtolower((string)$cred->shop))
	    $this->refuse(403, "Another store ({$shop}) than the credential's");
	$this->requireRunnable($wf, $live);

	$topic = strtolower(trim((string)($_SERVER['HTTP_X_SHOPIFY_TOPIC'] ?? '')));
	if (!in_array($topic, NodeTriggerShopify::chosenTopics($cfg), true)) {
	    $resp->sendJSON([ 'state' => 'ignored', 'topic' => $topic ]);
	    return;
	}
	$data = json_decode($raw, true);
	$h = fn($k) => mb_substr(trim((string)($_SERVER[$k] ?? '')), 0, 200);
	$value = [ 'topic' => $topic, 'shop' => $shop, 'data' => is_array($data) ? self::clean($data) : [ 'raw' => mb_substr($raw, 0, 100000) ], 'webhook_id' => $h('HTTP_X_SHOPIFY_WEBHOOK_ID'),
	    'event_id' => $h('HTTP_X_SHOPIFY_EVENT_ID'), 'api_version' => $h('HTTP_X_SHOPIFY_API_VERSION'), 'triggered_at' => $h('HTTP_X_SHOPIFY_TRIGGERED_AT'),
	    'received_at' => $this->receivedAt ];
	$exe = $this->startRun($live, $entry, 'shopify', $cfg, 'shopify', $value,
	    "Shopify {$topic} received" . (isset($data['name']) && is_scalar($data['name']) ? " ({$data['name']})" : (isset($data['id']) && is_scalar($data['id']) ? " ({$data['id']})" : '')));
	$resp->sendJSON([ 'execution' => (string)$exe->_id, 'state' => 'accepted' ]);
    }
}
