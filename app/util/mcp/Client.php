<?php

/*
    a client of an MCP server over Streamable HTTP (for models\credential\CredentialMcp and the AI steps):
    JSON-RPC requests by POST, answers as JSON or as an SSE stream (text/event-stream: the message with the request's id is taken),
    the server's Mcp-Session-Id kept and sent back, MCP-Protocol-Version sent after initialize. initialize() first, then listTools() / callTool(); close() ends the session. Errors: \Exception with a message for the user

    $c = new \util\mcp\Client('https://host/mcp', [ 'Authorization' => 'Bearer ...' ]);
    $info = $c->initialize();
    $tools = $c->listTools();
    $result = $c->callTool('name', [ ... ]);
    $c->close();
*/

namespace util\mcp;

class Client {
    const PROTOCOL_VERSION = '2025-06-18';
    //largest answer read (bytes)
    const MAX_RESPONSE = 5242880;
    //most tool list pages read
    const MAX_PAGES = 20;

    public $url;
    public $headers;
    public $timeout;
    //from initialize: the server's { name, version, ... }, the protocol version agreed, its instructions
    public $serverInfo = [];
    public $protocolVersion = null;
    public $instructions = null;

    //CLD: 2027-01-02T20:00:00+02:00: a server of the installation (mcp.json: may be on this machine); false: an account's, public addresses only or those the installation allows (util\Http::aiGuard)
    protected $installation;

    protected $sessionId = null;
    protected $nextId = 1;

    public function __construct($url, array $headers = [], $timeout = 30, $installation = false) {
	$this->url = (string)$url;
	$this->headers = $headers;
	$this->timeout = (int)$timeout;
	$this->installation = (bool)$installation;
    }

    //the handshake: initialize + notifications/initialized; returns the initialize result
    public function initialize() {
	$result = $this->request('initialize', [
	    'protocolVersion' => self::PROTOCOL_VERSION,
	    'capabilities' => (object)[],
	    'clientInfo' => [ 'name' => 'qflows', 'title' => 'qflows workflows', 'version' => \data\Version::NUMBER ], //the app's version
	]);
	$this->protocolVersion = (string)($result['protocolVersion'] ?? self::PROTOCOL_VERSION);
	$this->serverInfo = is_array($result['serverInfo'] ?? null) ? $result['serverInfo'] : [];
	$this->instructions = isset($result['instructions']) ? (string)$result['instructions'] : null;
	$this->notify('notifications/initialized');
	return $result;
    }

    //all the server's tools (every page): [ { name, description, inputSchema, ... } ]
    //inputSchema is kept as decoded JSON objects (stdClass): sent on to a model as it came (an empty `properties` stays {}, not [])
    public function listTools() {
	$tools = [];
	$cursor = null;
	for($page = 0; $page < self::MAX_PAGES; $page++) {
	    $result = $this->request('tools/list', $cursor !== null ? [ 'cursor' => $cursor ] : (object)[], false);
	    foreach((array)($result->tools ?? []) as $t) {
		if (is_object($t) && isset($t->name) && is_string($t->name))
		    $tools[] = [ 'name' => $t->name, 'title' => isset($t->title) ? (string)$t->title : null, 'description' => isset($t->description) ? (string)$t->description : '',
			'inputSchema' => is_object($t->inputSchema ?? null) ? $t->inputSchema : (object)[ 'type' => 'object', 'properties' => (object)[] ],
			//annotations (readOnlyHint: util\agent\Guard, a tool not marked read-only counts as one that changes something)
			'annotations' => is_object($t->annotations ?? null) ? (array)$t->annotations : [] ];
	    }
	    $cursor = $result->nextCursor ?? null;
	    if (!is_string($cursor) || $cursor === '')
		break;
	}
	return $tools;
    }

    //calls tool $name: the result { content: [...], structuredContent?, isError }
    public function callTool($name, array $arguments = []) {
	return $this->request('tools/call', [ 'name' => (string)$name, 'arguments' => (object)$arguments ]);
    }

    //ends the server's session, when it gave one (DELETE; a refusal is fine)
    public function close() {
	if ($this->sessionId === null)
	    return;
	$this->send('DELETE', null);
	$this->sessionId = null;
    }

    //a request: its result, or \Exception (the server's JSON-RPC error)
    //$assoc = false: the result as decoded JSON objects (stdClass), as json_decode without assoc
    public function request($method, $params = null, $assoc = true) {
	$id = $this->nextId++;
	$msg = [ 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method ];
	if ($params !== null)
	    $msg['params'] = $params;
	[ $status, $type, $body ] = $this->send('POST', $msg);
	if ($status >= 400 && !str_contains($type, 'json') && !str_contains($type, 'event-stream'))
	    throw new \Exception("{$method}: HTTP status {$status}");

	$answer = null;
	$raw = $body;
	if (str_contains($type, 'text/event-stream')) {
	    //SSE: events separated by a blank line; the data lines of an event form one JSON-RPC message
	    foreach(preg_split('/\r?\n\r?\n/', $body) as $event) {
		$data = [];
		foreach(preg_split('/\r?\n/', $event) as $line) {
		    if (str_starts_with($line, 'data:'))
			$data[] = ltrim(substr($line, 5), ' ');
		}
		$m = $data ? json_decode(implode("\n", $data), true) : null;
		if (is_array($m) && ($m['id'] ?? null) === $id && (array_key_exists('result', $m) || array_key_exists('error', $m))) {
		    $answer = $m;
		    $raw = implode("\n", $data);
		    break;
		}
	    }
	} else {
	    $m = json_decode($body, true);
	    if (is_array($m) && array_is_list($m)) {
		foreach($m as $one) {
		    if (is_array($one) && ($one['id'] ?? null) === $id)
			$answer = $one;
		}
	    } else {
		$answer = $m;
	    }
	}
	if (!is_array($answer))
	    throw new \Exception("{$method}: " . ($status >= 400 ? "HTTP status {$status}" : 'no JSON-RPC answer (is the URL an MCP server?)'));
	if (isset($answer['error'])) {
	    $e = $answer['error'];
	    throw new \Exception("{$method}: " . (is_array($e) ? (string)($e['message'] ?? 'error') . (isset($e['code']) ? " ({$e['code']})" : '') : (string)$e));
	}
	if (!$assoc) {
	    $o = json_decode($raw);
	    if (is_array($o)) {
		foreach($o as $one) {
		    if (is_object($one) && ($one->id ?? null) === $id)
			$o = $one;
		}
	    }
	    return is_object($o->result ?? null) ? $o->result : (object)[];
	}
	return is_array($answer['result'] ?? null) ? $answer['result'] : [];
    }

    //a notification (no answer expected)
    public function notify($method, $params = null) {
	$msg = [ 'jsonrpc' => '2.0', 'method' => $method ];
	if ($params !== null)
	    $msg['params'] = $params;
	$this->send('POST', $msg);
    }

    //an HTTP exchange: [ status, content type, body ]; keeps the session id the server gives
    protected function send($method, $msg) {
	$lines = [ 'Accept: application/json, text/event-stream', 'User-Agent: qflows-Workflow' ];
	if ($this->protocolVersion !== null)
	    $lines[] = 'MCP-Protocol-Version: ' . $this->protocolVersion;
	if ($this->sessionId !== null)
	    $lines[] = 'Mcp-Session-Id: ' . $this->sessionId;
	foreach($this->headers as $name => $value)
	    $lines[] = $name . ': ' . str_replace([ "\r", "\n" ], ' ', (string)$value);

	//through util\Http
	$o = \util\Http::aiGuard($this->installation) + [ 'headers' => $lines, 'timeout' => $this->timeout, 'maxBytes' => self::MAX_RESPONSE ];
	if ($msg !== null)
	    $o['json'] = $msg;
	$r = \util\Http::request($method, $this->url, $o);
	if ($r['tooLarge'])
	    throw new \Exception('the MCP server answered more than ' . (self::MAX_RESPONSE / 1048576) . ' MB');
	if ($r['error'] !== null)
	    throw new \Exception('no answer from ' . \util\Http::shown($this->url) . ": {$r['error']}");
	[ $status, $body, $respHeaders ] = [ $r['status'], $r['body'], $r['headers'] ];
	//the credential named only when one was sent (an Authorization or another header given); the server's reason added (e.g. a server that refuses the Host header,
	//Playwright MCP: "Access is only allowed at localhost:8931")
	if ($status === 401 || $status === 403) {
	    $reason = trim(mb_substr(preg_replace('/\s+/', ' ', strip_tags((string)$body)), 0, 200));
	    throw new \Exception('the MCP server refused ' . ($this->headers ? 'the credential' : 'the request') . " (HTTP status {$status})" . ($reason !== '' ? ": {$reason}" : ''));
	}
	if (isset($respHeaders['mcp-session-id']) && $respHeaders['mcp-session-id'] !== '')
	    $this->sessionId = $respHeaders['mcp-session-id'];
	return [ $status, strtolower((string)($respHeaders['content-type'] ?? '')), $body ];
    }
}
