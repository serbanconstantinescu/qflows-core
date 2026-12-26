<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe Catalog - what is sold: products, their prices, coupons and promotion codes. Operations (setting `operation`):
	products, product, createProduct (with a first price when an amount is given), updateProduct
	prices, createPrice (one-time or recurring), updatePrice (active, lookup key: a price's amount cannot be changed: a new price is made)
	coupons, createCoupon (a percentage or an amount off)
	promotionCodes, createPromotionCode (the code a customer enters for a coupon), disablePromotionCode
*/

namespace plugins\Stripe\models\node;

use plugins\Stripe\util\Stripe;

class NodeAppStripeCatalog extends NodeAppStripe {
    public static $name = 'stripe-catalog';
    public static $label = 'Stripe Catalog';
    public static $icon = 'bi-tags';
    public static $defaultOperation = 'products';
    public static $defaultVariable = 'catalog';

    const OPERATIONS = [
	'products' => 'List products',
	'product' => 'Get a product',
	'createProduct' => 'Create a product',
	'updateProduct' => 'Update a product',
	'prices' => 'List prices',
	'createPrice' => 'Create a price',
	'updatePrice' => 'Update a price',
	'coupons' => 'List coupons',
	'createCoupon' => 'Create a coupon',
	'promotionCodes' => 'List promotion codes',
	'createPromotionCode' => 'Create a promotion code',
	'disablePromotionCode' => 'Disable a promotion code',
    ];
    const CREDENTIAL_OPS = [ 'products', 'product', 'createProduct', 'updateProduct', 'prices', 'createPrice', 'updatePrice', 'coupons', 'createCoupon', 'promotionCodes', 'createPromotionCode',
	'disablePromotionCode' ];
    const WRITES = [ 'createProduct', 'updateProduct', 'createPrice', 'updatePrice', 'createCoupon', 'createPromotionCode', 'disablePromotionCode' ];
    const LISTS = [ 'products', 'prices', 'coupons', 'promotionCodes' ];
    const SET_ACTIVE = [ '' => 'Unchanged', 'true' => 'Active', 'false' => 'Inactive' ];
    const INTERVALS = [ '' => 'One-time', 'day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly' ];
    const DURATIONS = [ 'once' => 'The first payment', 'repeating' => 'A number of months', 'forever' => 'Every payment' ];

    protected static function operationFields() {
	$priced = [ 'createProduct', 'createPrice' ];
	return array_merge([
	    self::searchField([ 'products', 'prices' ], 'active:"true" AND metadata["sku"]:"MUG-1"'),
	    self::field('product', 'Product', [ 'product', 'updateProduct', 'createPrice' ], [ 'required' => true, 'help' => 'Its ID (prod_…), or a product or price of a list', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('ofProduct', 'Product', [ 'prices' ], [ 'help' => 'Only its prices; empty: all', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('price', 'Price', [ 'updatePrice' ], [ 'required' => true, 'help' => 'Its ID (price_…), or a price of a list', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('active', 'Show', [ 'products', 'prices', 'promotionCodes' ], [ 'type' => 'select', 'choices' => self::ACTIVE, 'ui' => [ 'width' => 6 ] ]),
	    self::field('name', 'Name', [ 'createProduct', 'updateProduct', 'createCoupon' ], [ 'requiredIf' => [ 'if' => 'operation', 'in' => [ 'createProduct' ] ], 'help' => 'Update: empty is unchanged', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('description', 'Description', [ 'createProduct', 'updateProduct' ], [ 'help' => 'Update: empty is unchanged', 'ui' => [ 'expression' => 'text' ] ]),
	    self::field('amount', 'Amount', [ 'createProduct', 'createPrice', 'createCoupon' ], [ 'help' => 'A product: empty makes no price; a coupon: the amount off, or a Percent off', 'ui' => [ 'expression' => 'text', 'width' => 4 ] ]),
	    self::currencyField([ 'createProduct', 'createPrice', 'createCoupon' ], [ 'required' => false, 'help' => 'Of the amount, e.g. EUR' ]),
	    self::unitField([ 'createProduct', 'createPrice', 'createCoupon' ]),
	    self::field('interval', 'Paid', $priced, [ 'type' => 'select', 'choices' => self::INTERVALS, 'ui' => [ 'width' => 6 ] ]),
	    self::field('lookupKey', 'Lookup key', [ 'prices', 'createPrice', 'updatePrice' ], [ 'help' => 'A name of yours for the price, e.g. team-monthly', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('setActive', 'Status', [ 'updateProduct', 'updatePrice' ], [ 'type' => 'select', 'choices' => self::SET_ACTIVE, 'help' => 'Inactive: no longer sold; its subscriptions go on', 'ui' => [ 'width' => 6 ] ]),
	    self::field('percent', 'Percent off', [ 'createCoupon' ], [ 'help' => 'e.g. 15; empty: the amount', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('duration', 'Applies to', [ 'createCoupon' ], [ 'type' => 'select', 'required' => true, 'default' => 'once', 'choices' => self::DURATIONS, 'ui' => [ 'width' => 6 ] ]),
	    self::field('months', 'Months', [ 'createCoupon' ], [ 'help' => 'When it applies to a number of months', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('coupon', 'Coupon', [ 'createPromotionCode', 'promotionCodes' ], [ 'requiredIf' => [ 'if' => 'operation', 'in' => [ 'createPromotionCode' ] ], 'help' => 'Its ID, or a coupon of the list. List: only its codes', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('code', 'Code', [ 'createPromotionCode', 'promotionCodes' ], [ 'help' => 'What the customer enters, e.g. SPRING15; create: empty is one made by Stripe', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('promotionCode', 'Promotion code', [ 'disablePromotionCode' ], [ 'required' => true, 'help' => 'Its ID (promo_…), or a code of the list', 'ui' => [ 'expression' => true ] ]),
	    self::field('maxUses', 'At most (uses)', [ 'createCoupon', 'createPromotionCode' ], [ 'help' => 'By all customers; empty: no limit', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('expires', 'Valid until', [ 'createCoupon', 'createPromotionCode' ], [ 'help' => 'A date (that day included, UTC), or e.g. +30 days; empty: no end', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	], self::changeFields([ 'createProduct', 'updateProduct', 'createPrice', 'updatePrice', 'createCoupon', 'createPromotionCode' ], [ 'createProduct', 'createPrice', 'createCoupon', 'createPromotionCode' ]));
    }

    //the end of the setting `expires` (Unix time), or null
    protected function expiry(\Closure $text) {
	$t = $text('expires');
	if ($t === '')
	    return null;
	try {
	    $d = new \DateTimeImmutable($t, new \DateTimeZone('UTC'));
	} catch (\Exception $e) {
	    throw new \RuntimeException('Valid until: not a date: `' . mb_substr($t, 0, 40) . '`');
	}
	return (preg_match('/^\d{4}-\d\d-\d\d$/', $t) ? $d->setTime(23, 59, 59) : $d)->getTimestamp();
    }

    //unit_amount, currency and recurring of a new price
    protected function priceOf(\Closure $text) {
	$currency = $this->currencyOf($text);
	$n = $this->amountOf($text('amount'), $currency);
	if ($n === null)
	    throw new \RuntimeException('Amount: required');
	$interval = (string)$this->cfg('interval', '');
	return [ 'currency' => $currency, 'unit_amount' => $n ] + ($interval !== '' && isset(self::INTERVALS[$interval]) ? [ 'recurring' => [ 'interval' => $interval ] ] : []);
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$S = $this->client;
	$active = (string)$this->cfg('active', '');
	$set = (string)$this->cfg('setActive', '');
	$key = $this->keyOf($text);
	switch($operation) {
	    case 'products':
		return $this->listOf('products', [ 'active' => $active ], 'product', $text('search'));
	    case 'product':
		$p = $S->get('products/' . rawurlencode($this->requiredId($value, 'product', 'product', 'Product')), [ 'expand' => [ 'default_price' ] ]);
		return [ $p, "{$p['id']}: " . ($p['name'] ?? '') ];
	    case 'createProduct':
		if ($text('name') === '')
		    throw new \RuntimeException('Name: required to create a product');
		$p = $S->post('products', $this->changes([ 'name' => $text('name'), 'description' => $text('description'), 'default_price_data' => $text('amount') !== '' ? $this->priceOf($text) : null ], $value), $key);
		return [ $p, "{$p['id']}: " . ($p['name'] ?? '') . ' created' ];
	    case 'updateProduct':
		$params = $this->changes([ 'name' => $text('name'), 'description' => $text('description'), 'active' => $set ], $value);
		if (!$params)
		    throw new \RuntimeException('nothing to change');
		$p = $S->post('products/' . rawurlencode($this->requiredId($value, 'product', 'product', 'Product')), $params);
		return [ $p, "{$p['id']}: updated" ];
	    case 'prices':
		return $this->listOf('prices', [ 'active' => $active, 'product' => self::idOf($value('ofProduct'), 'product', 'Product'), 'lookup_keys' => $text('lookupKey') !== '' ? [ $text('lookupKey') ] : null ],
		    'price', $text('search'));
	    case 'createPrice':
		$p = $S->post('prices', $this->changes([ 'product' => $this->requiredId($value, 'product', 'product', 'Product'), 'lookup_key' => $text('lookupKey') ] + $this->priceOf($text), $value), $key);
		return [ $p, "{$p['id']}: " . Stripe::shown($p['unit_amount'] ?? 0, $p['currency'] ?? '') . ' created' ];
	    case 'updatePrice':
		$params = $this->changes([ 'lookup_key' => $text('lookupKey'), 'active' => $set ], $value);
		if (!$params)
		    throw new \RuntimeException('nothing to change');
		$p = $S->post('prices/' . rawurlencode($this->requiredId($value, 'price', 'price', 'Price')), $params);
		return [ $p, "{$p['id']}: updated" ];
	    case 'coupons':
		return $this->listOf('coupons', [], 'coupon');
	    case 'createCoupon':
		$percent = str_replace(',', '.', $text('percent'));
		if (($percent === '') === ($text('amount') === ''))
		    throw new \RuntimeException('a Percent off or an Amount, one of them');
		if ($percent !== '' && (!is_numeric($percent) || $percent <= 0 || $percent > 100))
		    throw new \RuntimeException('Percent off: more than 0, at most 100');
		$currency = $percent === '' ? $this->currencyOf($text) : null;
		$duration = isset(self::DURATIONS[(string)$this->cfg('duration', 'once')]) ? (string)$this->cfg('duration', 'once') : 'once';
		$months = $duration === 'repeating' ? $this->intOf($text, 'months', 'Months', 1, 120, null) : null;
		if ($duration === 'repeating' && !$months)
		    throw new \RuntimeException('Months: required');
		$c = $S->post('coupons', $this->changes([ 'name' => $text('name'), 'percent_off' => $percent, 'amount_off' => $currency !== null ? $this->requiredAmount($text, $currency) : null, 'currency' => $currency,
		    'duration' => $duration, 'duration_in_months' => $months, 'max_redemptions' => $this->intOf($text, 'maxUses', 'At most (uses)', 1, 999999999, null), 'redeem_by' => $this->expiry($text) ], $value), $key);
		return [ $c, "{$c['id']} created" ];
	    case 'promotionCodes':
		return $this->listOf('promotion_codes', [ 'active' => $active, 'coupon' => self::idOf($value('coupon'), 'coupon', 'Coupon'), 'code' => $text('code') ], 'promotion code');
	    case 'createPromotionCode':
		$c = $S->post('promotion_codes', $this->changes([ 'promotion' => [ 'type' => 'coupon', 'coupon' => $this->requiredId($value, 'coupon', 'coupon', 'Coupon') ], 'code' => $text('code'),
		    'max_redemptions' => $this->intOf($text, 'maxUses', 'At most (uses)', 1, 999999999, null), 'expires_at' => $this->expiry($text) ], $value), $key);
		return [ $c, ($c['code'] ?? $c['id']) . ' created' ];
	    case 'disablePromotionCode':
		$c = $S->post('promotion_codes/' . rawurlencode($this->requiredId($value, 'promotionCode', 'promotion_code', 'Promotion code')), [ 'active' => false ]);
		return [ $c, ($c['code'] ?? $c['id']) . ' disabled' ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }
}
