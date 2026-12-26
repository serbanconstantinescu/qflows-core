<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: the Stripe plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a
    method of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->startServer()), against the fake server in tests/, so the core is checked without
    this plugin
*/

return [
    //Stripe against a fake API (tests/StripeTestServer.php; plugins\Stripe\util\Stripe::$testUrl: http, no address guard): amounts, the form body, IDs, the webhook signature; the credential;
    //requests sent again with their idempotency key; the steps' operations; the event trigger (the endpoint on publish / unpublish, its secret kept; polling; a signed webhook)
    'stripe' => function() {
	$S = \plugins\Stripe\util\Stripe::class;
	$N = \plugins\Stripe\models\node\NodeAppStripe::class;
	$T = \plugins\Stripe\models\node\NodeTriggerStripe::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$thrown = function(\Closure $f) {
	    try {
		$f();
		return 'no error';
	    } catch (\Throwable $x) {
		return $x->getMessage();
	    }
	};
	$this->check('stripe: amounts: hundredths, a decimal comma, none (JPY), thousandths (KWD); exact; too many decimals, a negative one, text: refused; shown', [
	    1990, 1990, 1900, 500, 1250, 115, 999999999999, 'Amount: RON has 2 decimals: `1.999`', 'Amount: JPY has no decimals: `5.5`', true, true, '19.90 RON', '500 JPY', '1.250 KWD' ], [
	    $S::minor('19.90', 'ron'), $S::minor('19,9', 'EUR'), $S::minor('19', 'eur'), $S::minor('500', 'jpy'), $S::minor('1.250', 'kwd'), $S::minor('1.15', 'usd'), $S::minor('9999999999.99', 'usd'),
	    $thrown(fn() => $S::minor('1.999', 'ron')), $thrown(fn() => $S::minor('5.5', 'jpy')), str_contains($thrown(fn() => $S::minor('-5', 'ron')), 'not an amount'),
	    str_contains($thrown(fn() => $S::minor('1,299.00', 'ron')), 'not an amount'), $S::shown(1990, 'ron'), $S::shown(500, 'jpy'), $S::shown(1250, 'kwd') ]);
	$this->check('stripe: the form body: nested, booleans as true / false, null left out, an empty text kept', 'a%5B0%5D%5Bprice%5D=price_1&b=true&c=false&e=', $S::form([ 'a' => [ [ 'price' => 'price_1', 'x' => null ] ],
	    'b' => true, 'c' => false, 'd' => null, 'e' => '' ]));
	$this->check('stripe: IDs: as given, of the object, of an object that refers to it (an ID or expanded); of an object that does not, another type\'s: refused', [
	    'pi_1', 'cus_1', 'cus_2', 'cus_3', '', 'Customer: a Stripe product without a customer', true ], [
	    $N::idOf(' pi_1 ', 'payment_intent', 'Payment'), $N::idOf([ 'object' => 'customer', 'id' => 'cus_1' ], 'customer', 'Customer'), $N::idOf([ 'object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_2' ], 'customer', 'Customer'),
	    $N::idOf([ 'object' => 'charge', 'id' => 'ch_1', 'customer' => [ 'id' => 'cus_3', 'object' => 'customer' ] ], 'customer', 'Customer'), $N::idOf('', 'invoice', 'Invoice'),
	    $thrown(fn() => $N::idOf([ 'object' => 'product', 'id' => 'prod_1' ], 'customer', 'Customer')), str_contains($thrown(fn() => $N::idOf('cus_1', 'payment_intent', 'Payment')), 'not an ID of a Stripe payment_intent') ]);
	$sign = fn($body, $secret, $t = null) => 't=' . ($t ??= time()) . ',v1=' . hash_hmac('sha256', "{$t}.{$body}", $secret);
	$this->check('stripe: the signature: good; a second one (the secret rolled); another body, an old one, none, no secret: refused', [ '', '', 'the signature does not match the signing secret',
	    'the signature is too old', 'no signature', 'no signing secret' ], [
	    $S::verify('{}', $sign('{}', 'whsec_a'), 'whsec_a'), $S::verify('{}', $sign('{}', 'whsec_a') . ',v1=' . hash_hmac('sha256', time() . '.{}', 'whsec_b'), 'whsec_b'),
	    $S::verify('{"a":1}', $sign('{}', 'whsec_a'), 'whsec_a'), $S::verify('{}', $sign('{}', 'whsec_a', time() - 1000), 'whsec_a'), $S::verify('{}', '', 'whsec_a'), $S::verify('{}', $sign('{}', ''), '') ]);

	$dir = sys_get_temp_dir() . '/qflows-check-stripe-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('stripe', '../../plugins/Stripe/tests/StripeTestServer.php', $dir, [ 'STRIPE_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$S::$testUrl = "http://127.0.0.1:{$port}";
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$put = fn($name, $v) => file_put_contents("{$dir}/{$name}.json", json_encode($v));
	$db = fn($c) => json_decode((string)@file_get_contents("{$dir}/db.json"), true)[$c] ?? [];
	$seed = function($c, array $objects) use ($put, $dir) {
	    $all = json_decode((string)@file_get_contents("{$dir}/db.json"), true) ?: [];
	    $all[$c] = array_column($objects, null, 'id');
	    $put('db', $all);
	};
	$creds = [];
	$wfs = [];
	try {
	    $make = function(array $over = []) use ($om, &$creds) {
		$c = $om->create('CredentialStripe', $over + [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Stripe ' . uniqid(), 'secretKey' => 'rk_test_check1234' ]);
		if (!$c->validates() || !$c->save()) {
		    $this->fail('stripe: the credential was not saved: ' . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		return $om->findById('CredentialStripe', (string)$c->_id);
	    };
	    $cred = $make();
	    $connected = $make([ 'account' => 'acct_connected1' ]);
	    $noAccount = $make([ 'secretKey' => 'rk_test_noaccount1' ]);
	    $wrong = $make([ 'secretKey' => 'sk_test_wrong12345' ]);
	    if (!$cred || !$connected || !$noAccount || !$wrong)
		return;
	    $bad = $om->create('CredentialStripe', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'x', 'secretKey' => 'pk_test_check1234', 'account' => 'shop' ]);
	    $bad->validates();
	    $badKeys = array_keys((array)$bad->errors());
	    sort($badKeys);
	    $requests();
	    $tested = $cred->test();
	    $connected->test();
	    $sent = $requests();
	    $this->check('stripe: the credential: a publishable key, an account that is not one refused; Test: the account, test mode; the version, the connected account in the headers; a restricted key that '
		. 'may not read the account; a wrong key', [ [ 'account', 'secretKey' ], 'connected to Check Shop (acct_check123), test mode, RON', [ $S::VERSION, '' ], 'acct_connected1', true, 'HTTP status 401: Invalid API Key provided' ], [
		$badKeys, $tested, [ $sent[0]['version'] ?? null, $sent[0]['account'] ?? null ], $sent[1]['account'] ?? null, str_contains($noAccount->test(), 'the restricted key is accepted'), $thrown(fn() => $wrong->test()) ]);

	    //sent again: 429, a lost answer (the same key: done once); a list of several pages; a search
	    $c = $cred->client(30);
	    $requests();
	    $put('busy', 1);
	    $put('late', 1);
	    $c->post('credit_notes', [ 'invoice' => 'in_1' ]);
	    $sent = $requests();
	    $this->check('stripe: a 429, then an answer lost after Stripe did it: sent again with the same idempotency key, done once', [ 3, 1, 1 ], [ count($sent), count(array_unique(array_column($sent, 'key'))), count($db('credit_notes')) ]);
	    $day = 1766000000;
	    $seed('payment_intents', array_map(fn($i) => [ 'id' => "pi_{$i}", 'object' => 'payment_intent', 'created' => $day + $i, 'amount' => 1000 + $i, 'currency' => 'ron', 'status' => 'succeeded',
		'customer' => $i % 2 ? 'cus_odd' : 'cus_even' ], range(1, 230)));

	    $id = (string)$cred->_id;
	    $step = function($fq, $cfg, $vars = [], $credId = null) use ($n, $e, $id, $requests) {
		$requests();
		$exe = $this->runFlow("stripe {$fq}", [ $n('m', 'trigger::manual'), $n('s', "app::stripe-{$fq}", $cfg + [ 'credential' => $credId ?? $id, 'variable' => 'r', 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 's'), $e('e2', 's', 'err', 1) ], $vars);
		$log = preg_replace('/ \(\d+ ms\)$/', '', preg_replace('/^.*?Stripe \w+ \w+: /', '', (string)self::logLine($exe, 'Stripe ')));
		return [ $exe?->getVariable('r'), $requests(), $exe?->getVariable('route'), $log ];
	    };
	    $writes = fn($sent) => array_values(array_filter($sent, fn($s) => $s['method'] !== 'GET'));

	    //payments
	    [ $all, $sent ] = $step('payments', [ 'operation' => 'list' ]);
	    [ $cut, ] = $step('payments', [ 'operation' => 'list', 'maxItems' => 120, 'ofCustomer' => '{{ inv }}' ], [ 'inv' => [ 'object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_odd' ] ]);
	    [ $five, ] = $step('payments', [ 'operation' => 'list', 'maxItems' => 5 ]);
	    [ $found, $sentS ] = $step('payments', [ 'operation' => 'list', 'search' => 'status:"succeeded"', 'maxItems' => 150 ]);
	    [ , $sentD ] = $step('payments', [ 'operation' => 'list', 'since' => '2026-01-01', 'until' => '2026-01-31' ]);
	    [ , , $both ] = $step('payments', [ 'operation' => 'list', 'search' => 'x', 'since' => '2026-01-01' ]);
	    $this->check('stripe: Payments list: three pages, the newest first; of an invoice\'s customer; At most (truncated, no total); a search paged; a period (the last day included); both: an error', [
		[ 230, 230, false, 'pi_230' ], [ 100, 100, 50 ], 115, [ 5, null, true ], [ 150, true, 'payment_intents/search', 'pi_131' ], [ 'gte' => '1767225600', 'lte' => '1769903999' ], 'error' ], [
		[ $all['count'] ?? null, $all['total'] ?? null, $all['truncated'] ?? null, $all['items'][0]['id'] ?? null ], array_map(fn($s) => (int)$s['params']['limit'], $sent),
		$cut['count'] ?? null, [ $five['count'] ?? null, $five['total'] ?? null, $five['truncated'] ?? null ], [ $found['count'] ?? null, $found['truncated'] ?? null, $sentS[0]['path'] ?? null, $sentS[1]['params']['page'] ?? null ],
		$sentD[0]['params']['created'] ?? null, $both ]);
	    $seed('customers', [ [ 'id' => 'cus_def', 'object' => 'customer', 'created' => $day, 'email' => 'ana@example.com', 'invoice_settings' => [ 'default_payment_method' => 'pm_default' ] ],
		[ 'id' => 'cus_one', 'object' => 'customer', 'created' => $day, 'email' => 'dan@example.com' ], [ 'id' => 'cus_two', 'object' => 'customer', 'created' => $day, 'email' => 'twin@example.com' ],
		[ 'id' => 'cus_twin', 'object' => 'customer', 'created' => $day + 1, 'email' => 'twin@example.com' ] ]);
	    $seed('methods_cus_one', [ [ 'id' => 'pm_only', 'created' => 1 ] ]);
	    $seed('methods_cus_two', [ [ 'id' => 'pm_a', 'created' => 1 ], [ 'id' => 'pm_b', 'created' => 2 ] ]);
	    $charge = [ 'operation' => 'charge', 'amount' => '19.90', 'currency' => 'RON' ];
	    [ $paid, $sent ] = $step('payments', $charge + [ 'customer' => 'ana@example.com', 'description' => 'Order 7', 'metadata' => '{"order": 7}' ]);
	    [ , $sentOnly ] = $step('payments', $charge + [ 'customer' => 'cus_one', 'authorize' => true ]);
	    [ , $s1, $r1, $l1 ] = $step('payments', $charge + [ 'customer' => 'cus_two' ]);
	    [ , $s2, $r2, $l2 ] = $step('payments', $charge + [ 'customer' => 'twin@example.com' ]);
	    [ , , $r3, $l3 ] = $step('payments', $charge + [ 'customer' => 'cus_one', 'method' => 'pm_declined' ]);
	    [ , $s4, $r4 ] = $step('payments', [ 'amount' => '0' ] + $charge + [ 'customer' => 'cus_one' ]);
	    $this->check('stripe: Payments charge: the customer by email, their default method, off session, no redirects; the only method, only authorized; several methods, two customers with the email, '
		. 'a declined card, no amount: an error, nothing sent', [
		[ 'amount' => '1990', 'currency' => 'ron', 'customer' => 'cus_def', 'payment_method' => 'pm_default', 'confirm' => 'true', 'off_session' => 'true', 'automatic_payment_methods' => [ 'enabled' => 'true',
		    'allow_redirects' => 'never' ], 'description' => 'Order 7', 'metadata' => [ 'order' => '7' ] ], 'succeeded', [ 'pm_only', 'manual' ],
		[ 'error', 'Payment method: the customer has several and no default: choose one', [] ], [ 'error', 'Customer: several customers have the email twin@example.com: give the customer\'s ID', [] ],
		[ 'error', 'HTTP status 402: Your card was declined. (card_declined, insufficient_funds)' ], [ 'error', [] ] ], [
		$writes($sent)[0]['params'] ?? null, $paid['status'] ?? null, [ $writes($sentOnly)[0]['params']['payment_method'] ?? null, $writes($sentOnly)[0]['params']['capture_method'] ?? null ],
		[ $r1, $l1, $writes($s1) ], [ $r2, $l2, $writes($s2) ], [ $r3, $l3 ], [ $r4, $writes($s4) ] ]);
	    $seed('charges', [ [ 'id' => 'ch_1', 'object' => 'charge', 'created' => $day, 'amount' => 5000, 'currency' => 'jpy', 'payment_intent' => 'pi_9' ] ]);
	    [ , $full ] = $step('payments', [ 'operation' => 'refund', 'payment' => 'pi_5' ]);
	    [ , $part ] = $step('payments', [ 'operation' => 'refund', 'payment' => '{{ s }}', 'amount' => '4,50', 'refundReason' => 'requested_by_customer', 'idempotencyKey' => 'refund-evt_1' ],
		[ 's' => [ 'object' => 'checkout.session', 'id' => 'cs_1', 'payment_intent' => 'pi_6' ] ]);
	    [ , $minor ] = $step('payments', [ 'operation' => 'refund', 'payment' => 'pi_7', 'amount' => '{{ a }}', 'unit' => 'minor' ], [ 'a' => 450 ]);
	    [ , $ofCharge ] = $step('payments', [ 'operation' => 'refund', 'payment' => 'ch_1', 'amount' => '20' ]);
	    $before = count($db('refunds'));
	    [ $again, , ] = $step('payments', [ 'operation' => 'refund', 'payment' => 'pi_6', 'amount' => '4.50', 'refundReason' => 'requested_by_customer', 'idempotencyKey' => 'refund-evt_1' ]);
	    [ , , $r5 ] = $step('payments', [ 'operation' => 'refund', 'payment' => 'pi_7', 'amount' => '4.50', 'unit' => 'minor' ]);
	    $this->check('stripe: Payments refund: all of it; a part of a session\'s payment, in its currency; the smallest unit as given; a charge in yen; the same idempotency key: not refunded again; '
		. 'decimals of the smallest unit: refused', [ [ 'payment_intent' => 'pi_5' ], [ 'payment_intent' => 'pi_6', 'amount' => '450', 'reason' => 'requested_by_customer' ], 'refund-evt_1',
		[ 'payment_intent' => 'pi_7', 'amount' => '450' ], 1, [ 'charge' => 'ch_1', 'amount' => '20' ], [ 0, 're_new2' ], 'error' ], [
		$writes($full)[0]['params'] ?? null, $writes($part)[0]['params'] ?? null, $writes($part)[0]['key'] ?? null, $writes($minor)[0]['params'] ?? null, count($minor), $writes($ofCharge)[0]['params'] ?? null,
		[ count($db('refunds')) - $before, $again['id'] ?? null ], $r5 ]);
	    [ $cap, $sent ] = $step('payments', [ 'operation' => 'capture', 'payment' => 'ch_1', 'amount' => '10' ]);
	    [ $can, ] = $step('payments', [ 'operation' => 'cancel', 'payment' => 'pi_10', 'cancelReason' => 'abandoned' ]);
	    [ , , $gone, $goneLog ] = $step('payments', [ 'operation' => 'get', 'payment' => 'pi_nope' ]);
	    $this->check('stripe: Payments capture a part (of a charge\'s payment); cancel; one that is not there: Stripe\'s error', [ 'payment_intents/pi_9/capture', '1000', 1000, 'canceled', 'error',
		'HTTP status 404: No such payment_intent: \'pi_nope\' (resource_missing; parameter id)' ], [
		$writes($sent)[0]['path'] ?? null, $writes($sent)[0]['params']['amount_to_capture'] ?? null, $cap['amount_received'] ?? null, $can['status'] ?? null, $gone, $goneLog ]);

	    //checkout
	    [ $co, $sent ] = $step('checkout', [ 'operation' => 'create', 'lines' => '[{"name": "Mug", "amount": "{{ price }}", "quantity": 2}, {"price": "price_1"}]', 'currency' => 'eur',
		'successUrl' => 'https://shop.example.com/ok?s={CHECKOUT_SESSION_ID}', 'customer' => 'new@example.com', 'reference' => '1001' ], [ 'price' => 9.5 ]);
	    [ , $sentSub ] = $step('checkout', [ 'operation' => 'create', 'mode' => 'subscription', 'lines' => 'price_1, price_2', 'successUrl' => 'https://shop.example.com/ok', 'customer' => 'ana@example.com' ]);
	    [ , $s1, $r1 ] = $step('checkout', [ 'operation' => 'create', 'lines' => 'price_1', 'successUrl' => 'shop' ]);
	    [ , , $r2, $l2 ] = $step('checkout', [ 'operation' => 'create', 'lines' => '[{"name": "Mug"}]', 'currency' => 'eur', 'successUrl' => 'https://shop.example.com/ok' ]);
	    [ $link, $sentLink ] = $step('checkout', [ 'operation' => 'createLink', 'lines' => '{"name": "Box", "amount": 12, "interval": "month"}', 'currency' => 'RON', 'redirectUrl' => 'https://shop.example.com/t' ]);
	    [ $off, ] = $step('checkout', [ 'operation' => 'deactivate', 'link' => '{{ l }}' ], [ 'l' => $link ]);
	    $this->check('stripe: Checkout create: lines with an amount and of the catalog, a new customer\'s email, the reference; a subscription of an existing customer; an address or a line that is not one: '
		. 'an error; a payment link, turned off', [
		[ [ 'quantity' => '2', 'price_data' => [ 'currency' => 'eur', 'unit_amount' => '950', 'product_data' => [ 'name' => 'Mug' ] ] ], [ 'price' => 'price_1', 'quantity' => '1' ] ],
		[ 'new@example.com', '1001', 'payment', 'https://shop.example.com/ok?s={CHECKOUT_SESSION_ID}' ], 'open', [ 'cus_def', [ [ 'price' => 'price_1', 'quantity' => '1' ], [ 'price' => 'price_2', 'quantity' => '1' ] ] ],
		[ 'error', [] ], [ 'error', 'Lines, line 1: a price (price_…), or a name and an amount' ], [ 'unit_amount' => '1200', 'recurring' => [ 'interval' => 'month' ] ],
		[ 'type' => 'redirect', 'redirect' => [ 'url' => 'https://shop.example.com/t' ] ], false ], [
		$writes($sent)[0]['params']['line_items'] ?? null, array_map(fn($k) => $writes($sent)[0]['params'][$k] ?? null, [ 'customer_email', 'client_reference_id', 'mode', 'success_url' ]), $co['status'] ?? null,
		[ $writes($sentSub)[0]['params']['customer'] ?? null, $writes($sentSub)[0]['params']['line_items'] ?? null ], [ $r1, $writes($s1) ], [ $r2, $l2 ],
		array_intersect_key($writes($sentLink)[0]['params']['line_items'][0]['price_data'] ?? [], [ 'unit_amount' => 1, 'recurring' => 1 ]), $writes($sentLink)[0]['params']['after_completion'] ?? null, $off['active'] ?? null ]);

	    //customers
	    [ $byMail, ] = $step('customers', [ 'operation' => 'get', 'customer' => 'twin@example.com' ]);
	    [ $none, , $noneRoute ] = $step('customers', [ 'operation' => 'get', 'customer' => 'nobody@example.com' ]);
	    [ $new, $sent ] = $step('customers', [ 'operation' => 'create', 'name' => 'Ion', 'email' => 'ion@example.com', 'address' => '{"city": "Cluj-Napoca", "country": "RO"}', 'fields' => '{"tax_exempt": "reverse"}' ]);
	    [ , , $r1, $l1 ] = $step('customers', [ 'operation' => 'update', 'customer' => 'cus_def' ]);
	    [ $methods, ] = $step('customers', [ 'operation' => 'methods', 'customer' => 'cus_two' ]);
	    [ $portal, $sentP ] = $step('customers', [ 'operation' => 'portal', 'customer' => 'cus_def', 'returnUrl' => 'https://shop.example.com' ]);
	    [ $del, ] = $step('customers', [ 'operation' => 'delete', 'customer' => 'dan@example.com' ]);
	    $this->check('stripe: Customers get by email (the newest); none: null, not an error; create with Other fields; nothing to change: an error; saved methods; the portal; delete', [
		'cus_twin', [ null, null ], [ 'name' => 'Ion', 'email' => 'ion@example.com', 'address' => [ 'city' => 'Cluj-Napoca', 'country' => 'RO' ], 'tax_exempt' => 'reverse' ], [ 'error', 'nothing to change' ],
		[ 'pm_b', 'pm_a' ], [ 'customer' => 'cus_def', 'return_url' => 'https://shop.example.com' ], [ 'cus_one', true ] ], [
		$byMail['id'] ?? null, [ $none, $noneRoute ], $writes($sent)[0]['params'] ?? null, [ $r1, $l1 ], array_column($methods['items'] ?? [], 'id'), $writes($sentP)[0]['params'] ?? null,
		[ $del['id'] ?? null, $del['deleted'] ?? null ] ]);

	    //invoices
	    [ $inv, $sent ] = $step('invoices', [ 'operation' => 'create', 'customer' => 'cus_def', 'currency' => 'RON', 'lines' => '[{"name": "Work", "amount": "120.50", "quantity": 3}, {"price": "price_1"}]',
		'dueDays' => '15', 'then' => 'send', 'idempotencyKey' => 'k1' ]);
	    $w = $writes($sent);
	    $this->check('stripe: Invoices create: a draft Stripe does not advance, its lines (an amount of one × quantity, a price), finalized, sent; a key per request', [
		[ 'invoices', 'invoiceitems', 'invoiceitems', "invoices/{$inv['id']}/finalize", "invoices/{$inv['id']}/send" ], [ 'false', 'send_invoice', '15', 'exclude' ],
		[ 'customer' => 'cus_def', 'invoice' => $inv['id'], 'quantity' => '3', 'currency' => 'ron', 'unit_amount_decimal' => '12050', 'description' => 'Work' ], [ 'price' => 'price_1' ],
		[ 'k1:invoice', 'k1:line1', 'k1:line2', 'k1:finalize', 'k1:send' ], [ 'open', true, 37150 ] ], [
		array_column($w, 'path'), array_map(fn($k) => $w[0]['params'][$k] ?? null, [ 'auto_advance', 'collection_method', 'days_until_due', 'pending_invoice_items_behavior' ]), $w[1]['params'] ?? null,
		$w[2]['params']['pricing'] ?? null, array_column($w, 'key'), [ $inv['status'] ?? null, $inv['sent'] ?? null, $inv['total'] ?? null ] ]);
	    $had = count($db('invoices'));
	    [ , , $r1, $l1 ] = $step('invoices', [ 'operation' => 'create', 'customer' => 'cus_def', 'currency' => 'RON', 'lines' => 'price_1, price_gone' ]);
	    [ $out, $sent ] = $step('invoices', [ 'operation' => 'pay', 'invoice' => $inv['id'], 'outside' => true ]);
	    [ $draft, ] = $step('invoices', [ 'operation' => 'create', 'customer' => 'cus_def', 'currency' => 'RON', 'lines' => 'price_1' ]);
	    [ $sentDraft, ] = $step('invoices', [ 'operation' => 'send', 'invoice' => '{{ i }}' ], [ 'i' => $draft ]);
	    [ $void, ] = $step('invoices', [ 'operation' => 'void', 'invoice' => $draft['id'] ?? '' ]);
	    $this->check('stripe: Invoices: a line Stripe refuses: said, the draft deleted; marked as paid outside Stripe: nothing charged; a draft left, finalized when sent; voided', [
		'error', 'line 2: HTTP status 400: No such price: \'price_gone\' (resource_missing; parameter pricing[price]) (the draft was deleted)', 1, [ 'paid', [ 'paid_out_of_band' => 'true' ] ], 'draft', [ 'open', true ], 'void' ], [
		$r1, $l1, count($db('invoices')) - $had, [ $out['status'] ?? null, $writes($sent)[0]['params'] ?? null ], $draft['status'] ?? null, [ $sentDraft['status'] ?? null, $sentDraft['sent'] ?? null ], $void['status'] ?? null ]);

	    //subscriptions
	    [ $sub, $sent ] = $step('subscriptions', [ 'operation' => 'create', 'customer' => 'cus_def', 'lines' => '{"price": "price_team", "quantity": 5}', 'trialDays' => '14' ]);
	    $sid = $sub['id'] ?? '';
	    [ $more, $sentC ] = $step('subscriptions', [ 'operation' => 'change', 'subscription' => $sid, 'quantity' => '8', 'proration' => 'none' ]);
	    [ $end, $sentE ] = $step('subscriptions', [ 'operation' => 'cancel', 'subscription' => $sid, 'comment' => 'asked' ]);
	    [ $back, $sentB ] = $step('subscriptions', [ 'operation' => 'resume', 'subscription' => $sid ]);
	    [ , , $r1, $l1 ] = $step('subscriptions', [ 'operation' => 'resume', 'subscription' => $sid ]);
	    [ $pause, ] = $step('subscriptions', [ 'operation' => 'pause', 'subscription' => $sid ]);
	    [ $unpause, $sentU ] = $step('subscriptions', [ 'operation' => 'resume', 'subscription' => $sid ]);
	    [ $now, $sentN ] = $step('subscriptions', [ 'operation' => 'cancel', 'subscription' => $sid, 'when' => 'now' ]);
	    [ , , $r2 ] = $step('subscriptions', [ 'operation' => 'create', 'customer' => 'cus_def', 'lines' => '[{"name": "X", "amount": 5}]' ]);
	    $this->check('stripe: Subscriptions create with a trial; the quantity of its only item; cancelled at the end of the period, taken back; not paused: said; paused, resumed; cancelled now; a line '
		. 'without a catalog price: an error', [
		[ [ [ 'price' => 'price_team', 'quantity' => '5' ] ], '14', 'trialing' ], [ [ [ 'id' => 'si_0', 'quantity' => '8' ] ], 'none', 8 ], [ 'true', true ], [ [ 'cancel_at_period_end' => 'false' ], false ],
		[ 'error', "{$sid}: trialing: not paused, and not about to be cancelled" ], 'void', [ [ 'pause_collection' => '' ], null ], [ 'DELETE', 'canceled' ], 'error' ], [
		[ $writes($sent)[0]['params']['items'] ?? null, $writes($sent)[0]['params']['trial_period_days'] ?? null, $sub['status'] ?? null ],
		[ $writes($sentC)[0]['params']['items'] ?? null, $writes($sentC)[0]['params']['proration_behavior'] ?? null, $more['items']['data'][0]['quantity'] ?? null ],
		[ $writes($sentE)[0]['params']['cancel_at_period_end'] ?? null, $end['cancel_at_period_end'] ?? null ], [ $writes($sentB)[0]['params'] ?? null, $back['cancel_at_period_end'] ?? null ], [ $r1, $l1 ],
		$pause['pause_collection']['behavior'] ?? null, [ $writes($sentU)[0]['params'] ?? null, $unpause['pause_collection'] ?? null ], [ $writes($sentN)[0]['method'] ?? null, $now['status'] ?? null ], $r2 ]);

	    //catalog, finance, API
	    [ $prod, $sent ] = $step('catalog', [ 'operation' => 'createProduct', 'name' => 'Team', 'amount' => '49', 'currency' => 'EUR', 'interval' => 'month' ]);
	    [ , $sentP ] = $step('catalog', [ 'operation' => 'updateProduct', 'product' => '{{ p }}', 'setActive' => 'false' ], [ 'p' => $prod ]);
	    [ , $sentK ] = $step('catalog', [ 'operation' => 'createCoupon', 'percent' => '12,5', 'duration' => 'repeating', 'months' => '3', 'expires' => '2027-01-31' ]);
	    [ , , $r1 ] = $step('catalog', [ 'operation' => 'createCoupon', 'percent' => '10', 'amount' => '5', 'currency' => 'EUR' ]);
	    [ $promo, $sentM ] = $step('catalog', [ 'operation' => 'createPromotionCode', 'coupon' => 'co_new1', 'code' => 'SPRING15', 'maxUses' => '100' ]);
	    [ $offCode, ] = $step('catalog', [ 'operation' => 'disablePromotionCode', 'promotionCode' => '{{ c }}' ], [ 'c' => $promo ]);
	    $this->check('stripe: Catalog: a product with its monthly price; made inactive; a coupon (percent, months, until a day\'s end), a percent and an amount: an error; a promotion code (promotion[coupon]), disabled', [
		[ 'name' => 'Team', 'default_price_data' => [ 'currency' => 'eur', 'unit_amount' => '4900', 'recurring' => [ 'interval' => 'month' ] ] ], [ 'active' => 'false' ],
		[ 'percent_off' => '12.5', 'duration' => 'repeating', 'duration_in_months' => '3', 'redeem_by' => '1801439999' ], 'error', [ 'promotion' => [ 'type' => 'coupon', 'coupon' => 'co_new1' ], 'code' => 'SPRING15',
		'max_redemptions' => '100' ], false ], [
		$writes($sent)[0]['params'] ?? null, $writes($sentP)[0]['params'] ?? null, $writes($sentK)[0]['params'] ?? null, $r1, $writes($sentM)[0]['params'] ?? null, $offCode['active'] ?? null ]);
	    $seed('disputes', [ [ 'id' => 'du_1', 'object' => 'dispute', 'created' => $day, 'amount' => 1990, 'currency' => 'ron', 'reason' => 'fraudulent', 'status' => 'needs_response' ] ]);
	    [ , , , $balance ] = $step('finance', [ 'operation' => 'balance' ]);
	    [ , $sentO ] = $step('finance', [ 'operation' => 'createPayout', 'amount' => '100', 'currency' => 'RON' ]);
	    [ , $sentE ] = $step('finance', [ 'operation' => 'evidence', 'dispute' => 'du_1', 'evidence' => '{"uncategorized_text": "delivered"}' ]);
	    [ $lost, ] = $step('finance', [ 'operation' => 'closeDispute', 'dispute' => 'du_1' ]);
	    [ $api, $sentA ] = $step('api', [ 'apiMethod' => 'POST', 'apiPath' => '/v1/credit_notes', 'apiParams' => '{"invoice": "{{ i }}", "amount": 100, "out_of_band": true}' ], [ 'i' => 'in_9' ], (string)$connected->_id);
	    [ , $s1, $r1 ] = $step('api', [ 'apiMethod' => 'GET', 'apiPath' => '../v2/x' ]);
	    $this->check('stripe: Finance: the balance shown; a payout; evidence kept as a draft; a dispute accepted; API: a POST as the connected account; a path that is not one: an error, nothing sent', [
		'available: 1234.50 RON, 500 JPY', [ 'amount' => '10000', 'currency' => 'ron', 'method' => 'standard' ], [ 'evidence' => [ 'uncategorized_text' => 'delivered' ], 'submit' => 'false' ], 'lost',
		[ 'credit_note', 'acct_connected1', [ 'invoice' => 'in_9', 'amount' => '100', 'out_of_band' => 'true' ] ], [ 'error', [] ] ], [
		$balance, $writes($sentO)[0]['params'] ?? null, $writes($sentE)[0]['params'] ?? null, $lost['status'] ?? null, [ $api['object'] ?? null, $sentA[0]['account'] ?? null, $sentA[0]['params'] ?? null ], [ $r1, $s1 ] ]);

	    //AI steps' tools: what moves money or changes something is a write (not offered by default, asked for approval)
	    $A = \util\agent\Tools::class;
	    $ops = $A::operations('stripe');
	    $reads = array_keys(array_filter($ops, fn($o) => !$o['writes']));
	    sort($reads);
	    $this->check('stripe: as an AI step\'s tools: only the reading operations are offered by default', [ 'stripe_catalog_coupons', 'stripe_catalog_prices', 'stripe_catalog_product', 'stripe_catalog_products',
		'stripe_catalog_promotion_codes', 'stripe_checkout_get', 'stripe_checkout_links', 'stripe_checkout_sessions', 'stripe_customers_get', 'stripe_customers_list', 'stripe_customers_methods', 'stripe_finance_balance',
		'stripe_finance_dispute', 'stripe_finance_disputes', 'stripe_finance_payouts', 'stripe_finance_transactions', 'stripe_invoices_get', 'stripe_invoices_list', 'stripe_payments_get', 'stripe_payments_list',
		'stripe_payments_refunds', 'stripe_subscriptions_get', 'stripe_subscriptions_list' ], $reads);

	    //the event trigger: the endpoint on publish / unpublish
	    $init = $T::initConfig();
	    $node = $n('t', 'trigger::stripe', $init + [ 'credential' => $id, 'receive' => 'webhook', 'connect' => true, 'events' => [ 'checkout.session.completed' ], 'otherEvents' => 'setup_intent.succeeded', 'variable' => 'ev' ]);
	    $wf = $this->workflow('stripe event', [ $node, $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ ev.object.id }}' ]), $e('e1', 't', 's') ]);
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $errors = json_encode($this->errorsOf('stripe event bad', [ $n('t', 'trigger::stripe', $T::initConfig() + [ 'credential' => $id, 'receive' => 'webhook', 'connect' => false, 'events' => [], 'otherEvents' => 'Bad!' ]) ]));
	    $requests();
	    $msg = $T::onPublish($wf, $node);
	    $sent = $writes($requests());
	    $first = array_values($db('webhook_endpoints'));
	    $state = $om->findOne('TriggerState', [ 'wf' => $wf->_id, 'node' => 't' ])?->dataArray();
	    $node2 = array_replace_recursive($node, [ 'config' => [ 'events' => [ 'invoice.paid' ], 'otherEvents' => '' ] ]);
	    $T::onPublish($wf, $node2);
	    $changed = array_values($db('webhook_endpoints'));
	    $this->check('stripe: event: valid; what is missing said; published: the endpoint made (events, version), its secret kept encrypted; other events: the same endpoint changed', [
		true, [ true, true ], 'Stripe sends 2 event types to this workflow (webhook endpoint made now)', [ $init['url'], [ 'checkout.session.completed', 'setup_intent.succeeded' ], $S::VERSION, 'false' ],
		[ 'whsec_we_new1', false ], [ [ 'we_new1', [ 'invoice.paid' ] ] ] ], [
		$wf->validates(), [ str_contains($errors, 'the signing secret of the webhook endpoint'), str_contains($errors, 'not a name of an event') ], $msg,
		array_map(fn($k) => $sent[0]['params'][$k] ?? null, [ 'url', 'enabled_events', 'api_version', 'connect' ]), [ $T::secretOf($wf, $node), str_contains(json_encode($state), 'whsec_') ],
		array_map(fn($w) => [ $w['id'], $w['enabled_events'] ], $changed) ]);
	    //the kept secret lost: made again; the credential changed: the old one's deleted, the platform's endpoint for the connected account
	    $om->updateOne('TriggerState', [ 'wf' => $wf->_id, 'node' => 't' ], [ '$unset' => [ 'data.endpoint' => '' ] ]);
	    $T::onPublish($wf, $node);
	    $remade = count($db('webhook_endpoints'));
	    $node3 = array_replace_recursive($node, [ 'config' => [ 'credential' => (string)$connected->_id ] ]);
	    $requests();
	    $T::onPublish($wf, $node3);
	    $sent = $requests();
	    $create = array_values(array_filter($sent, fn($s) => $s['method'] === 'POST'))[0] ?? [];
	    $left = count($db('webhook_endpoints'));
	    $msg = $T::onUnpublish($wf, $node3);
	    $this->check('stripe: event: the secret lost: one new endpoint, not two; a connected account: an endpoint of the platform (connect, no Stripe-Account); unpublished: deleted, its secret forgotten', [
		1, [ 'true', '' ], 1, 'Stripe no longer sends its events here (webhook endpoint deleted)', [], '' ], [
		$remade, [ $create['params']['connect'] ?? null, $create['account'] ?? null ], $left, $msg, $db('webhook_endpoints'), $T::secretOf($wf, $node3) ]);

	    //polling
	    $poll = array_replace_recursive($node, [ 'config' => [ 'receive' => 'poll', 'events' => array_keys($T::EVENTS), 'otherEvents' => '' ] ]);
	    $poll['config']['events'] = array_keys($T::EVENTS);
	    $t0 = time() - 1000;
	    $ev = fn($i, $at, $type) => [ 'id' => "evt_{$i}", 'object' => 'event', 'type' => $type, 'created' => $at, 'livemode' => false, 'data' => [ 'object' => [ 'id' => "in_{$i}", 'object' => 'invoice' ] ] ];
	    $seed('events', [ $ev(1, $t0 - 50, 'invoice.paid'), $ev(2, $t0 + 10, 'invoice.paid'), $ev(3, $t0 + 10, 'customer.created'), $ev(4, $t0 + 20, 'setup_intent.created') ]);
	    $keep = fn($x) => $x->save();
	    [ $data, $none ] = $T::check($wf, $poll, [], $t0);
	    $requests();
	    [ $data, $some ] = $T::check($wf, $poll, $data, null, $keep);
	    $sent = $requests();
	    [ $data, $same ] = $T::check($wf, $poll, $data, null, $keep);
	    $seed('events', [ $ev(2, $t0 + 10, 'invoice.paid'), $ev(5, $t0 + 5, 'invoice.paid'), $ev(6, $t0 + 600, 'payout.paid') ]);
	    [ $data, $late ] = $T::check($wf, $poll, $data, null, $keep);
	    $newest = $T::startNow($wf, $poll);
	    $ids = fn($list) => array_map(fn($x) => $x->getVariable('ev')['id'] ?? null, $list);
	    $this->check('stripe: event by polling: the first check only notes where it starts; then the events since, the oldest first, 20 types a request; once each; one listed late; Run: the newest', [
		0, [ 'evt_2', 'evt_3' ], [ 20, 15 ], 0, [ 'evt_5', 'evt_6' ], $t0 + 600, [ 'evt_6' ] ], [
		count($none), $ids($some), array_map(fn($s) => count($s['params']['types']), $sent), count($same), $ids($late), $data['since'], $ids($newest['executions']) ]);

	    //the address
	    $byHand = array_replace_recursive($wf->nodes['t'], [ 'config' => [ 'connect' => false, 'signingSecret' => 'whsec_hand' ] ]);
	    $wf->nodes = array_replace($wf->nodes, [ 't' => $byHand ]);
	    $wf->save();
	    $version = $om->create('WfVersion', [ 'aid' => $wf->aid, 'project' => $wf->project, 'wf' => $wf->_id, 'number' => 1, 'name' => (string)$wf->name, 'nodes' => $wf->nodes ]);
	    $version->save();
	    $wf->version = $version->_id;
	    $wf->status = \models\Workflow::PUBLISHED;
	    $wf->save();
	    $u = parse_url($init['url']);
	    $resolve = $u['host'] . ':' . ($u['port'] ?? 443) . ':127.0.0.1';
	    $post = function($secret, array $over = []) use ($init, $sign, $resolve) {
		$body = json_encode($over + [ 'id' => 'evt_hook', 'object' => 'event', 'api_version' => '2026-12-16.endive', 'created' => 1766000000, 'type' => 'checkout.session.completed', 'livemode' => false,
		    'data' => [ 'object' => [ 'id' => 'cs_1', 'object' => 'checkout.session', 'amount_total' => 1990 ] ] ]);
		$ch = curl_init($init['url']);
		curl_setopt_array($ch, [ CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
		    CURLOPT_HTTPHEADER => [ 'Content-Type: application/json', 'Stripe-Signature: ' . $sign($body, $secret) ], CURLOPT_RESOLVE => [ $resolve ], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0 ]);
		$answer = json_decode((string)curl_exec($ch), true);
		return [ (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer['state'] ?? null ];
	    };
	    $before = array_map(fn($x) => $x->_id, iterator_to_array($om->find('WfExecution', [ 'wf' => $wf->_id ]), false));
	    [ $status ] = $post('whsec_wrong');
	    if ($status === 0) {
		echo "  skipped: the event trigger's address (this installation's web server cannot be reached from here)\n";
	    } else {
		$answers = [ $status, $post('whsec_hand', [ 'livemode' => true ])[0], $post('whsec_hand', [ 'type' => 'invoice.paid' ]), $post('whsec_hand'), $post('whsec_hand') ];
		$run = $om->findOne('WfExecution', [ 'wf' => $wf->_id, '_id' => [ '$nin' => $before ] ]);
		$v = $run?->getVariable('ev') ?? [];
		$this->check('stripe: event: a wrong signature, a live event for a test key: refused; an event not chosen ignored; a signed one starts one run; delivered again: no second run', [
		    [ 401, 403, [ 200, 'ignored' ], [ 200, 'accepted' ], [ 200, 'duplicate' ] ], 1, [ 'evt_hook', 'checkout.session.completed', '2025-12-17T19:33:20Z', 1990, null ], true ], [
		    $answers, $om->count('WfExecution', [ 'wf' => $wf->_id ]) - count($before), [ $v['id'] ?? null, $v['type'] ?? null, $v['created'] ?? null, $v['object']['amount_total'] ?? null, $v['previous'] ?? null ],
		    isset($v['received_at']) ]);
	    }
	} finally {
	    $S::$testUrl = null;
	    foreach($wfs as $wf) {
		foreach($om->find('WfExecution', [ 'wf' => $wf->_id ]) as $x) {
		    foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
			$job->delete();
		    $x->delete();
		}
		foreach($om->find('WfVersion', [ 'wf' => $wf->_id ]) as $v)
		    $v->delete();
	    }
	    foreach($creds as $c)
		$c->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
