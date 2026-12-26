<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe Finance - the account's money and disputes. Operations (setting `operation`):
	balance        the balance: available and pending, by currency
	transactions   the balance's transactions (payments, fees, refunds, payouts) of a type, a payout or a period
	payouts        the payouts to the bank
	createPayout   a payout to the account's bank account, from the available balance
	disputes       the disputes (chargebacks), of a payment or a period
	dispute        a dispute: its reason, amount, evidence and until when it can be answered (evidence_details.due_by)
	evidence       evidence added to a dispute, kept as a draft or submitted to the bank (once: it cannot be changed after)
	closeDispute   a dispute accepted: it is lost, for good
*/

namespace plugins\Stripe\models\node;

use plugins\Stripe\util\Stripe;

class NodeAppStripeFinance extends NodeAppStripe {
    public static $name = 'stripe-finance';
    public static $label = 'Stripe Finance';
    public static $icon = 'bi-bank';
    public static $defaultOperation = 'balance';
    public static $defaultVariable = 'finance';

    const OPERATIONS = [
	'balance' => 'Get the balance',
	'transactions' => 'List balance transactions',
	'payouts' => 'List payouts',
	'createPayout' => 'Create a payout',
	'disputes' => 'List disputes',
	'dispute' => 'Get a dispute',
	'evidence' => 'Add evidence to a dispute',
	'closeDispute' => 'Accept a dispute (lose it)',
    ];
    const CREDENTIAL_OPS = [ 'balance', 'transactions', 'payouts', 'createPayout', 'disputes', 'dispute', 'evidence', 'closeDispute' ];
    const WRITES = [ 'createPayout', 'evidence', 'closeDispute' ];
    const LISTS = [ 'transactions', 'payouts', 'disputes' ];
    const TYPES = [ '' => 'All', 'charge' => 'Card charges', 'payment' => 'Other payments', 'refund' => 'Refunds', 'adjustment' => 'Adjustments (disputes)', 'stripe_fee' => 'Stripe fees', 'payout' => 'Payouts' ];
    const PAYOUT_STATUSES = [ '' => 'All', 'pending' => 'Pending', 'in_transit' => 'In transit', 'paid' => 'Paid', 'failed' => 'Failed', 'canceled' => 'Cancelled' ];
    const SPEEDS = [ 'standard' => 'Standard', 'instant' => 'Instant (Stripe charges a fee)' ];

    protected static function operationFields() {
	return array_merge([
	    self::field('type', 'Type', [ 'transactions' ], [ 'type' => 'select', 'choices' => self::TYPES, 'ui' => [ 'width' => 6 ] ]),
	    self::field('payout', 'Payout', [ 'transactions' ], [ 'help' => 'po_…: only what it paid out; empty: all', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('status', 'Status', [ 'payouts' ], [ 'type' => 'select', 'choices' => self::PAYOUT_STATUSES, 'ui' => [ 'width' => 6 ] ]),
	    self::field('payment', 'Payment', [ 'disputes' ], [ 'help' => 'pi_…: only its disputes; empty: all', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	], self::periodFields([ 'transactions', 'payouts', 'disputes' ]), self::amountFields([ 'createPayout' ], [ 'createPayout' ], [ 'required' => true ]), [
	    self::field('speed', 'Speed', [ 'createPayout' ], [ 'type' => 'select', 'required' => true, 'default' => 'standard', 'choices' => self::SPEEDS, 'ui' => [ 'width' => 6 ] ]),
	    self::field('description', 'Description', [ 'createPayout' ], [ 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('dispute', 'Dispute', [ 'dispute', 'evidence', 'closeDispute' ], [ 'required' => true, 'help' => 'Its ID (du_… or dp_…), or the dispute of an event', 'ui' => [ 'expression' => true ] ]),
	    self::field('evidence', 'Evidence', [ 'evidence' ], [ 'type' => 'textarea', 'required' => true, 'help' => 'A JSON object of Stripe\'s evidence fields, e.g. {"shipping_tracking_number": "…", "uncategorized_text": "…"}',
		'ui' => [ 'rows' => 4, 'expression' => true, 'code' => true ] ]),
	    self::field('submit', 'Submit it to the bank', [ 'evidence' ], [ 'type' => 'switch', 'default' => false, 'help' => 'Only once: it cannot be changed after. Off: kept as a draft' ]),
	], self::changeFields([ 'createPayout' ], [ 'createPayout' ]));
    }

    protected static function disputed(array $d) {
	return ($d['id'] ?? '?') . ': ' . Stripe::shown($d['amount'] ?? 0, $d['currency'] ?? '') . ', ' . ($d['reason'] ?? '?') . ', ' . ($d['status'] ?? '?');
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$S = $this->client;
	switch($operation) {
	    case 'balance':
		$b = $S->get('balance');
		return [ $b, 'available: ' . (implode(', ', array_map(fn($a) => Stripe::shown($a['amount'] ?? 0, $a['currency'] ?? ''), (array)($b['available'] ?? []))) ?: 'none') ];
	    case 'transactions':
		return $this->listOf('balance_transactions', [ 'type' => (string)$this->cfg('type', ''), 'payout' => self::idOf($value('payout'), 'payout', 'Payout') ] + $this->period($text), 'transaction');
	    case 'payouts':
		return $this->listOf('payouts', [ 'status' => (string)$this->cfg('status', '') ] + $this->period($text), 'payout');
	    case 'createPayout':
		$currency = $this->currencyOf($text);
		$p = $S->post('payouts', $this->changes([ 'amount' => $this->requiredAmount($text, $currency), 'currency' => $currency, 'method' => $this->cfg('speed', 'standard') === 'instant' ? 'instant' : 'standard',
		    'description' => $text('description') ], $value), $this->keyOf($text));
		return [ $p, ($p['id'] ?? '?') . ': ' . Stripe::shown($p['amount'] ?? 0, $p['currency'] ?? '') . ', ' . ($p['status'] ?? '?') ];
	    case 'disputes':
		return $this->listOf('disputes', [ 'payment_intent' => self::idOf($value('payment'), 'payment_intent', 'Payment') ] + $this->period($text), 'dispute');
	}
	$path = 'disputes/' . rawurlencode($this->requiredId($value, 'dispute', 'dispute', 'Dispute'));
	switch($operation) {
	    case 'dispute':
		$d = $S->get($path);
		return [ $d, self::disputed($d) ];
	    case 'evidence':
		$evidence = $this->jsonOf($value, 'evidence', 'Evidence');
		if (!$evidence)
		    throw new \RuntimeException('Evidence: required');
		$submit = (bool)$this->cfg('submit', false);
		$d = $S->post($path, [ 'evidence' => $evidence, 'submit' => $submit ]);
		return [ $d, self::disputed($d) . ($submit ? '; evidence submitted' : '; evidence kept as a draft') ];
	    case 'closeDispute':
		$d = $S->post("{$path}/close");
		return [ $d, self::disputed($d) ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }
}
