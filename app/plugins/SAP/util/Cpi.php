<?php

/*
    the client of SAP Cloud Integration (CPI, SAP Integration Suite) on SAP BTP, for the SAP plugin's credentials, steps and trigger. One credential, one address:
	- runtime (CredentialSapCpiRuntime, a Process Integration Runtime service key of plan integration-flow): the iFlows' endpoints, <url>/http/<path> (iflow())
	- API (CredentialSapCpiApi, plan api): the OData API (v2), <url>/api/v1/<resource> (odata(), odataList(), value())
    Sign-in (the credential's authMode): oauth - a token of the service key's token URL (client credentials grant, the client id and secret in Basic), sent as Bearer, kept in
    the process until shortly before it expires (Rest::token) and fetched again once on a 401; certificate - the service key's client certificate and key (mutual TLS) on every
    request, no token; basic - user and password (Neo; on Cloud Foundry an integration-flow key's client id and secret).
    The server's certificate is always verified (the credential's trusted CAs added to the system's); the addresses are checked as util\Http's guard checks them (public;
    private network ones too when the account allows them).
    The API: JSON (Accept: application/json, $format=json on reads); lists follow OData v2's paging (d.results, d.__next on the same host) up to At most; a POST, PUT, PATCH,
    MERGE or DELETE first fetches a CSRF token (X-CSRF-Token: Fetch, with its cookies), fetched again once on a 403 that answers x-csrf-token: Required (an iFlow whose
    sender adapter is CSRF protected too: fetched only after such a 403). A 429 or 503 is waited for once (Retry-After, at most MAX_WAIT s and the time left).
    Errors (\RuntimeException): "SAP Cloud Integration: <SAP's message> (<code>)", or the status and an excerpt of the answer; never the secrets (no header, no token in a text).
    Dates of OData v2 ("/Date(1700000000000)/") are given as ISO 8601 (UTC): iso()
*/

namespace plugins\SAP\util;

class Cpi {
    const MAX_WAIT = 30;
    const API = '/api/v1';
    const WRITES = [ 'POST', 'PUT', 'PATCH', 'MERGE', 'DELETE' ];

    protected $cred;
    protected $aid;
    protected $timeout;
    protected $deadline;
    protected $private = false;
    //the CSRF token of this client and its cookies: [ token, cookie ] per address root
    protected $csrf = [];

    public function __construct($cred, $aid, $timeout = 60) {
	$this->cred = $cred;
	$this->aid = $aid;
	$this->timeout = max(1, (int)$timeout);
	$this->deadline = microtime(true) + $this->timeout;
	$account = $aid ? \V::app()->om->findById('Account', (string)$aid) : null;
	$this->private = (bool)($account->allow_private_addresses ?? false);
    }

    // ------------------------------------------------------------------------------------
    //addresses

    //the address of a service key's url as given (a trailing /, a pasted /api/v1... or /http/... dropped): scheme and host (and a path prefix, when there is one)
    public static function root($url) {
	$url = rtrim(trim((string)$url), '/');
	return rtrim(preg_replace('~/(api/v1|http)(/.*)?$~i', '', $url), '/');
    }

    public function apiUrl($path = '') {
	return self::root($this->cred->url) . self::API . ($path === '' ? '/' : '/' . ltrim((string)$path, '/'));
    }

    //an OData key: 'text' (quotes doubled), URL-encoded
    public static function key($value) {
	return "'" . rawurlencode(str_replace("'", "''", (string)$value)) . "'";
    }

    //an OData v2 string literal for $filter: 'text' (quotes doubled)
    public static function literal($value) {
	return "'" . str_replace("'", "''", (string)$value) . "'";
    }

    //an OData v2 datetime literal (UTC) of a Unix time
    public static function datetime($unix) {
	return "datetime'" . gmdate('Y-m-d\TH:i:s', (int)$unix) . "'";
    }

    //"/Date(1700000000000)/" (or "/Date(1700000000000+0000)/") as ISO 8601 UTC; other text as it is; null as null
    public static function iso($v) {
	if (is_string($v) && preg_match('~^/Date\((-?\d+)(?:[+-]\d{4})?\)/$~', $v, $m))
	    return gmdate('Y-m-d\TH:i:s', intdiv((int)$m[1], 1000)) . '.' . sprintf('%03d', abs((int)$m[1]) % 1000) . 'Z';
	return $v;
    }

    //the Unix time of an OData date or ISO text (0: none)
    public static function unix($v) {
	if (is_string($v) && preg_match('~^/Date\((-?\d+)~', $v, $m))
	    return intdiv((int)$m[1], 1000);
	$t = is_string($v) && $v !== '' ? strtotime($v) : false;
	return $t === false ? 0 : $t;
    }

    public function left() {
	return Rest::left($this->deadline);
    }

    // ------------------------------------------------------------------------------------
    //signing in

    protected function mode() {
	return in_array((string)$this->cred->authMode, [ 'oauth', 'certificate', 'basic' ], true) ? (string)$this->cred->authMode : 'oauth';
    }

    //the token of the credential: [ token, expires ] (cached in the process; $fresh: a new one)
    public function token($fresh = false) {
	$tokenUrl = trim((string)$this->cred->tokenUrl);
	$id = trim((string)$this->cred->clientId);
	$secret = (string)$this->cred->clientSecret;
	if ($tokenUrl === '' || $id === '' || $secret === '')
	    throw new \RuntimeException('the credential has no token URL, client id or client secret');
	$key = 'sapcpi:' . sha1($tokenUrl . "\n" . $id . "\n" . $secret);
	return Rest::token($key, function() use ($tokenUrl, $id, $secret) {
	    $r = Rest::send('POST', $tokenUrl, $this->tls() + [
		'headers' => [ 'Authorization' => 'Basic ' . base64_encode("{$id}:{$secret}"), 'Accept' => 'application/json' ],
		'form' => [ 'grant_type' => 'client_credentials' ],
		'private' => $this->private,
		'maxBytes' => 1024 * 1024,
	    ], $this->deadline);
	    $d = is_array($r['data']) ? $r['data'] : [];
	    if ($r['status'] !== 200 || empty($d['access_token'])) {
		$why = trim((string)($d['error_description'] ?? $d['error'] ?? '')) ?: Rest::excerpt($r['body'], 160);
		throw new \RuntimeException("the token URL refused the client id and secret (HTTP {$r['status']}" . ($why !== '' ? ": {$why}" : '') . ')');
	    }
	    return [ (string)$d['access_token'], time() + max(60, (int)($d['expires_in'] ?? 3600)) ];
	}, $fresh);
    }

    //the TLS options: the trusted CAs; the client certificate (certificate sign-in)
    protected function tls() {
	$o = [];
	if (trim((string)$this->cred->caCerts) !== '')
	    $o['caCerts'] = (string)$this->cred->caCerts;
	if ($this->mode() === 'certificate') {
	    $o['clientCert'] = self::pemText($this->cred->certificate);
	    $o['clientKey'] = self::pemText($this->cred->privateKey);
	}
	return $o;
    }

    //a PEM text as pasted from a service key (literal \n made line breaks)
    public static function pemText($v) {
	return trim(str_replace([ '\\r\\n', '\\n', "\r\n" ], "\n", (string)$v)) . "\n";
    }

    //the Authorization header of a request ([] for the certificate)
    protected function authHeaders($fresh = false) {
	switch($this->mode()) {
	    case 'basic':
		return [ 'Authorization' => 'Basic ' . base64_encode(trim((string)$this->cred->clientId) . ':' . (string)$this->cred->clientSecret) ];
	    case 'certificate':
		return [];
	}
	return [ 'Authorization' => 'Bearer ' . $this->token($fresh)[0] ];
    }

    // ------------------------------------------------------------------------------------
    //requests

    //one request to the tenant: signed in; a 401 with a token: a new token, once; a 429 / 503: waited for once; $csrfRoot: the address whose CSRF token a write carries
    //(fetched first; again once on a 403 "x-csrf-token: Required"); $lazy: fetched only after such a 403 (an iFlow: most are not CSRF protected, and a GET of an iFlow that
    //takes any method would run it). The answer of util\Http (+ data)
    public function send($method, $url, array $o = [], $csrfRoot = null, $lazy = false) {
	$method = strtoupper((string)$method);
	$headers = (array)($o['headers'] ?? []);
	$freshToken = false;
	$csrfAgain = false;
	$waited = false;
	for ($try = 0; $try < 5; $try++) {
	    $h = array_merge($headers, $this->authHeaders($freshToken));
	    $write = in_array($method, self::WRITES, true);
	    if ($csrfRoot !== null && $write && (!$lazy || $csrfAgain)) {
		[ $token, $cookie ] = $this->csrfToken($csrfRoot, $csrfAgain);
		if ($token !== '')
		    $h['X-CSRF-Token'] = $token;
		if ($cookie !== '')
		    $h['Cookie'] = $cookie;
	    }
	    $r = Rest::send($method, $url, array_merge($o, $this->tls(), [ 'headers' => $h, 'private' => $this->private ]), $this->deadline);
	    if ($r['status'] === 401 && $this->mode() === 'oauth' && !$freshToken) {
		$freshToken = true;
		continue;
	    }
	    if ($r['status'] === 403 && $csrfRoot !== null && $write && !$csrfAgain && strcasecmp(trim((string)($r['headers']['x-csrf-token'] ?? '')), 'required') === 0) {
		$csrfAgain = true;
		continue;
	    }
	    if (in_array($r['status'], [ 429, 503 ], true) && !$waited) {
		$wait = Rest::retryAfter($r);
		$left = (int)floor($this->deadline - microtime(true));
		if ($wait <= self::MAX_WAIT && $wait < $left - 1) {
		    $waited = true;
		    if ($wait > 0)
			sleep($wait);
		    continue;
		}
	    }
	    return $r;
	}
	return $r;
    }

    //the CSRF token of address $root and its cookies: [ token, cookie ] (kept in this client; $fresh: fetched again)
    protected function csrfToken($root, $fresh = false) {
	if (!$fresh && isset($this->csrf[$root]))
	    return $this->csrf[$root];
	$r = Rest::send('GET', $root, array_merge($this->tls(), [ 'headers' => array_merge([ 'X-CSRF-Token' => 'Fetch', 'Accept' => 'application/json' ], $this->authHeaders()),
	    'private' => $this->private, 'maxBytes' => 2 * 1024 * 1024 ]), $this->deadline);
	if ($r['status'] === 401 && $this->mode() === 'oauth')
	    $r = Rest::send('GET', $root, array_merge($this->tls(), [ 'headers' => array_merge([ 'X-CSRF-Token' => 'Fetch', 'Accept' => 'application/json' ], $this->authHeaders(true)),
		'private' => $this->private, 'maxBytes' => 2 * 1024 * 1024 ]), $this->deadline);
	if (in_array($r['status'], [ 401, 403 ], true) && empty($r['headers']['x-csrf-token']))
	    throw new \RuntimeException(self::errorText($r, 'the CSRF token was refused'));
	return $this->csrf[$root] = [ trim((string)($r['headers']['x-csrf-token'] ?? '')), Rest::cookies($r) ];
    }

    //SAP's message of an error answer: "SAP Cloud Integration: <message> (<code>)"; else the status and an excerpt
    public static function errorText(array $r, $prefix = '') {
	$d = $r['data'] ?? null;
	$message = '';
	$code = '';
	if (is_array($d) && isset($d['error'])) {
	    $e = (array)$d['error'];
	    $message = is_array($e['message'] ?? null) ? (string)($e['message']['value'] ?? '') : (string)($e['message'] ?? '');
	    $code = (string)($e['code'] ?? '');
	} elseif (is_array($d) && (isset($d['error_description']) || isset($d['message']))) {
	    $message = (string)($d['error_description'] ?? $d['message']);
	} elseif (str_contains((string)($r['mime'] ?? ''), 'xml') && preg_match('~<(?:\w+:)?message[^>]*>(.*?)</(?:\w+:)?message>~s', (string)$r['body'], $m)) {
	    $message = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_XML1);
	    if (preg_match('~<(?:\w+:)?code[^>]*>(.*?)</(?:\w+:)?code>~s', (string)$r['body'], $c))
		$code = trim($c[1]);
	}
	$message = trim($message);
	if ($message !== '')
	    return ($prefix !== '' ? "{$prefix}: " : '') . 'SAP Cloud Integration: ' . mb_substr($message, 0, 1000) . ($code !== '' && $code !== $message ? " ({$code})" : '');
	$hint = match((int)$r['status']) {
	    401 => ' (not signed in: check the client id and secret, or the certificate)',
	    403 => ' (the service key\'s roles do not allow this)',
	    404 => ' (not found: check the address and the path)',
	    default => '',
	};
	$excerpt = Rest::excerpt($r['body'] ?? '', 300);
	return ($prefix !== '' ? "{$prefix}: " : '') . "SAP Cloud Integration: HTTP {$r['status']}{$hint}" . ($excerpt !== '' ? ": {$excerpt}" : '');
    }

    // ------------------------------------------------------------------------------------
    //the OData API

    //a call of the API: the decoded answer (OData v2's d: an entity, or { results }); $raw: util\Http's answer instead. A non-2xx status: an error
    public function odata($method, $path, array $query = [], $body = null, array $headers = [], $raw = false) {
	$method = strtoupper((string)$method);
	if ($method === 'GET')
	    $query += [ '$format' => 'json' ];
	$url = $this->apiUrl($path) . self::queryString($query, str_contains((string)$path, '?'));
	$o = [ 'headers' => $headers + [ 'Accept' => 'application/json' ] ];
	if ($body !== null) {
	    if (is_string($body))
		$o['body'] = $body;
	    else
		$o['json'] = $body;
	}
	$r = $this->send($method, $url, $o, $this->apiUrl());
	if ($raw)
	    return $r;
	if ($r['status'] < 200 || $r['status'] >= 300)
	    throw new \RuntimeException(self::errorText($r));
	if (is_array($r['data']))
	    return array_key_exists('d', $r['data']) ? $r['data']['d'] : $r['data'];
	return $r['body'] === '' ? null : (string)$r['body'];
    }

    //a list of the API, page after page (d.results, d.__next), up to $max: [ rows, truncated, total (d.__count when asked with $inlinecount, else null) ]
    public function odataList($path, array $query, $max) {
	$max = max(1, (int)$max);
	$rows = [];
	$total = null;
	$url = $this->apiUrl($path) . self::queryString($query + [ '$format' => 'json' ]);
	$host = strtolower((string)parse_url($url, PHP_URL_HOST));
	for ($page = 0; $page < 1000 && $url !== null; $page++) {
	    $r = $this->send('GET', $url, [ 'headers' => [ 'Accept' => 'application/json' ] ]);
	    if ($r['status'] < 200 || $r['status'] >= 300)
		throw new \RuntimeException(self::errorText($r));
	    $d = is_array($r['data']) ? ($r['data']['d'] ?? $r['data']) : null;
	    if (!is_array($d))
		throw new \RuntimeException('SAP Cloud Integration: the answer is not OData JSON: ' . Rest::excerpt($r['body'], 160));
	    $list = isset($d['results']) ? (array)$d['results'] : (array_is_list($d) ? $d : []);
	    if ($total === null && isset($d['__count']))
		$total = (int)$d['__count'];
	    foreach($list as $row) {
		if (count($rows) >= $max)
		    return [ $rows, true, $total ];
		$rows[] = $row;
	    }
	    $next = isset($d['__next']) ? (string)$d['__next'] : '';
	    $url = null;
	    if ($next !== '') {
		//relative to the API, or absolute on the same host
		$abs = preg_match('~^https?://~i', $next) ? $next : $this->apiUrl($next);
		if (strtolower((string)parse_url($abs, PHP_URL_HOST)) !== $host)
		    throw new \RuntimeException('SAP Cloud Integration: the next page is on another host: ' . \util\Http::shown($abs));
		$url = $abs . (str_contains($abs, '$format=') ? '' : (str_contains($abs, '?') ? '&' : '?') . '$format=json');
	    }
	}
	return [ $rows, false, $total ];
    }

    //the raw value of a resource ($value: an error text, an attachment): [ body, contentType ]; null on 404 or 204
    public function value($path) {
	$r = $this->send('GET', $this->apiUrl($path), [ 'headers' => [ 'Accept' => '*/*' ] ]);
	if (in_array($r['status'], [ 204, 404 ], true))
	    return null;
	if ($r['status'] < 200 || $r['status'] >= 300)
	    throw new \RuntimeException(self::errorText($r));
	return [ (string)$r['body'], (string)$r['contentType'] ];
    }

    //?a=b (+ & when $more) of OData options: $ and spaces kept readable as the API's examples write them
    public static function queryString(array $query, $more = false) {
	$query = array_filter($query, fn($v) => $v !== null && $v !== '');
	if (!$query)
	    return '';
	$parts = [];
	foreach($query as $k => $v)
	    $parts[] = str_replace('%24', '$', rawurlencode((string)$k)) . '=' . str_replace([ '%24', '%27', '%28', '%29', '%2C' ], [ '$', "'", '(', ')', ',' ], rawurlencode((string)$v));
	return ($more ? '&' : '?') . implode('&', $parts);
    }

    // ------------------------------------------------------------------------------------
    //the runtime: an iFlow

    //a call of an iFlow's endpoint <url>/http/<path>: util\Http's answer (any status: the step decides); $o: headers, body, upload, query (an array)
    public function iflow($method, $path, array $o = []) {
	$path = ltrim((string)$path, '/');
	if (!\util\Validator::rule('apiPath', $path, 'any', [ 'query' => false ]))
	    throw new \RuntimeException('Path: the address of the iFlow after /http/ (e.g. orders/create; no scheme, no .., no ?)');
	$query = (array)($o['query'] ?? []);
	unset($o['query']);
	$url = self::root($this->cred->url) . '/http/' . $path . Rest::query(array_map(fn($v) => is_scalar($v) ? (string)$v : json_encode($v), $query));
	return $this->send($method, $url, $o, $url, true);
    }

    //the message processing log id of an iFlow's answer: its SAP_MessageProcessingLogID header, else the id an error text names ("MPL ID ...: <id>"); null when none
    public static function messageId(array $r) {
	$h = trim((string)($r['headers']['sap_messageprocessinglogid'] ?? ''));
	if ($h !== '')
	    return $h;
	if (preg_match('~(?:MPL ID|message processing log id|MessageProcessingLogID)[^:\n]{0,40}:\s*([A-Za-z0-9_-]{16,64})~i', (string)($r['body'] ?? ''), $m))
	    return $m[1];
	return null;
    }
}
