<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: the base of the Stripe steps (Payments, Checkout, Customers, Invoices, Subscriptions, Catalog, Finance, API; not registered itself), a step of
    operations (models\node\NodeAppOperations) through a Stripe credential of the project (CredentialStripe, provides `stripe`; plugins\Stripe\util\Stripe). What they share:
	- amounts: Amounts are in (`unit`): `major`, as written (19.90), the default; `minor`, as Stripe gives them (1990, e.g. {{ stripe.object.amount }}). Results: Stripe's
	  own objects, amounts in the smallest unit
	- Stripe's objects in a setting: an ID, the object, or another one that refers to it (idOf: a checkout session's customer, a charge's payment)
	- Metadata, Other fields (a JSON object merged into a change's parameters, as Stripe names them), Idempotency key (the same key: Stripe does it once in 24 hours, so an event
	  delivered twice does not refund or charge twice)
	- lists: { items, count, total, truncated }, newest first; Stripe has no totals: `total` is null when truncated
*/

namespace plugins\Stripe\models\node;

use plugins\Stripe\util\Stripe;

abstract class NodeAppStripe extends \models\node\NodeAppOperations {
    public static $icon = 'bi-stripe';
    public static $category = 'commerce';
    public static $capability = 'stripe';
    public static $credentialLabel = 'Stripe credential';

    const DEFAULT_ITEMS = 250;
    const UNITS = [ 'major' => 'As written: 19.90', 'minor' => 'As Stripe gives them: 1990' ];
    const ACTIVE = [ '' => 'All', 'true' => 'Active', 'false' => 'Inactive' ];
    //the IDs with a fixed prefix (the others may be the account's own: customers, products, coupons)
    const PREFIXES = [ 'payment_intent' => 'pi_', 'charge' => '(ch|py)_', 'invoice' => 'in_', 'subscription' => 'sub_', 'price' => 'price_|plan_', 'payment_method' => '(pm|card|src|ba)_',
	'checkout.session' => 'cs_', 'payment_link' => 'plink_', 'promotion_code' => 'promo_', 'dispute' => '(dp|du)_', 'payout' => 'po_' ];

    // ------------------------------------------------------------------------------------
    //settings

    //the amount, its currency and how it is written; $more: of the amount's field
    protected static function amountFields(array $ops, array $currencyOps, array $more = []) {
	return [
	    self::field('amount', 'Amount', $ops, $more + [ 'ui' => [ 'expression' => 'text', 'width' => 4 ] ]),
	    self::currencyField($currencyOps),
	    self::unitField($ops),
	];
    }

    protected static function currencyField(array $ops, array $more = []) {
	return self::field('currency', 'Currency', $ops, $more + [ 'required' => true, 'help' => 'e.g. EUR', 'ui' => [ 'expression' => 'text', 'width' => 4 ] ]);
    }

    protected static function unitField(array $ops) {
	return self::field('unit', 'Amounts are in', $ops, [ 'type' => 'select', 'default' => 'major', 'choices' => self::UNITS,
	    'help' => 'Amounts of a Stripe result or event are in the smallest unit (cents)', 'ui' => [ 'width' => 4 ] ]);
    }

    protected static function customerField(array $ops, array $more = []) {
	return self::field('customer', 'Customer', $ops, $more + [ 'help' => 'Its ID, its email, or a Stripe object of the customer', 'ui' => [ 'expression' => true, 'width' => 6 ] ]);
    }

    protected static function linesField(array $ops, $help) {
	return self::field('lines', 'Lines', $ops, [ 'type' => 'textarea', 'required' => true, 'help' => $help, 'ui' => [ 'rows' => 4, 'expression' => true, 'code' => true ] ]);
    }

    //the days of a list
    protected static function periodFields(array $ops) {
	return [
	    self::field('since', 'Created from', $ops, [ 'help' => 'A date, or e.g. -7 days (UTC)', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('until', 'Created until', $ops, [ 'help' => 'A date (that day included), or a time', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	];
    }

    protected static function searchField(array $ops, $example) {
	return self::field('search', 'Search', $ops, [ 'help' => "Stripe's search syntax, e.g. {$example}; used without the other filters. What was changed in the last minute may be missing",
	    'ui' => [ 'expression' => 'text' ] ]);
    }

    //Metadata, Other fields (of $inputs) and the Idempotency key (of $keyed)
    protected static function changeFields(array $inputs, array $keyed, ?array $metadata = null) {
	return [
	    self::field('metadata', 'Metadata', $metadata ?? $inputs, [ 'type' => 'textarea', 'help' => 'A JSON object of texts kept on the Stripe object, e.g. {"order": "1001"}',
		'ui' => [ 'rows' => 2, 'expression' => true, 'code' => true, 'advanced' => true ] ]),
	    self::field('fields', 'Other fields', $inputs, [ 'type' => 'textarea', 'help' => 'A JSON object merged into the request, as Stripe\'s API names the parameters',
		'ui' => [ 'rows' => 3, 'expression' => true, 'code' => true, 'advanced' => true ] ]),
	    self::field('idempotencyKey', 'Idempotency key', $keyed, [ 'help' => 'With the same key and values, Stripe does it only once in 24 hours, e.g. refund-{{ stripe.id }}; empty: each run does it',
		'ui' => [ 'expression' => 'text', 'advanced' => true ] ]),
	];
    }

    // ------------------------------------------------------------------------------------
    //values

    //an amount setting in the smallest unit; null when empty
    protected function amountOf($raw, $currency, $label = 'Amount') {
	$t = trim(\util\Expression::toText($raw));
	if ($t === '')
	    return null;
	if ($this->cfg('unit', 'major') !== 'minor')
	    return Stripe::minor($t, $currency, $label);
	if (!preg_match('/^\d{1,12}$/', $t))
	    throw new \RuntimeException("{$label}: not a whole number of the smallest unit: `" . mb_substr($t, 0, 40) . '`');
	return (int)$t;
    }

    //the amount setting, more than 0
    protected function requiredAmount(\Closure $text, $currency, $label = 'Amount') {
	$n = $this->amountOf($text('amount'), $currency, $label);
	if (!$n)
	    throw new \RuntimeException("{$label}: required, more than 0");
	return $n;
    }

    protected function currencyOf(\Closure $text) {
	$c = strtolower($text('currency'));
	if (!preg_match('/^[a-z]{3}$/', $c))
	    throw new \RuntimeException('Currency: a three-letter code, such as EUR');
	return $c;
    }

    //the ID of a $type object (Stripe's `object` name): an ID, the object itself, or an object that refers to one ($v[$type]: an ID or the object). '' when empty
    public static function idOf($v, $type, $label) {
	if (is_array($v)) {
	    if (($v['object'] ?? '') !== $type && !empty($v[$type]))
		$v = $v[$type];
	    elseif (isset($v['object']) && $v['object'] !== $type)
		throw new \RuntimeException("{$label}: a Stripe {$v['object']} without a {$type}");
	    if (is_array($v))
		$v = $v['id'] ?? '';
	}
	$id = trim(\util\Expression::toText($v));
	$prefix = self::PREFIXES[$type] ?? '';
	if ($id !== '' && !preg_match('/^' . ($prefix !== '' ? "({$prefix})" : '') . '[A-Za-z0-9_.\-]{1,255}$/', $id))
	    throw new \RuntimeException("{$label}: not an ID of a Stripe {$type}: `" . mb_substr($id, 0, 80) . '`');
	return $id;
    }

    protected function requiredId(\Closure $value, $key, $type, $label) {
	$id = self::idOf($value($key), $type, $label);
	if ($id === '')
	    throw new \RuntimeException("{$label}: required");
	return $id;
    }

    //the customers with an email (Stripe matches it as written), the newest first, at most 2
    protected function customersByEmail($email) {
	return (array)($this->client->get('customers', [ 'email' => $email, 'limit' => 2 ])['data'] ?? []);
    }

    //the ID of the setting `customer`: '' when empty; an email that several customers have is refused (which one to charge or change?)
    protected function customerOf(\Closure $value, $required = false) {
	$v = $value('customer');
	$t = is_array($v) ? '' : trim(\util\Expression::toText($v));
	if (str_contains($t, '@')) {
	    $found = $this->customersByEmail($t);
	    if (count($found) !== 1)
		throw new \RuntimeException($found ? "Customer: several customers have the email {$t}: give the customer's ID" : "Customer: no customer has the email {$t}");
	    return (string)$found[0]['id'];
	}
	$id = self::idOf($v, 'customer', 'Customer');
	if ($id === '' && $required)
	    throw new \RuntimeException('Customer: required');
	return $id;
    }

    //Metadata as texts
    protected function metadataOf(\Closure $value) {
	return array_map(fn($v) => is_array($v) ? \util\JSON::encode($v) : \util\Expression::toText($v), $this->jsonOf($value, 'metadata', 'Metadata'));
    }

    //a change's parameters: what is given (not null, not ''), Metadata, Other fields (theirs win)
    protected function changes(array $params, \Closure $value) {
	$params = array_filter($params, fn($v) => $v !== null && $v !== '');
	if ($meta = $this->metadataOf($value))
	    $params['metadata'] = $meta;
	return array_replace($params, $this->jsonOf($value, 'fields', 'Other fields'));
    }

    //the Idempotency key of the step, of its request $part when it sends several ('' : none given)
    protected function keyOf(\Closure $text, $part = '') {
	$key = $text('idempotencyKey');
	return $key === '' ? '' : mb_substr($key, 0, 200) . ($part !== '' ? ":{$part}" : '');
    }

    //`created` of the list's period
    protected function period(\Closure $text) {
	$created = [];
	foreach([ 'since' => 'Created from', 'until' => 'Created until' ] as $k => $label) {
	    $t = $text($k);
	    if ($t === '')
		continue;
	    try {
		$d = new \DateTimeImmutable($t, new \DateTimeZone('UTC'));
	    } catch (\Exception $e) {
		throw new \RuntimeException("{$label}: not a date: `" . mb_substr($t, 0, 40) . '`');
	    }
	    if ($k === 'until' && preg_match('/^\d{4}-\d\d-\d\d$/', $t))
		$d = $d->setTime(23, 59, 59);
	    $created[$k === 'since' ? 'gte' : 'lte'] = $d->getTimestamp();
	}
	return $created ? [ 'created' => $created ] : [];
    }

    //a list: [ { items, count, total, truncated }, summary ]; $search: Stripe's search ('' : the list, by $filters)
    protected function listOf($path, array $filters, $what, $search = '') {
	$filters = array_filter($filters, fn($v) => $v !== null && $v !== '' && $v !== []);
	if ($search !== '' && $filters)
	    throw new \RuntimeException('Search: not together with the other filters (' . implode(', ', array_keys($filters)) . '): write them in the search');
	[ $items, $truncated ] = $search !== '' ? $this->client->all("{$path}/search", [ 'query' => $search ], $this->maxItems()) : $this->client->all($path, $filters, $this->maxItems());
	return [ [ 'items' => $items, 'count' => count($items), 'total' => $truncated ? null : count($items), 'truncated' => $truncated ],
	    \util\Format::plural(count($items), $what) . ($truncated ? ' (more left out)' : '') ];
    }

    //the lines of a checkout, payment link, invoice or subscription: a list of { price, quantity } (a price of the catalog) or { name, amount, quantity, interval } (a price made here,
    //in $currency; $currency null: not accepted), one such object, or price IDs separated by commas: [ [ price | name + minor, quantity, interval ] ]
    protected function linesOf(\Closure $value, $currency) {
	$v = $value('lines');
	if (is_string($v)) {
	    $t = trim($v);
	    $v = $t !== '' && ($t[0] === '[' || $t[0] === '{') ? json_decode($t, true) : self::texts($t);
	    if (!is_array($v))
		throw new \RuntimeException('Lines: not JSON (' . json_last_error_msg() . ')');
	}
	if (is_array($v) && $v && !array_is_list($v))
	    $v = [ $v ];
	if (!is_array($v) || !$v)
	    throw new \RuntimeException('Lines: required');
	$lines = [];
	foreach($v as $i => $l) {
	    $label = 'Lines, line ' . ($i + 1);
	    if (is_scalar($l))
		$l = [ 'price' => $l ];
	    if (!is_array($l))
		throw new \RuntimeException("{$label}: an object, or a price ID");
	    $q = trim(\util\Expression::toText($l['quantity'] ?? 1));
	    if (!preg_match('/^\d{1,9}$/', $q))
		throw new \RuntimeException("{$label}: quantity: not a whole number: `" . mb_substr($q, 0, 40) . '`');
	    $line = [ 'quantity' => (int)$q ];
	    if (!empty($l['price']))
		$line['price'] = self::idOf($l['price'], 'price', $label);
	    else {
		if ($currency === null)
		    throw new \RuntimeException("{$label}: a price of the catalog is needed (price: price_…)");
		$line['name'] = trim(\util\Expression::toText($l['name'] ?? $l['description'] ?? ''));
		$line['minor'] = $this->amountOf($l['amount'] ?? '', $currency, "{$label}: amount");
		if ($line['name'] === '' || $line['minor'] === null)
		    throw new \RuntimeException("{$label}: a price (price_…), or a name and an amount");
		$line['interval'] = trim((string)($l['interval'] ?? ''));
		if ($line['interval'] !== '' && !in_array($line['interval'], [ 'day', 'week', 'month', 'year' ], true))
		    throw new \RuntimeException("{$label}: interval: day, week, month or year");
	    }
	    $lines[] = $line;
	}
	return $lines;
    }

    //whether a line needs the currency (a price made here)
    protected static function needsCurrency($raw) {
	return (bool)preg_match('/"(amount|name|description)"\s*:/', is_string($raw) ? $raw : (string)json_encode($raw));
    }

    //line_items of a checkout session or payment link
    protected function lineItems(\Closure $text, \Closure $value) {
	$currency = self::needsCurrency($value('lines')) ? $this->currencyOf($text) : null;
	return array_map(fn($l) => isset($l['price']) ? [ 'price' => $l['price'], 'quantity' => $l['quantity'] ] : [ 'quantity' => $l['quantity'], 'price_data' => [ 'currency' => $currency,
	    'unit_amount' => $l['minor'], 'product_data' => [ 'name' => $l['name'] ] ] + ($l['interval'] !== '' ? [ 'recurring' => [ 'interval' => $l['interval'] ] ] : []) ], $this->linesOf($value, $currency));
    }
}
