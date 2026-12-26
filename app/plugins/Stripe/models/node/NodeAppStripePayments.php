<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe Payments - the account's payments (PaymentIntents) and refunds. Operations (setting `operation`):
	list      the payments of a customer or a period, or those a search finds
	get       a payment with its last charge (latest_charge: the receipt, the card); by its ID, its charge's, or a checkout session, refund or dispute of it
	charge    a saved payment method of a customer charged now, the customer not present (off_session, confirm): the method given, else the customer's default, else their only one;
	          Only authorize: captured later. A declined card or one that asks for the customer: an error (Stripe's code)
	capture   an authorized payment captured, whole or a part (the rest is released)
	cancel    a payment not completed cancelled
	refund    a payment refunded, whole (what is left of it) or a part
	refunds   the refunds, of a payment or a period
*/

namespace plugins\Stripe\models\node;

use plugins\Stripe\util\Stripe;

class NodeAppStripePayments extends NodeAppStripe {
    public static $name = 'stripe-payments';
    public static $label = 'Stripe Payments';
    public static $icon = 'bi-credit-card';
    public static $defaultOperation = 'list';
    public static $defaultVariable = 'payment';

    const OPERATIONS = [
	'list' => 'List payments',
	'get' => 'Get a payment',
	'charge' => 'Charge a saved payment method',
	'capture' => 'Capture an authorized payment',
	'cancel' => 'Cancel a payment',
	'refund' => 'Refund a payment',
	'refunds' => 'List refunds',
    ];
    const CREDENTIAL_OPS = [ 'list', 'get', 'charge', 'capture', 'cancel', 'refund', 'refunds' ];
    const WRITES = [ 'charge', 'capture', 'cancel', 'refund' ];
    const LISTS = [ 'list', 'refunds' ];
    const REFUND_REASONS = [ '' => 'Not given', 'requested_by_customer' => 'Requested by the customer', 'duplicate' => 'Duplicate', 'fraudulent' => 'Fraudulent (blocks the card and email)' ];
    const CANCEL_REASONS = [ '' => 'Not given', 'requested_by_customer' => 'Requested by the customer', 'abandoned' => 'Abandoned', 'duplicate' => 'Duplicate', 'fraudulent' => 'Fraudulent' ];

    protected static function operationFields() {
	return array_merge([
	    self::searchField([ 'list' ], 'status:"succeeded" AND metadata["order"]:"1001"'),
	    self::field('payment', 'Payment', [ 'get', 'capture', 'cancel', 'refund' ], [ 'required' => true, 'help' => 'Its ID (pi_… or ch_…), or a Stripe object of the payment', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('ofPayment', 'Payment', [ 'refunds' ], [ 'help' => 'Only its refunds; empty: all', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::customerField([ 'charge' ], [ 'required' => true ]),
	    self::field('ofCustomer', 'Customer', [ 'list' ], [ 'help' => 'Its ID, or a Stripe object of the customer; empty: all', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('method', 'Payment method', [ 'charge' ], [ 'help' => 'pm_…; empty: the customer\'s default, or their only one', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	], self::periodFields([ 'list', 'refunds' ]), self::amountFields([ 'charge', 'capture', 'refund' ], [ 'charge' ], [ 'help' => 'Capture, refund: empty is all of it' ]), [
	    self::field('description', 'Description', [ 'charge' ], [ 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('receiptEmail', 'Receipt to', [ 'charge' ], [ 'help' => 'An email; empty: as the account is set', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('authorize', 'Only authorize', [ 'charge' ], [ 'type' => 'switch', 'default' => false, 'help' => 'The amount is held; capture it later (cards: within about 7 days)' ]),
	    self::field('refundReason', 'Reason', [ 'refund' ], [ 'type' => 'select', 'choices' => self::REFUND_REASONS, 'ui' => [ 'width' => 6 ] ]),
	    self::field('cancelReason', 'Reason', [ 'cancel' ], [ 'type' => 'select', 'choices' => self::CANCEL_REASONS, 'ui' => [ 'width' => 6 ] ]),
	], self::changeFields([ 'charge', 'capture', 'refund' ], [ 'charge', 'capture', 'refund' ]));
    }

    //the payment of setting $key: [ its ID, the parameter Stripe takes it in: payment_intent | charge ]; [ '', '' ] when empty
    protected function paymentOf(\Closure $value, $key = 'payment', $required = true) {
	$v = $value($key);
	if (is_array($v) && empty($v['payment_intent']) && ($v['object'] ?? '') !== 'payment_intent' && (($v['object'] ?? '') === 'charge' || !empty($v['charge'])))
	    $v = self::idOf($v, 'charge', 'Payment');
	if (is_string($v) && preg_match('/^\s*(ch|py)_/', $v))
	    return [ self::idOf($v, 'charge', 'Payment'), 'charge' ];
	$id = self::idOf($v, 'payment_intent', 'Payment');
	if ($id === '' && $required)
	    throw new \RuntimeException('Payment: required');
	return [ $id, $id === '' ? '' : 'payment_intent' ];
    }

    //the PaymentIntent's ID (of a charge: asked for)
    protected function intentOf(\Closure $value) {
	[ $id, $kind ] = $this->paymentOf($value);
	if ($kind === 'charge') {
	    $id = self::idOf($this->client->get('charges/' . rawurlencode($id))['payment_intent'] ?? '', 'payment_intent', 'Payment');
	    if ($id === '')
		throw new \RuntimeException('Payment: a charge made without a PaymentIntent');
	}
	return $id;
    }

    protected static function summary(array $p) {
	return ($p['id'] ?? '?') . ': ' . Stripe::shown($p['amount'] ?? 0, $p['currency'] ?? '') . ', ' . ($p['status'] ?? '?');
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$S = $this->client;
	switch($operation) {
	    case 'list':
		return $this->listOf('payment_intents', [ 'customer' => self::idOf($value('ofCustomer'), 'customer', 'Customer') ] + $this->period($text), 'payment', $text('search'));
	    case 'refunds':
		[ $id, $kind ] = $this->paymentOf($value, 'ofPayment', false);
		return $this->listOf('refunds', ($id !== '' ? [ $kind => $id ] : []) + $this->period($text), 'refund');
	    case 'get':
		[ $id, $kind ] = $this->paymentOf($value);
		$p = $kind === 'charge' ? $S->get('charges/' . rawurlencode($id)) : $S->get('payment_intents/' . rawurlencode($id), [ 'expand' => [ 'latest_charge' ] ]);
		return [ $p, self::summary($p) ];
	    case 'charge':
		$currency = $this->currencyOf($text);
		$amount = $this->requiredAmount($text, $currency);
		$customer = $this->customerOf($value, true);
		$method = self::idOf($value('method'), 'payment_method', 'Payment method') ?: $this->savedMethod($customer);
		$p = $S->post('payment_intents', $this->changes([ 'amount' => $amount, 'currency' => $currency, 'customer' => $customer, 'payment_method' => $method, 'confirm' => true, 'off_session' => true,
		    'automatic_payment_methods' => [ 'enabled' => true, 'allow_redirects' => 'never' ], 'capture_method' => $this->cfg('authorize', false) ? 'manual' : null,
		    'description' => $text('description'), 'receipt_email' => $text('receiptEmail') ], $value), $this->keyOf($text));
		//succeeded, processing (bank debits: known days later), requires_capture (Only authorize); else it was not paid
		if (in_array($p['status'] ?? '', [ 'requires_action', 'requires_payment_method', 'requires_confirmation', 'canceled' ], true))
		    throw new \RuntimeException(self::summary($p) . ': not paid' . ($p['status'] === 'requires_action' ? ' (the customer must authenticate it: send them a payment link)' : ''));
		return [ $p, self::summary($p) ];
	    case 'capture':
		$id = $this->intentOf($value);
		$amount = $text('amount') === '' ? null : $this->requiredAmount($text, $this->currencyFor('payment_intents/', $id));
		$p = $S->post('payment_intents/' . rawurlencode($id) . '/capture', $this->changes([ 'amount_to_capture' => $amount ], $value), $this->keyOf($text));
		return [ $p, ($p['id'] ?? $id) . ': ' . Stripe::shown($p['amount_received'] ?? 0, $p['currency'] ?? '') . ' captured' ];
	    case 'cancel':
		$id = $this->intentOf($value);
		$p = $S->post('payment_intents/' . rawurlencode($id) . '/cancel', array_filter([ 'cancellation_reason' => (string)$this->cfg('cancelReason', '') ]));
		return [ $p, self::summary($p) ];
	    case 'refund':
		[ $id, $kind ] = $this->paymentOf($value);
		$amount = $text('amount') === '' ? null : $this->requiredAmount($text, $this->currencyFor($kind === 'charge' ? 'charges/' : 'payment_intents/', $id));
		$r = $S->post('refunds', $this->changes([ $kind => $id, 'amount' => $amount, 'reason' => (string)$this->cfg('refundReason', '') ], $value), $this->keyOf($text));
		if (in_array($r['status'] ?? '', [ 'failed', 'canceled' ], true))
		    throw new \RuntimeException("{$r['id']}: the refund " . ($r['status'] === 'failed' ? 'failed' : 'was cancelled') . (!empty($r['failure_reason']) ? " ({$r['failure_reason']})" : ''));
		return [ $r, "{$id}: " . Stripe::shown($r['amount'] ?? 0, $r['currency'] ?? '') . ' refunded (' . ($r['id'] ?? '?') . ', ' . ($r['status'] ?? '?') . ')' ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }

    //the currency of a payment, needed to read an amount as written ('' when the amounts are in the smallest unit)
    protected function currencyFor($path, $id) {
	return $this->cfg('unit', 'major') === 'minor' ? '' : (string)($this->client->get($path . rawurlencode($id))['currency'] ?? '');
    }

    //the payment method to charge: the customer's default for invoices, else the only one saved
    protected function savedMethod($customer) {
	$path = 'customers/' . rawurlencode($customer);
	$default = $this->client->get($path)['invoice_settings']['default_payment_method'] ?? null;
	if ($default)
	    return self::idOf($default, 'payment_method', 'Payment method');
	$list = (array)($this->client->get("{$path}/payment_methods", [ 'limit' => 2 ])['data'] ?? []);
	if (count($list) !== 1)
	    throw new \RuntimeException($list ? 'Payment method: the customer has several and no default: choose one' : 'Payment method: the customer has none saved');
	return (string)$list[0]['id'];
    }
}
