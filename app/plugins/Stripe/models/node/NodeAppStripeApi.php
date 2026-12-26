<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe API - any request of Stripe's API v1 (what the other Stripe steps do not have: quotes, credit notes, tax rates, transfers, ...): the
    method, the path after /v1/, the parameters as a JSON object (sent as Stripe takes them: form-encoded; of a GET or DELETE: in the address). Its result: Stripe's answer
*/

namespace plugins\Stripe\models\node;

class NodeAppStripeApi extends NodeAppStripe {
    public static $name = 'stripe-api';
    public static $label = 'Stripe API';
    public static $icon = 'bi-braces';
    public static $audience = 'advanced';
    public static $defaultOperation = 'api';
    public static $defaultVariable = 'stripe_result';

    const OPERATIONS = [ 'api' => 'Call the API' ];
    const CREDENTIAL_OPS = [ 'api' ];
    const WRITES = [ 'api' ];

    protected static function operationFields() {
	return array_merge([
	    self::field('apiMethod', 'Method', [ 'api' ], [ 'type' => 'select', 'default' => 'GET', 'choices' => [ 'GET' => 'GET', 'POST' => 'POST', 'DELETE' => 'DELETE' ], 'ui' => [ 'width' => 3 ] ]),
	    self::field('apiPath', 'Path', [ 'api' ], [ 'required' => true, 'help' => 'After /v1/, e.g. credit_notes or quotes/qt_…/accept', 'ui' => [ 'expression' => 'text', 'width' => 9 ] ]),
	    self::field('apiParams', 'Parameters', [ 'api' ], [ 'type' => 'textarea', 'help' => 'A JSON object, amounts in the smallest unit, e.g. {"invoice": "in_…", "amount": 1990, "expand": ["customer"]}',
		'ui' => [ 'rows' => 5, 'expression' => true, 'code' => true, 'agent' => [ 'type' => 'object' ] ] ]),
	], array_slice(self::changeFields([], [ 'api' ]), -1));
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$method = in_array((string)$this->cfg('apiMethod', 'GET'), [ 'GET', 'POST', 'DELETE' ], true) ? (string)$this->cfg('apiMethod', 'GET') : 'GET';
	$path = preg_replace('~^/?(v1/)?~', '', $text('apiPath'));
	if (!\util\Validator::rule('apiPath', $path))
	    throw new \RuntimeException('Path: a path of the API, such as credit_notes (no address, no ..)');
	$d = $this->client->request($method, $path, $this->jsonOf($value, 'apiParams', 'Parameters'), $this->keyOf($text));
	return [ $d, "{$method} {$path}" ];
    }
}
