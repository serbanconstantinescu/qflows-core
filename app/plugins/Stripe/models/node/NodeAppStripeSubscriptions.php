<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe Subscriptions - the customers' subscriptions. Operations (setting `operation`):
	list      the subscriptions of a customer, a price, a status or a period, or those a search finds. Without a status Stripe leaves the cancelled ones out: All has them too
	get       a subscription
	create    a customer subscribed to prices of the catalog, with trial days or not; paid with the saved payment method, or by invoices with a due date
	change    the price and / or the quantity of an item (the only one, or the one with Item): prorated or not
	cancel    cancelled at the end of the paid period, or at once
	pause     collection paused: the subscription goes on, its invoices are not collected
	resume    a paused subscription resumed, and a cancellation at the end of the period taken back
    The billing period is on the items (items.data[0].current_period_end): Stripe moved it there in 2025
*/

namespace plugins\Stripe\models\node;

class NodeAppStripeSubscriptions extends NodeAppStripe {
    public static $name = 'stripe-subscriptions';
    public static $label = 'Stripe Subscriptions';
    public static $icon = 'bi-arrow-repeat';
    public static $defaultOperation = 'list';
    public static $defaultVariable = 'subscription';

    const OPERATIONS = [
	'list' => 'List subscriptions',
	'get' => 'Get a subscription',
	'create' => 'Create a subscription',
	'change' => 'Change the price or quantity',
	'cancel' => 'Cancel a subscription',
	'pause' => 'Pause collection',
	'resume' => 'Resume a subscription',
    ];
    const CREDENTIAL_OPS = [ 'list', 'get', 'create', 'change', 'cancel', 'pause', 'resume' ];
    const WRITES = [ 'create', 'change', 'cancel', 'pause', 'resume' ];
    const LISTS = [ 'list' ];
    const STATUSES = [ '' => 'Not cancelled', 'all' => 'All', 'active' => 'Active', 'trialing' => 'In trial', 'past_due' => 'Past due', 'unpaid' => 'Unpaid', 'incomplete' => 'Incomplete',
	'paused' => 'Paused', 'canceled' => 'Cancelled' ];
    const WHEN = [ 'period_end' => 'At the end of the paid period', 'now' => 'Now' ];
    const PRORATION = [ 'create_prorations' => 'Prorated, on the next invoice', 'always_invoice' => 'Prorated, invoiced now', 'none' => 'Not prorated' ];
    const PAUSED = [ 'void' => 'Voided', 'keep_as_draft' => 'Kept as drafts', 'mark_uncollectible' => 'Marked uncollectible' ];

    protected static function operationFields() {
	return array_merge([
	    self::searchField([ 'list' ], 'status:"active" AND metadata["plan"]:"team"'),
	    self::field('subscription', 'Subscription', [ 'get', 'change', 'cancel', 'pause', 'resume' ], [ 'required' => true, 'help' => 'Its ID (sub_…), or the subscription of an event', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::customerField([ 'create' ], [ 'required' => true ]),
	    self::field('ofCustomer', 'Customer', [ 'list' ], [ 'help' => 'Its ID, or a Stripe object of the customer; empty: all', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('status', 'Status', [ 'list' ], [ 'type' => 'select', 'choices' => self::STATUSES, 'ui' => [ 'width' => 6 ] ]),
	    self::linesField([ 'create' ], 'Price IDs separated by commas, or a JSON list: {"price": "price_…", "quantity": 5}'),
	    self::field('trialDays', 'Trial (days)', [ 'create' ], [ 'help' => 'Empty: none', 'ui' => [ 'expression' => 'text', 'width' => 4 ] ]),
	    self::field('collect', 'Payment', [ 'create' ], [ 'type' => 'select', 'required' => true, 'default' => 'charge_automatically', 'choices' => NodeAppStripeInvoices::COLLECT, 'ui' => [ 'width' => 4 ] ]),
	    self::field('dueDays', 'Due in (days)', [ 'create' ], [ 'default' => '30', 'help' => 'When the customer pays by a due date', 'ui' => [ 'expression' => 'text', 'width' => 4 ] ]),
	    self::field('price', 'Price', [ 'list', 'change' ], [ 'help' => 'price_…; list: only with it; change: the new one (empty: unchanged)', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('quantity', 'Quantity', [ 'change' ], [ 'help' => 'Empty: unchanged', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('item', 'Item', [ 'change' ], [ 'help' => 'si_…: which one, when the subscription has several', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('proration', 'The difference', [ 'change' ], [ 'type' => 'select', 'required' => true, 'default' => 'create_prorations', 'choices' => self::PRORATION, 'ui' => [ 'width' => 6 ] ]),
	    self::field('when', 'When', [ 'cancel' ], [ 'type' => 'select', 'required' => true, 'default' => 'period_end', 'choices' => self::WHEN, 'ui' => [ 'width' => 6 ] ]),
	    self::field('comment', 'Comment', [ 'cancel' ], [ 'help' => 'Kept on the subscription', 'ui' => [ 'expression' => 'text' ] ]),
	    self::field('invoices', 'Its invoices', [ 'pause' ], [ 'type' => 'select', 'required' => true, 'default' => 'void', 'choices' => self::PAUSED, 'help' => 'Those made while it is paused', 'ui' => [ 'width' => 6 ] ]),
	], self::periodFields([ 'list' ]), self::changeFields([ 'create', 'change' ], [ 'create', 'change' ]));
    }

    protected static function summary(array $s) {
	return ($s['id'] ?? '?') . ': ' . ($s['status'] ?? '?') . (!empty($s['cancel_at_period_end']) || !empty($s['cancel_at']) ? ', to be cancelled' : '') . (!empty($s['pause_collection']) ? ', collection paused' : '');
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$S = $this->client;
	switch($operation) {
	    case 'list':
		return $this->listOf('subscriptions', [ 'customer' => self::idOf($value('ofCustomer'), 'customer', 'Customer'), 'price' => self::idOf($value('price'), 'price', 'Price'),
		    'status' => (string)$this->cfg('status', '') ] + $this->period($text), 'subscription', $text('search'));
	    case 'create':
		$byDate = $this->cfg('collect', 'charge_automatically') === 'send_invoice';
		$s = $S->post('subscriptions', $this->changes([ 'items' => array_map(fn($l) => [ 'price' => $l['price'], 'quantity' => $l['quantity'] ], $this->linesOf($value, null)),
		    'customer' => $this->customerOf($value, true), 'trial_period_days' => $this->intOf($text, 'trialDays', 'Trial (days)', 0, 730, 0) ?: null,
		    'collection_method' => $byDate ? 'send_invoice' : 'charge_automatically', 'days_until_due' => $byDate ? $this->intOf($text, 'dueDays', 'Due in (days)', 0, 3650, 30) : null,
		    'off_session' => $byDate ? null : true ], $value), $this->keyOf($text));
		return [ $s, self::summary($s) ];
	}
	$path = 'subscriptions/' . rawurlencode($this->requiredId($value, 'subscription', 'subscription', 'Subscription'));
	switch($operation) {
	    case 'get':
		$s = $S->get($path);
		break;
	    case 'change':
		$item = [ 'price' => self::idOf($value('price'), 'price', 'Price'), 'quantity' => $this->intOf($text, 'quantity', 'Quantity', 0, 999999999, null) ];
		$item = array_filter($item, fn($v) => $v !== null && $v !== '');
		if (!$item)
		    throw new \RuntimeException('nothing to change: a price or a quantity');
		$id = $text('item');
		if ($id === '') {
		    $items = (array)($S->get($path)['items']['data'] ?? []);
		    if (count($items) !== 1)
			throw new \RuntimeException('Item: the subscription has ' . \util\Format::plural(count($items), 'item') . ': choose one (si_…)');
		    $id = (string)$items[0]['id'];
		}
		$how = isset(self::PRORATION[(string)$this->cfg('proration', 'create_prorations')]) ? (string)$this->cfg('proration', 'create_prorations') : 'create_prorations';
		$s = $S->post($path, $this->changes([ 'items' => [ [ 'id' => $id ] + $item ], 'proration_behavior' => $how, 'off_session' => true ], $value), $this->keyOf($text));
		break;
	    case 'cancel':
		$why = $text('comment') !== '' ? [ 'cancellation_details' => [ 'comment' => $text('comment') ] ] : [];
		$s = $this->cfg('when', 'period_end') === 'now' ? $S->delete($path, $why) : $S->post($path, [ 'cancel_at_period_end' => true ] + $why);
		break;
	    case 'pause':
		$how = isset(self::PAUSED[(string)$this->cfg('invoices', 'void')]) ? (string)$this->cfg('invoices', 'void') : 'void';
		$s = $S->post($path, [ 'pause_collection' => [ 'behavior' => $how ] ]);
		break;
	    case 'resume':
		$s = $S->get($path);
		$change = (!empty($s['pause_collection']) ? [ 'pause_collection' => '' ] : [])
		    + (!empty($s['cancel_at_period_end']) ? [ 'cancel_at_period_end' => false ] : (!empty($s['cancel_at']) ? [ 'cancel_at' => '' ] : []));
		if (!$change && ($s['status'] ?? '') !== 'paused')
		    throw new \RuntimeException(self::summary($s) . ': not paused, and not about to be cancelled');
		if ($change)
		    $s = $S->post($path, $change);
		//paused at the end of a trial without a payment method: a status of its own
		if (($s['status'] ?? '') === 'paused')
		    $s = $S->post("{$path}/resume");
		break;
	    default:
		throw new \RuntimeException("unknown operation `{$operation}`");
	}
	return [ $s, self::summary($s) ];
    }
}
