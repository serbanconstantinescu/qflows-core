<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: FortiSIEM API - any request of FortiSIEM's REST API (what the other FortiSIEM steps do not have: lookup tables, maintenance schedules, device
    properties, health, ...): the method, the path (/phoenix/rest/...), the query (a JSON object) and the body (a JSON object or list, or XML: a text starting with <). Other
    parameters is not used here. Its result: the answer decoded (JSON as it is, XML as objects: FortiSiem::plain, else the text)
*/

namespace plugins\Fortinet\models\node;

class NodeAppFsmApi extends NodeAppFortiSiem {
    public static $name = 'fsm-api';
    public static $label = 'FortiSIEM API';
    public static $icon = 'bi-braces';
    public static $audience = 'advanced';
    public static $defaultOperation = 'request';
    public static $defaultVariable = 'fsm';

    const OPERATIONS = [ 'request' => 'Send a request' ];
    //the operations that change something (any request); the others only read (an AI step's tools: the read ones ticked by default, util\agent\Tools)
    const WRITES = [ 'request' ];
    const METHODS = [ 'GET' => 'GET', 'POST' => 'POST', 'PUT' => 'PUT', 'DELETE' => 'DELETE' ];

    protected static function operationFields() {
	return [
	    self::field('method', 'Method', [ 'request' ], [ 'type' => 'select', 'required' => true, 'default' => 'GET', 'choices' => self::METHODS, 'ui' => [ 'width' => 3 ] ]),
	    self::field('path', 'Path', [ 'request' ], [ 'required' => true, 'help' => 'e.g. /phoenix/rest/pub/lookupTable ({{ }} allowed)',
		'ui' => [ 'expression' => 'text', 'width' => 9, 'placeholder' => '/phoenix/rest/...' ] ]),
	    self::field('query', 'Query', [ 'request' ], [ 'type' => 'textarea', 'help' => 'A JSON object (empty: none), e.g. {"organization": "ACME"}', 'ui' => [ 'rows' => 2, 'expression' => true, 'code' => true ] ]),
	    self::field('body', 'Body', [ 'request' ], [ 'type' => 'textarea', 'help' => 'JSON, or XML (starting with <); empty: none', 'ui' => [ 'rows' => 4, 'expression' => true, 'code' => true ] ]),
	];
    }

    public static function configSchema() {
	return array_values(array_filter(parent::configSchema(), fn($f) => $f['key'] !== 'params'));
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$method = isset(self::METHODS[(string)$this->cfg('method', 'GET')]) ? (string)$this->cfg('method', 'GET') : 'GET';
	$path = $text('path');
	$body = null;
	if (trim((string)$this->cfg('body', '')) !== '') {
	    $b = $value('body');
	    if (is_string($b)) {
		$t = trim($b);
		if ($t !== '' && $t[0] === '<')
		    $body = $t;
		elseif ($t !== '') {
		    $body = json_decode($t, true);
		    if (!is_array($body))
			throw new \RuntimeException('Body: not JSON, nor XML');
		}
	    } elseif (is_array($b))
		$body = $b;
	    else
		throw new \RuntimeException('Body: not JSON, nor XML');
	}
	$d = $this->fsm->request($method, $path, self::object($value('query'), 'Query'), $body);
	return [ \plugins\Fortinet\util\FortiSiem::plain($d), "{$method} {$path}" ];
    }
}
