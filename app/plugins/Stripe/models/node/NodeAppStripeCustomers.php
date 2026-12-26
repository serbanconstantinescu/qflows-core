<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe Customers - the account's customers. Operations (setting `operation`):
	list       the customers with an email, of a period, or those a search finds
	get        a customer by its ID, its email or an object of theirs; not found: null (no error), so a workflow can create it. Several with the email: the newest
	create     a customer: name, email, phone, address, description
	update     what is not empty of those
	delete     a customer deleted for good, with their subscriptions cancelled at once
	methods    the payment methods saved on a customer
	portal     the address of Stripe's page where the customer manages their subscriptions, cards and invoices (short-lived)
*/

namespace plugins\Stripe\models\node;

class NodeAppStripeCustomers extends NodeAppStripe {
    public static $name = 'stripe-customers';
    public static $label = 'Stripe Customers';
    public static $icon = 'bi-person-badge';
    public static $defaultOperation = 'list';
    public static $defaultVariable = 'customer';

    const OPERATIONS = [
	'list' => 'List customers',
	'get' => 'Get a customer',
	'create' => 'Create a customer',
	'update' => 'Update a customer',
	'delete' => 'Delete a customer',
	'methods' => 'List saved payment methods',
	'portal' => 'Create a customer portal address',
    ];
    const CREDENTIAL_OPS = [ 'list', 'get', 'create', 'update', 'delete', 'methods', 'portal' ];
    const WRITES = [ 'create', 'update', 'delete', 'portal' ];
    const LISTS = [ 'list', 'methods' ];

    protected static function operationFields() {
	$write = [ 'create', 'update' ];
	return array_merge([
	    self::searchField([ 'list' ], 'email~"example.com" AND created>1767225600'),
	    self::customerField([ 'get', 'update', 'delete', 'methods', 'portal' ], [ 'required' => true ]),
	    self::field('name', 'Name', $write, [ 'help' => 'Update: empty is unchanged', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('email', 'Email', [ 'list', 'create', 'update' ], [ 'help' => 'List: only with this email, as written in Stripe', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('phone', 'Phone', $write, [ 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('description', 'Description', $write, [ 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('address', 'Address', $write, [ 'type' => 'textarea', 'help' => 'A JSON object: line1, line2, city, state, postal_code, country (two letters)',
		'ui' => [ 'rows' => 2, 'expression' => true, 'code' => true ] ]),
	    self::field('returnUrl', 'Back to', [ 'portal' ], [ 'help' => 'Where the page leads back; empty: as the portal is set in Stripe', 'ui' => [ 'expression' => 'text' ] ]),
	], self::periodFields([ 'list' ]), self::changeFields($write, [ 'create' ]));
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$S = $this->client;
	switch($operation) {
	    case 'list':
		return $this->listOf('customers', [ 'email' => $text('email') ] + $this->period($text), 'customer', $text('search'));
	    case 'get':
		$v = $value('customer');
		$t = is_array($v) ? '' : trim(\util\Expression::toText($v));
		if (str_contains($t, '@')) {
		    $c = $this->customersByEmail($t)[0] ?? null;
		    return [ $c, $c ? self::summary($c) : "no customer has the email {$t}" ];
		}
		$c = $S->get('customers/' . rawurlencode($this->customerOf($value, true)));
		return !empty($c['deleted']) ? [ null, "{$c['id']}: deleted" ] : [ $c, self::summary($c) ];
	    case 'create':
	    case 'update':
		$params = $this->changes([ 'name' => $text('name'), 'email' => $text('email'), 'phone' => $text('phone'), 'description' => $text('description'),
		    'address' => $this->jsonOf($value, 'address', 'Address') ?: null ], $value);
		if (!$params)
		    throw new \RuntimeException($operation === 'create' ? 'a name or an email is needed' : 'nothing to change');
		$c = $S->post('customers' . ($operation === 'update' ? '/' . rawurlencode($this->customerOf($value, true)) : ''), $params, $operation === 'create' ? $this->keyOf($text) : '');
		return [ $c, self::summary($c) . ($operation === 'create' ? ' created' : ' updated') ];
	    case 'delete':
		$c = $S->delete('customers/' . rawurlencode($this->customerOf($value, true)));
		return [ $c, ($c['id'] ?? '?') . ' deleted' ];
	    case 'methods':
		return $this->listOf('customers/' . rawurlencode($this->customerOf($value, true)) . '/payment_methods', [], 'payment method');
	    case 'portal':
		$p = $S->post('billing_portal/sessions', array_filter([ 'customer' => $this->customerOf($value, true), 'return_url' => $text('returnUrl') ]));
		return [ $p, 'a portal address for ' . ($p['customer'] ?? '?') ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }

    protected static function summary(array $c) {
	return ($c['id'] ?? '?') . (!empty($c['email']) ? " ({$c['email']})" : '');
    }
}
