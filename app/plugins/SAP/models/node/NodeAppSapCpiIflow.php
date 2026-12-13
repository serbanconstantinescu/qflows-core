<?php

/*
    SAP Cloud Integration: Call an iFlow - sends a request to an iFlow deployed on the tenant (its HTTPS sender adapter: <runtime url>/http/<address>), through an iFlows
    credential (CredentialSapCpiRuntime, `sapcpi_runtime`): the path after /http/, the method, query, headers, a body as text, JSON, XML or a project file, its content type.
    The result: { status, ok, headers (lower-case names), contentType, body (JSON or XML parsed when possible, else text; a binary answer: null, saved to the project's Files:
    `file`), messageId (the message processing log id: the SAP_MessageProcessingLogID header, else the one an error text names), file }.
    A status outside 200-299 is an error with Cloud Integration's text (On error), unless "Treat any status as success" is on. Not an AI step's tool (the plugin's agent family
    leaves it out): an iFlow usually writes into SAP systems, and SAP's API Policy restricts AI systems that plan and run SAP API calls
*/

namespace plugins\SAP\models\node;

use plugins\SAP\util\Cpi;

class NodeAppSapCpiIflow extends NodeAppSapCpi {
    public static $name = 'sapcpi-iflow';
    public static $label = 'SAP CPI Call an iFlow';
    public static $icon = 'bi-send';
    public static $capability = 'sapcpi_runtime';
    public static $credentialLabel = 'SAP Cloud Integration (iFlows) credential';
    public static $defaultOperation = 'call';
    public static $defaultVariable = 'iflow';

    const OPERATIONS = [ 'call' => 'Call an iFlow' ];
    const WRITES = [ 'call' ];
    const METHODS = [ 'POST', 'GET', 'PUT', 'PATCH', 'DELETE' ];
    const BODY_TYPES = [ 'none' => 'None', 'text' => 'Text', 'json' => 'JSON', 'xml' => 'XML', 'file' => 'A project file' ];
    //an answer longer than this, or not text, is saved to the project's Files
    const MAX_TEXT = 5 * 1024 * 1024;

    protected static function operationFields() {
	return [
	    self::field('method', 'Method', [ 'call' ], [ 'type' => 'select', 'default' => 'POST', 'choices' => array_combine(self::METHODS, self::METHODS), 'ui' => [ 'width' => 3 ] ]),
	    self::field('path', 'iFlow address', [ 'call' ], [ 'required' => true, 'help' => 'The address of its HTTPS sender adapter, after /http/ (e.g. orders/create)',
		'ui' => [ 'expression' => 'text', 'width' => 9, 'placeholder' => 'orders/create' ] ]),
	    self::field('query', 'Query', [ 'call' ], [ 'type' => 'textarea', 'help' => 'A JSON object of query parameters (the iFlow gets them as headers); empty: none',
		'ui' => [ 'rows' => 2, 'expression' => true, 'code' => true, 'agent' => [ 'type' => 'object' ] ] ]),
	    self::field('headers', 'Headers', [ 'call' ], [ 'type' => 'textarea', 'help' => 'Name: value, one per line (or a JSON object); the iFlow must allow them (Allowed Headers)',
		'ui' => [ 'rows' => 2, 'expression' => true ] ]),
	    self::field('bodyType', 'Body', [ 'call' ], [ 'type' => 'select', 'default' => 'json', 'choices' => self::BODY_TYPES, 'ui' => [ 'width' => 6, 'newRow' => true ] ]),
	    self::field('contentType', 'Content type', [ 'call' ], [ 'help' => 'Empty: from the body (application/json, application/xml, text/plain, the file\'s)',
		'ui' => [ 'width' => 6, 'placeholder' => 'application/json' ] ]),
	    self::field('body', 'Content', [ 'call' ], [ 'type' => 'textarea', 'help' => 'Text, JSON or XML (with {{ }}); JSON: a value of another step is sent as JSON',
		'ui' => [ 'rows' => 5, 'expression' => true, 'code' => true, 'showIf' => [ 'key' => 'bodyType', 'operator' => 'in', 'value' => [ 'text', 'json', 'xml' ] ] ] ]),
	    self::field('file', 'File', [ 'call' ], [ 'help' => 'A project file: {{ file }} of another step, or its id',
		'ui' => [ 'expression' => 'text', 'showIf' => [ 'key' => 'bodyType', 'operator' => 'eq', 'value' => 'file' ] ] ]),
	    self::field('anyStatus', 'Treat any status as success', [ 'call' ], [ 'type' => 'switch', 'default' => false,
		'help' => 'Off: a status outside 200-299 is an error (On error) with Cloud Integration\'s text' ]),
	    //CLD: 2026-11-27T12:00:00+02:00: the folder of Files the saved files go in
	    self::filesFolderField([ 'ops' => [ 'call' ], 'help' => 'Where an answer that is a file (not text) is saved, e.g. Orders/{{ order.id }}; made when missing; empty: the top level' ]),
	];
    }

    protected static function resultOf($operation) {
	return [ 'type' => 'object', 'info' => '{ status, ok, headers, contentType, body, messageId, file }', 'fields' => [
	    'status' => [ 'type' => 'number', 'info' => 'the HTTP status' ],
	    'ok' => [ 'type' => 'boolean', 'info' => 'a status 200-299' ],
	    'headers' => [ 'type' => 'object', 'info' => 'lower-case name => value' ],
	    'contentType' => [ 'type' => 'string' ],
	    'body' => [ 'type' => 'any', 'info' => 'JSON or XML parsed when possible, else the text; null when saved as a file' ],
	    'messageId' => [ 'type' => 'string', 'info' => 'the message processing log id (null when the answer has none)' ],
	    'file' => [ 'type' => 'object', 'info' => '{ id, filename, size, contentType } of a binary answer (null otherwise)' ],
	] ];
    }

    //the body to send: [ body (null: none), content type ]
    protected function bodyOf(\Closure $value) {
	$type = (string)$this->cfg('bodyType', 'json');
	switch($type) {
	    case 'none':
		return [ null, '' ];
	    case 'file':
		[ $content, $name, $ct ] = $this->fileContent($value('file'), 'File');
		return [ $content, $ct ];
	    case 'json':
		$v = $value('body');
		if (is_string($v)) {
		    if (trim($v) === '')
			return [ null, '' ];
		    json_decode($v);
		    if (json_last_error() !== JSON_ERROR_NONE)
			throw new \RuntimeException('Content: not JSON (' . json_last_error_msg() . ')');
		    return [ $v, 'application/json' ];
		}
		return [ \util\JSON::encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json' ];
	    case 'xml':
		$v = trim(\util\Expression::toText($value('body')));
		if ($v === '')
		    return [ null, '' ];
		if ($v[0] !== '<')
		    throw new \RuntimeException('Content: not XML');
		return [ $v, 'application/xml' ];
	}
	$v = \util\Expression::toText($value('body'));
	return [ $v === '' ? null : $v, 'text/plain; charset=utf-8' ];
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$method = strtoupper((string)$this->cfg('method', 'POST'));
	if (!in_array($method, self::METHODS, true))
	    $method = 'POST';
	$path = $text('path');
	[ $body, $ct ] = $this->bodyOf($value);
	$headers = $this->headersOf($value, 'headers', 'Headers');
	foreach(array_keys($headers) as $h) {
	    if (in_array(strtolower($h), [ 'authorization', 'cookie', 'host', 'content-length', 'x-csrf-token' ], true))
		throw new \RuntimeException("Headers: `{$h}` is set by the credential");
	}
	$given = $text('contentType');
	if ($body !== null && !isset(array_change_key_case($headers)['content-type']))
	    $headers['Content-Type'] = $given !== '' ? $given : $ct;
	$o = [ 'headers' => $headers + [ 'Accept' => '*/*' ], 'query' => $this->jsonOf($value, 'query', 'Query') ];
	if ($body !== null)
	    $o['body'] = $body;
	$r = $this->client->iflow($method, $path, $o);

	$messageId = Cpi::messageId($r);
	$ok = $r['status'] >= 200 && $r['status'] < 300;
	if (!$ok && !$this->cfg('anyStatus', false))
	    throw new \RuntimeException(Cpi::errorText($r, "the iFlow {$path}") . ($messageId ? " (message {$messageId})" : ''));

	$mime = (string)$r['mime'];
	$textual = $mime === '' || preg_match('~^(text/|application/([\w.+-]*\+)?(json|xml)|application/(javascript|x-www-form-urlencoded))~i', $mime);
	$file = null;
	$out = null;
	if ($r['body'] !== '' && (!$textual || strlen($r['body']) > self::MAX_TEXT || ($mime === '' && !mb_check_encoding($r['body'], 'UTF-8')))) {
	    $ext = array_search($mime, \models\File::CONTENT_TYPES, true) ?: 'bin';
	    $file = $this->saveFile('iflow-' . preg_replace('~[^A-Za-z0-9_-]+~', '-', trim($path, '/')) . '-' . date('Ymd-His') . ".{$ext}", $r['body'], $mime ?: null);
	} elseif ($r['body'] !== '') {
	    if (str_contains($mime, 'json') && is_array($r['data']))
		$out = $r['data'];
	    elseif (str_contains($mime, 'xml') && ($x = self::xmlData($r['body'])) !== null)
		$out = $x;
	    else
		$out = (string)$r['body'];
	}
	$headersOut = [];
	foreach($r['headers'] as $k => $v) {
	    if (!in_array($k, [ 'set-cookie', 'x-csrf-token' ], true))
		$headersOut[$k] = $v;
	}
	return [ [ 'status' => $r['status'], 'ok' => $ok, 'headers' => (object)$headersOut, 'contentType' => (string)$r['contentType'], 'body' => $out, 'messageId' => $messageId, 'file' => $file ],
	    "{$method} /http/" . ltrim($path, '/') . ": HTTP {$r['status']}" . ($messageId ? ", message {$messageId}" : '') . ($file ? ", saved as {$file['filename']}" : '') ];
    }
}
