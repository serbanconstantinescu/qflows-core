<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe Invoices - Stripe's invoices (not a country's fiscal invoice). Operations (setting `operation`):
	list       the invoices of a customer, a status or a period, or those a search finds
	get        an invoice, with its lines (lines), its page (hosted_invoice_url) and PDF (invoice_pdf)
	create     an invoice with its lines: made as a draft, each line added, then left a draft, finalized, or finalized and sent. A line Stripe refuses: the draft is deleted
	           (kept when an Idempotency key is given: the next run with the key continues it)
	finalize   a draft finalized: it gets its number, and Stripe collects it (the saved card charged, or the due date waited for)
	send       an invoice emailed to the customer by Stripe (a draft: finalized first). Test mode sends no emails
	pay        paid now: with the saved (or given) payment method, or marked as paid outside Stripe
	void       an open invoice voided
*/

namespace plugins\Stripe\models\node;

use plugins\Stripe\util\Stripe;

class NodeAppStripeInvoices extends NodeAppStripe {
    public static $name = 'stripe-invoices';
    public static $label = 'Stripe Invoices';
    public static $icon = 'bi-receipt';
    public static $defaultOperation = 'list';
    public static $defaultVariable = 'invoice';

    const OPERATIONS = [
	'list' => 'List invoices',
	'get' => 'Get an invoice',
	'create' => 'Create an invoice',
	'finalize' => 'Finalize an invoice',
	'send' => 'Send an invoice',
	'pay' => 'Pay an invoice',
	'void' => 'Void an invoice',
    ];
    const CREDENTIAL_OPS = [ 'list', 'get', 'create', 'finalize', 'send', 'pay', 'void' ];
    const WRITES = [ 'create', 'finalize', 'send', 'pay', 'void' ];
    const LISTS = [ 'list' ];
    const STATUSES = [ '' => 'All', 'draft' => 'Draft', 'open' => 'Open', 'paid' => 'Paid', 'uncollectible' => 'Uncollectible', 'void' => 'Void' ];
    const COLLECT = [ 'send_invoice' => 'The customer pays it by a due date', 'charge_automatically' => 'The saved payment method is charged' ];
    const THEN = [ 'draft' => 'Leave it a draft', 'finalize' => 'Finalize it', 'send' => 'Finalize and email it' ];

    protected static function operationFields() {
	return array_merge([
	    self::searchField([ 'list' ], 'status:"open" AND total>10000'),
	    self::field('invoice', 'Invoice', [ 'get', 'finalize', 'send', 'pay', 'void' ], [ 'required' => true, 'help' => 'Its ID (in_…), or the invoice of an event', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::customerField([ 'create' ], [ 'required' => true ]),
	    self::field('ofCustomer', 'Customer', [ 'list' ], [ 'help' => 'Its ID, or a Stripe object of the customer; empty: all', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('status', 'Status', [ 'list' ], [ 'type' => 'select', 'choices' => self::STATUSES, 'ui' => [ 'width' => 6 ] ]),
	], self::periodFields([ 'list' ]), [
	    self::linesField([ 'create' ], 'A JSON list: {"name": "Consulting", "amount": "120.00", "quantity": 3} (amount: of one) or {"price": "price_…", "quantity": 1}; price IDs separated by commas'),
	    self::currencyField([ 'create' ]),
	    self::unitField([ 'create' ]),
	    self::field('collect', 'Payment', [ 'create' ], [ 'type' => 'select', 'required' => true, 'default' => 'send_invoice', 'choices' => self::COLLECT, 'ui' => [ 'width' => 6 ] ]),
	    self::field('dueDays', 'Due in (days)', [ 'create' ], [ 'default' => '30', 'help' => 'When the customer pays it by a due date', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('then', 'Then', [ 'create' ], [ 'type' => 'select', 'required' => true, 'default' => 'draft', 'choices' => self::THEN, 'ui' => [ 'width' => 6 ] ]),
	    self::field('description', 'Note', [ 'create' ], [ 'help' => 'Shown on the invoice', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('outside', 'Paid outside Stripe', [ 'pay' ], [ 'type' => 'switch', 'default' => false, 'help' => 'Only marked as paid (a bank transfer, cash): nothing is charged', 'ui' => [ 'width' => 6 ] ]),
	    self::field('method', 'Payment method', [ 'pay' ], [ 'help' => 'pm_…; empty: the invoice\'s or the customer\'s default', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	], self::changeFields([ 'create' ], [ 'create', 'pay' ]));
    }

    protected static function summary(array $i) {
	return (($i['number'] ?? null) ?: ($i['id'] ?? '?')) . ': ' . Stripe::shown($i['total'] ?? 0, $i['currency'] ?? '') . ', ' . ($i['status'] ?? '?');
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$S = $this->client;
	if ($operation === 'list')
	    return $this->listOf('invoices', [ 'customer' => self::idOf($value('ofCustomer'), 'customer', 'Customer'), 'status' => (string)$this->cfg('status', '') ] + $this->period($text), 'invoice', $text('search'));
	if ($operation === 'create')
	    return $this->createInvoice($text, $value);
	$path = 'invoices/' . rawurlencode($this->requiredId($value, 'invoice', 'invoice', 'Invoice'));
	$i = match($operation) {
	    'get' => $S->get($path),
	    'finalize' => $S->post("{$path}/finalize", [ 'auto_advance' => true ]),
	    'send' => $this->send($path),
	    'pay' => $S->post("{$path}/pay", $this->cfg('outside', false) ? [ 'paid_out_of_band' => true ]
		: array_filter([ 'off_session' => true, 'payment_method' => self::idOf($value('method'), 'payment_method', 'Payment method') ]), $this->keyOf($text)),
	    'void' => $S->post("{$path}/void"),
	    default => throw new \RuntimeException("unknown operation `{$operation}`"),
	};
	return [ $i, self::summary($i) . ($operation === 'send' ? ', sent' : '') ];
    }

    protected function send($path) {
	if (($this->client->get($path)['status'] ?? '') === 'draft')
	    $this->client->post("{$path}/finalize", [ 'auto_advance' => true ]);
	return $this->client->post("{$path}/send");
    }

    protected function createInvoice(\Closure $text, \Closure $value) {
	$S = $this->client;
	$currency = $this->currencyOf($text);
	//all read before anything is made
	$lines = $this->linesOf($value, $currency);
	$byDate = $this->cfg('collect', 'send_invoice') !== 'charge_automatically';
	$then = (string)$this->cfg('then', 'draft');
	$customer = $this->customerOf($value, true);
	//Stripe does not advance it by itself while its lines are added
	$i = $S->post('invoices', [ 'auto_advance' => false ] + $this->changes([ 'customer' => $customer, 'currency' => $currency, 'collection_method' => $byDate ? 'send_invoice' : 'charge_automatically',
	    'days_until_due' => $byDate ? $this->intOf($text, 'dueDays', 'Due in (days)', 0, 3650, 30) : null, 'pending_invoice_items_behavior' => 'exclude', 'description' => $text('description') ], $value),
	    $this->keyOf($text, 'invoice'));
	$id = self::idOf($i, 'invoice', 'Invoice');
	$path = 'invoices/' . rawurlencode($id);
	try {
	    foreach($lines as $n => $l)
		$S->post('invoiceitems', [ 'customer' => $customer, 'invoice' => $id, 'quantity' => $l['quantity'] ]
		    + (isset($l['price']) ? [ 'pricing' => [ 'price' => $l['price'] ] ] : [ 'currency' => $currency, 'unit_amount_decimal' => (string)$l['minor'], 'description' => $l['name'] ]),
		    $this->keyOf($text, 'line' . ($n + 1)));
	} catch (\RuntimeException $e) {
	    $left = $this->keyOf($text) !== '';
	    if (!$left) {
		try {
		    $S->delete($path);
		} catch (\RuntimeException $x) {
		    $left = true;
		}
	    }
	    throw new \RuntimeException('line ' . ($n + 1) . ': ' . $e->getMessage() . ($left ? " (the draft {$id} is left in Stripe)" : ' (the draft was deleted)'));
	}
	try {
	    if ($then === 'finalize' || $then === 'send')
		$S->post("{$path}/finalize", [ 'auto_advance' => true ], $this->keyOf($text, 'finalize'));
	    $i = $then === 'send' ? $S->post("{$path}/send", [], $this->keyOf($text, 'send')) : $S->get($path);
	} catch (\RuntimeException $e) {
	    throw new \RuntimeException("the invoice {$id} was made, but: " . $e->getMessage());
	}
	return [ $i, self::summary($i) . ($then === 'send' ? ', sent' : '') ];
    }
}
