<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe Checkout - pages of Stripe where the customer pays. Operations (setting `operation`):
	create        a checkout session: a page for one customer and one payment (or subscription), open for at most 24 hours; the result's `url` is its address
	get           a session with its lines (line_items)
	sessions      the sessions of a customer, a status or a period
	expire        an open session closed
	createLink    a payment link: an address that can be shared and paid many times
	links         the payment links
	deactivate    a payment link turned off / on again
	activate
    Lines: prices of the catalog, or names and amounts (NodeAppStripe::linesOf)
*/

namespace plugins\Stripe\models\node;

class NodeAppStripeCheckout extends NodeAppStripe {
    public static $name = 'stripe-checkout';
    public static $label = 'Stripe Checkout';
    public static $icon = 'bi-cart-check';
    public static $defaultOperation = 'create';
    public static $defaultVariable = 'checkout';

    const OPERATIONS = [
	'create' => 'Create a checkout page',
	'get' => 'Get a checkout session',
	'sessions' => 'List checkout sessions',
	'expire' => 'Expire a checkout session',
	'createLink' => 'Create a payment link',
	'links' => 'List payment links',
	'deactivate' => 'Deactivate a payment link',
	'activate' => 'Activate a payment link',
    ];
    const CREDENTIAL_OPS = [ 'create', 'get', 'sessions', 'expire', 'createLink', 'links', 'deactivate', 'activate' ];
    const WRITES = [ 'create', 'expire', 'createLink', 'deactivate', 'activate' ];
    const LISTS = [ 'sessions', 'links' ];
    const MODES = [ 'payment' => 'A payment', 'subscription' => 'A subscription' ];
    const STATUSES = [ '' => 'All', 'open' => 'Open', 'complete' => 'Complete', 'expired' => 'Expired' ];

    protected static function operationFields() {
	$make = [ 'create', 'createLink' ];
	return array_merge([
	    self::field('mode', 'For', [ 'create' ], [ 'type' => 'select', 'required' => true, 'default' => 'payment', 'choices' => self::MODES, 'ui' => [ 'width' => 4 ] ]),
	    self::linesField($make, 'Price IDs separated by commas, or a JSON list: {"price": "price_…", "quantity": 2} or {"name": "Mug", "amount": "19.90", "quantity": 1}; with "interval": "month" for a subscription'),
	    self::currencyField($make, [ 'required' => false, 'help' => 'Of the lines with an amount, e.g. EUR' ]),
	    self::unitField($make),
	    self::field('successUrl', 'After the payment, go to', [ 'create' ], [ 'required' => true, 'help' => 'https://…; {CHECKOUT_SESSION_ID} in it is replaced by the session\'s ID', 'ui' => [ 'expression' => 'text' ] ]),
	    self::field('cancelUrl', 'Back to', [ 'create' ], [ 'help' => 'Where the page\'s back arrow leads; empty: no arrow', 'ui' => [ 'expression' => 'text' ] ]),
	    self::field('redirectUrl', 'After the payment, go to', [ 'createLink' ], [ 'help' => 'https://…; empty: Stripe\'s confirmation page', 'ui' => [ 'expression' => 'text' ] ]),
	    self::customerField([ 'create', 'sessions' ], [ 'help' => 'Its ID, its email, or a Stripe object of the customer. Create: an email that no customer has is filled in on the page; empty: asked there' ]),
	    self::field('reference', 'Reference', [ 'create' ], [ 'help' => 'Yours, e.g. the order\'s number: client_reference_id of the session and its events', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('promotionCodes', 'Promotion codes', $make, [ 'type' => 'switch', 'default' => false, 'help' => 'The customer may enter one', 'ui' => [ 'width' => 6 ] ]),
	    self::field('session', 'Checkout session', [ 'get', 'expire' ], [ 'required' => true, 'help' => 'Its ID (cs_…), or the session of an event', 'ui' => [ 'expression' => true ] ]),
	    self::field('link', 'Payment link', [ 'deactivate', 'activate' ], [ 'required' => true, 'help' => 'Its ID (plink_…), or a payment link of the list', 'ui' => [ 'expression' => true ] ]),
	    self::field('status', 'Status', [ 'sessions' ], [ 'type' => 'select', 'choices' => self::STATUSES, 'ui' => [ 'width' => 6 ] ]),
	    self::field('active', 'Show', [ 'links' ], [ 'type' => 'select', 'choices' => self::ACTIVE, 'ui' => [ 'width' => 6 ] ]),
	], self::periodFields([ 'sessions' ]), self::changeFields($make, $make));
    }

    protected static function address($t, $label, $required = false) {
	if ($t === '' && !$required)
	    return null;
	//Stripe's {CHECKOUT_SESSION_ID} is not a character of an address
	if (!\util\Validator::rule('httpUrl', str_replace('{CHECKOUT_SESSION_ID}', 'x', $t)))
	    throw new \RuntimeException("{$label}: an address (https://…)");
	return $t;
    }

    //the customer's parameters: customer, or customer_email for an email that is not exactly one customer's
    protected function buyer(\Closure $value) {
	$v = $value('customer');
	$t = is_array($v) ? '' : trim(\util\Expression::toText($v));
	if (str_contains($t, '@')) {
	    $found = $this->customersByEmail($t);
	    return count($found) === 1 ? [ 'customer' => (string)$found[0]['id'] ] : [ 'customer_email' => $t ];
	}
	return [ 'customer' => $this->customerOf($value) ];
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$S = $this->client;
	switch($operation) {
	    case 'create':
		$mode = isset(self::MODES[(string)$this->cfg('mode', 'payment')]) ? (string)$this->cfg('mode', 'payment') : 'payment';
		$c = $S->post('checkout/sessions', $this->changes([ 'mode' => $mode, 'line_items' => $this->lineItems($text, $value), 'success_url' => self::address($text('successUrl'), 'After the payment, go to', true),
		    'cancel_url' => self::address($text('cancelUrl'), 'Back to'), 'client_reference_id' => $text('reference'),
		    'allow_promotion_codes' => $this->cfg('promotionCodes', false) ? true : null ] + $this->buyer($value), $value), $this->keyOf($text));
		return [ $c, self::summary($c) ];
	    case 'get':
		$c = $S->get('checkout/sessions/' . rawurlencode($this->requiredId($value, 'session', 'checkout.session', 'Checkout session')), [ 'expand' => [ 'line_items' ] ]);
		return [ $c, self::summary($c) ];
	    case 'sessions':
		return $this->listOf('checkout/sessions', [ 'customer' => $this->customerOf($value), 'status' => (string)$this->cfg('status', '') ] + $this->period($text), 'checkout session');
	    case 'expire':
		$c = $S->post('checkout/sessions/' . rawurlencode($this->requiredId($value, 'session', 'checkout.session', 'Checkout session')) . '/expire');
		return [ $c, self::summary($c) ];
	    case 'createLink':
		$to = self::address($text('redirectUrl'), 'After the payment, go to');
		$l = $S->post('payment_links', $this->changes([ 'line_items' => $this->lineItems($text, $value), 'allow_promotion_codes' => $this->cfg('promotionCodes', false) ? true : null,
		    'after_completion' => $to !== null ? [ 'type' => 'redirect', 'redirect' => [ 'url' => $to ] ] : null ], $value), $this->keyOf($text));
		return [ $l, ($l['id'] ?? '?') . ': ' . ($l['url'] ?? '') ];
	    case 'links':
		return $this->listOf('payment_links', [ 'active' => (string)$this->cfg('active', '') ], 'payment link');
	    case 'deactivate':
	    case 'activate':
		$l = $S->post('payment_links/' . rawurlencode($this->requiredId($value, 'link', 'payment_link', 'Payment link')), [ 'active' => $operation === 'activate' ]);
		return [ $l, ($l['id'] ?? '?') . (!empty($l['active']) ? ' active' : ' inactive') ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }

    protected static function summary(array $c) {
	return ($c['id'] ?? '?') . ': ' . (isset($c['amount_total'], $c['currency']) ? \plugins\Stripe\util\Stripe::shown($c['amount_total'], $c['currency']) . ', ' : '') . ($c['status'] ?? '?')
	    . (isset($c['payment_status']) ? ", {$c['payment_status']}" : '');
    }
}
