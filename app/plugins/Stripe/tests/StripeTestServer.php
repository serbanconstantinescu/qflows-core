<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: a fake Stripe API for the check suite (checks.php), run by PHP's built-in server: STRIPE_STATE=<a folder> php -S 127.0.0.1:<port> StripeTestServer.php
	Bearer rk_test_check1234 (rk_test_noaccount1: may not read the account; others: 401). The objects are in <state>/db.json: { <collection>: { <id>: object } }, the newest last;
	lists: newest first, limit / starting_after, created[gte|lte], types, the other parameters compared with the object's fields; search: every object
	POST <collection> makes an object of the parameters (as Stripe reads them: strict about true / false), POST <collection>/<id> changes it; the actions the steps use are below.
	Idempotency-Key: the first answer given again (another request with the key: 400). <state>/busy.json: how many 429 answers next; <state>/late.json: how many requests are done and
	then answered 500 (Stripe did it, the answer lost)
	Each request appended to <state>/requests.jsonl (method, path, params, key, account, version)
*/

$state = getenv('STRIPE_STATE') ?: sys_get_temp_dir();
$path = preg_replace('~^/v1/~', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$method = $_SERVER['REQUEST_METHOD'];
$p = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
file_put_contents("{$state}/requests.jsonl", json_encode([ 'method' => $method, 'path' => $path, 'params' => $p, 'key' => $key, 'account' => $_SERVER['HTTP_STRIPE_ACCOUNT'] ?? '',
    'version' => $_SERVER['HTTP_STRIPE_VERSION'] ?? '' ]) . "\n", FILE_APPEND);
header('Content-Type: application/json');

$load = fn($name, $default = []) => is_file("{$state}/{$name}.json") ? json_decode(file_get_contents("{$state}/{$name}.json"), true) : $default;
$save = fn($name, $v) => file_put_contents("{$state}/{$name}.json", json_encode($v));
$db = $load('db');
$answer = function($v, $status = 200) use (&$db, $save, $load, $method, $path, $p, $key) {
    if ($method !== 'GET')
	$save('db', $db);
    //validation errors are not kept for a key, as Stripe's
    if ($method === 'POST' && $status < 400)
	$save('keys', $load('keys') + [ $key => [ [ $path, $p ], $v ] ]);
    if ($method === 'POST' && $status < 400 && ($late = (int)$load('late', 0)) > 0) {
	$save('late', $late - 1);
	$status = 500;
	$v = [ 'error' => [ 'type' => 'api_error', 'message' => 'lost' ] ];
    }
    http_response_code($status);
    echo json_encode($v);
    exit;
};
$error = function($status, $message, array $more = []) use ($answer) {
    $answer([ 'error' => $more + [ 'type' => 'invalid_request_error', 'message' => $message ] ], $status);
};

$token = preg_replace('/^Bearer /', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($token !== 'rk_test_check1234' && $token !== 'rk_test_noaccount1')
    $error(401, 'Invalid API Key provided');
if (($busy = (int)$load('busy', 0)) > 0) {
    $save('busy', $busy - 1);
    header('Stripe-Rate-Limited-Reason: global-rate');
    $error(429, 'Too many requests', [ 'code' => 'rate_limit' ]);
}
if ($method === 'POST') {
    if ($key === '')
	$error(400, 'the fake wants an Idempotency-Key');
    $known = $load('keys')[$key] ?? null;
    if ($known) {
	if ($known[0] !== [ $path, $p ])
	    $error(400, 'Keys for idempotent requests can only be used with the same parameters', [ 'type' => 'idempotency_error' ]);
	echo json_encode($known[1]);
	exit;
    }
}

//the parameters as their types
$typed = function($v) use (&$typed) {
    if (is_array($v))
	return array_map($typed, $v);
    return $v === 'true' ? true : ($v === 'false' ? false : ($v === '' ? null : (ctype_digit($v) && strlen($v) < 15 ? (int)$v : $v)));
};
$kinds = [ 'payment_intents' => [ 'payment_intent', 'pi_' ], 'charges' => [ 'charge', 'ch_' ], 'refunds' => [ 'refund', 're_' ], 'customers' => [ 'customer', 'cus_' ], 'invoices' => [ 'invoice', 'in_' ],
    'invoiceitems' => [ 'invoiceitem', 'ii_' ], 'subscriptions' => [ 'subscription', 'sub_' ], 'products' => [ 'product', 'prod_' ], 'prices' => [ 'price', 'price_' ], 'coupons' => [ 'coupon', 'co_' ],
    'promotion_codes' => [ 'promotion_code', 'promo_' ], 'payouts' => [ 'payout', 'po_' ], 'disputes' => [ 'dispute', 'du_' ], 'checkout/sessions' => [ 'checkout.session', 'cs_test_' ],
    'payment_links' => [ 'payment_link', 'plink_' ], 'webhook_endpoints' => [ 'webhook_endpoint', 'we_' ], 'events' => [ 'event', 'evt_' ], 'balance_transactions' => [ 'balance_transaction', 'txn_' ],
    'credit_notes' => [ 'credit_note', 'cn_' ], 'billing_portal/sessions' => [ 'billing_portal.session', 'bps_' ] ];

if ($path === 'account')
    $token === 'rk_test_noaccount1' ? $error(403, 'The provided key does not have the required permissions') : $answer([ 'id' => $_SERVER['HTTP_STRIPE_ACCOUNT'] ?? 'acct_check123', 'object' => 'account',
	'business_profile' => [ 'name' => 'Check Shop' ], 'default_currency' => 'ron', 'charges_enabled' => true ]);
if ($path === 'balance')
    $answer([ 'object' => 'balance', 'available' => [ [ 'amount' => 123450, 'currency' => 'ron' ], [ 'amount' => 500, 'currency' => 'jpy' ] ], 'pending' => [] ]);

$list = function(array $all) use ($p, $typed, $answer) {
    foreach($p as $k => $v) {
	if (in_array($k, [ 'limit', 'starting_after', 'expand', 'query', 'page' ], true))
	    continue;
	if ($k === 'created')
	    $all = array_filter($all, fn($o) => $o['created'] >= ($v['gte'] ?? 0) && $o['created'] <= ($v['lte'] ?? PHP_INT_MAX));
	elseif ($k === 'types')
	    $all = array_filter($all, fn($o) => in_array($o['type'], $v, true));
	else
	    $all = array_filter($all, fn($o) => ($o[$k] ?? null) === $typed($v));
    }
    $all = array_reverse(array_values($all));
    $from = 0;
    if (($after = $p['page'] ?? $p['starting_after'] ?? '') !== '')
	$from = (int)array_search($after, array_column($all, 'id'), true) + 1;
    $limit = min(100, (int)($p['limit'] ?? 10));
    $page = array_slice($all, $from, $limit);
    $more = count($all) > $from + $limit;
    $answer([ 'object' => isset($p['query']) ? 'search_result' : 'list', 'data' => $page, 'has_more' => $more ] + (isset($p['query']) ? [ 'next_page' => $more ? end($page)['id'] : null ] : []));
};

if (!preg_match('~^(checkout/sessions|billing_portal/sessions|[a-z_]+)(?:/([^/]+))?(?:/([a-z_]+))?$~', $path, $m) || !isset($kinds[$m[1]]))
    $error(404, "Unrecognized request URL ({$method}: /v1/{$path})");
[ $c, $id, $action ] = [ $m[1], rawurldecode($m[2] ?? ''), $m[3] ?? '' ];
[ $object, $prefix ] = $kinds[$c];
$db[$c] ??= [];

if ($id === 'search')
    $list($db[$c]);
if ($id === '') {
    if ($method === 'GET')
	$list($db[$c]);
    $o = [ 'id' => $prefix . 'new' . (count($db[$c]) + 1), 'object' => $object, 'created' => time() ] + $typed($p);
    switch($c) {
	case 'payment_intents':
	    if (($p['payment_method'] ?? '') === 'pm_declined')
		$error(402, 'Your card was declined.', [ 'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds' ]);
	    $o['status'] = ($p['capture_method'] ?? '') === 'manual' ? 'requires_capture' : 'succeeded';
	    break;
	case 'refunds':
	    $of = isset($p['charge']) ? $db['charges'][$p['charge']] ?? null : $db['payment_intents'][$p['payment_intent'] ?? ''] ?? null;
	    if (!$of)
		$error(404, 'No such payment', [ 'code' => 'resource_missing', 'param' => 'payment_intent' ]);
	    $o = [ 'amount' => $o['amount'] ?? $of['amount'], 'currency' => $of['currency'], 'status' => 'succeeded' ] + $o;
	    break;
	case 'invoices':
	    $o += [ 'status' => 'draft', 'total' => 0, 'number' => null ];
	    break;
	case 'invoiceitems':
	    if (($p['pricing']['price'] ?? '') === 'price_gone')
		$error(400, 'No such price: \'price_gone\'', [ 'code' => 'resource_missing', 'param' => 'pricing[price]' ]);
	    $db['invoices'][$p['invoice']]['total'] += (int)($p['unit_amount_decimal'] ?? 1000) * (int)$p['quantity'];
	    break;
	case 'subscriptions':
	    $o['status'] = isset($p['trial_period_days']) ? 'trialing' : 'active';
	    $o['items'] = [ 'object' => 'list', 'data' => array_map(fn($i, $n) => [ 'id' => "si_{$n}" ] + $i, $o['items'], array_keys($o['items'])) ];
	    break;
	case 'checkout/sessions':
	    $o += [ 'status' => 'open', 'payment_status' => 'unpaid', 'url' => 'https://checkout.stripe.com/c/pay/x' ];
	    break;
	case 'payment_links':
	    $o += [ 'active' => true, 'url' => 'https://buy.stripe.com/x' ];
	    break;
	case 'payouts':
	    $o['status'] = 'pending';
	    break;
	case 'webhook_endpoints':
	    $o['status'] = 'enabled';
	    $db[$c][$o['id']] = $o;
	    $answer($o + [ 'secret' => 'whsec_' . $o['id'] ]);
    }
    $db[$c][$o['id']] = $o;
    $answer($o);
}

if ($c === 'customers' && $action === 'payment_methods')
    $list($db["methods_{$id}"] ?? []);
$o = $db[$c][$id] ?? null;
if (!$o)
    $error(404, "No such {$object}: '{$id}'", [ 'code' => 'resource_missing', 'param' => 'id' ]);
if ($method === 'GET')
    $answer($o);
if ($method === 'DELETE') {
    if ($c === 'subscriptions') {
	$db[$c][$id] = [ 'status' => 'canceled' ] + $o;
	$answer($db[$c][$id]);
    }
    unset($db[$c][$id]);
    $answer([ 'id' => $id, 'object' => $object, 'deleted' => true ]);
}
$changes = match("{$c}/{$action}") {
    'payment_intents/capture' => [ 'status' => 'succeeded', 'amount_received' => (int)($p['amount_to_capture'] ?? $o['amount']) ],
    'payment_intents/cancel' => [ 'status' => 'canceled' ],
    'invoices/finalize' => $o['status'] === 'draft' ? [ 'status' => 'open', 'number' => 'CHK-0001' ] : $error(400, 'This invoice is already finalized'),
    'invoices/send' => [ 'sent' => true ],
    'invoices/pay' => [ 'status' => 'paid', 'outside' => isset($p['paid_out_of_band']) ],
    'invoices/void' => [ 'status' => 'void' ],
    'checkout/sessions/expire' => [ 'status' => 'expired' ],
    'disputes/close' => [ 'status' => 'lost' ],
    'subscriptions/resume' => [ 'status' => 'active' ],
    default => $action === '' ? $typed($p) : $error(404, "Unrecognized request URL ({$method}: /v1/{$path})"),
};
if ($c === 'subscriptions' && isset($changes['items']))
    $changes['items'] = [ 'object' => 'list', 'data' => array_map(fn($i) => array_replace($i, array_values(array_filter($changes['items'], fn($x) => $x['id'] === $i['id']))[0] ?? []), $o['items']['data']) ];
$db[$c][$id] = array_replace($o, $changes);
$answer($db[$c][$id]);
