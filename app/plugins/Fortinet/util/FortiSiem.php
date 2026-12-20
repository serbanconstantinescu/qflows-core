<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: the client of the FortiSIEM REST API (Integration API Guide 6.7.4; the JSON incident API needs 6.3+, CMDB device list 6.5+), for the FortiSIEM
    credential, steps and incident trigger. https://<supervisor>/phoenix/rest/...; Basic authentication as `<organization>/<user>:<password>` (the organization `super` in Enterprise
    deployments, an organization's name for its own account in Service Provider ones). Its answers are JSON (pub/incident, watchlist, device/list), XML (cmdbDeviceInfo,
    config/Domain, query results: util\Xml::toArray) or plain text (an event query's id, its progress): decoded as they come. The watch list API answers { response, status: Success |
    Failed }: a Failed one (also with HTTP 200) is an error. Public addresses only, unless the account allows private network addresses (a Supervisor is usually on one); the certificate
    checked unless the credential trusts it (a default installation's is self-signed).

    $f = new FortiSiem($cred, $aid, $timeout);
    $f->request($method, $path, $query, $body)     the answer decoded (JSON: an array, XML: util\Xml::toArray, else the text); \RuntimeException on an error
	$body: null none, an array: JSON, a text: XML (Content-Type text/xml)
    FortiSiem::find($tree, $name)                  the elements $name anywhere in an XML answer (util\Xml::toArray), as a list

    FortiSiem::$testing: the check suite's local server (http://127.0.0.1): no https, no address guard
*/

namespace plugins\Fortinet\util;

class FortiSiem {
    const MAX_ANSWER = 30 * 1024 * 1024;

    public static $testing = false;

    protected $cred;
    protected $aid;
    protected $timeout;
    protected $start;

    public function __construct($cred, $aid, $timeout = 60) {
	$this->cred = $cred;
	$this->aid = $aid;
	$this->timeout = max(1, (int)$timeout);
	$this->start = microtime(true);
    }

    //the Supervisor's address as given, without a trailing / and without a /phoenix/... pasted after it
    public static function baseUrl($url) {
	return preg_replace('~/phoenix(/.*)?$~i', '', rtrim(trim((string)$url), '/'));
    }

    //the Basic user: <organization>/<user> (the organization: `super` when empty)
    public static function user($cred) {
	$org = trim((string)$cred->organization);
	return ($org === '' ? 'super' : $org) . '/' . trim((string)$cred->username);
    }

    public function left() {
	return $this->timeout - (int)(microtime(true) - $this->start);
    }

    protected function options() {
	$account = $this->aid ? \V::app()->om->findById('Account', (string)$this->aid) : null;
	return [
	    'auth' => [ 'basic', self::user($this->cred), (string)$this->cred->password ],
	    'https' => !self::$testing,
	    'public' => !self::$testing,
	    'private' => (bool)($account->allow_private_addresses ?? false),
	    'insecure' => (bool)$this->cred->trustCertificate,
	];
    }

    //the address of $path with $query
    protected function url($path, array $query) {
	$path = '/' . ltrim((string)$path, '/');
	if (!preg_match('~^/phoenix/rest/[A-Za-z0-9/_.,%-]*$~', $path) || str_contains($path, '..'))
	    throw new \RuntimeException("not a FortiSIEM API path: `{$path}`");
	$q = [];
	foreach($query as $k => $v) {
	    foreach(is_array($v) ? $v : [ $v ] as $one) {
		if ($one !== null && $one !== '')
		    $q[] = rawurlencode((string)$k) . '=' . rawurlencode(is_bool($one) ? ($one ? 'true' : 'false') : (string)$one);
	    }
	}
	return self::baseUrl($this->cred->serverUrl) . $path . ($q ? '?' . implode('&', $q) : '');
    }

    public function request($method, $path, array $query = [], $body = null) {
	$left = $this->left();
	if ($left < 1)
	    throw new \RuntimeException("the step's timeout ({$this->timeout} s) passed");
	$o = [ 'timeout' => $left, 'maxBytes' => self::MAX_ANSWER, 'headers' => [ 'Accept' => 'application/json, application/xml, text/xml, text/plain' ] ] + $this->options();
	if (is_array($body))
	    $o['json'] = $body;
	elseif ($body !== null) {
	    $o['body'] = (string)$body;
	    $o['headers']['Content-Type'] = 'text/xml';
	} elseif ($method !== 'GET')
	    $o['body'] = '';
	$r = \util\Http::request($method, $this->url($path, $query), $o);
	if ($r['error'] !== null)
	    throw new \RuntimeException($r['tooLarge'] ? 'the answer is larger than ' . (self::MAX_ANSWER >> 20) . ' MB' : 'no answer from ' . \util\Http::shown(self::baseUrl($this->cred->serverUrl)) . ": {$r['error']}");
	$text = (string)$r['body'];
	if ($r['status'] === 401)
	    throw new \RuntimeException('HTTP status 401: the user or password is refused (the user is <organization>/<user>, e.g. super/admin)');
	if ($r['status'] === 403)
	    throw new \RuntimeException('HTTP status 403: this FortiSIEM user may not do this');
	$data = self::decode($text);
	if ($r['status'] >= 400)
	    throw new \RuntimeException(self::errorText($data, $r['status']));
	if (is_array($data) && ($data['status'] ?? '') === 'Failed')
	    throw new \RuntimeException('FortiSIEM: ' . mb_substr(trim(\util\Expression::toText($data['response'] ?? 'failed')), 0, 300));
	return $data;
    }

    //an answer: JSON decoded, XML as util\Xml::toArray, else its text (trimmed)
    public static function decode($text) {
	$t = trim((string)$text);
	if ($t === '')
	    return null;
	if ($t[0] === '{' || $t[0] === '[') {
	    $d = json_decode($t, true);
	    if ($d !== null || $t === 'null')
		return $d;
	}
	if ($t[0] === '<') {
	    try {
		return \util\Xml::toArray($t);
	    } catch (\RuntimeException $e) {
		return $t;
	    }
	}
	return $t;
    }

    //an error answer: its text (JSON's response / message / error, XML's error description, else the start of the text), with the HTTP status
    public static function errorText($data, $status) {
	$text = "HTTP status {$status}";
	$why = '';
	if (is_array($data)) {
	    foreach([ 'response', 'message', 'error', 'errorMessage' ] as $k)
		if (isset($data[$k]) && !is_array($data[$k])) {
		    $why = (string)$data[$k];
		    break;
		}
	    if ($why === '' && ($e = self::find($data, 'error')))
		$why = trim(\util\Expression::toText(is_array($e[0]) ? ($e[0]['description'] ?? $e[0]['#text'] ?? $e[0]['@code'] ?? '') : $e[0]));
	} elseif (is_string($data))
	    $why = strip_tags($data);
	$why = trim(preg_replace('/\s+/', ' ', $why));
	if ($why !== '')
	    $text .= ': ' . mb_substr($why, 0, 300);
	elseif ((int)$status === 404)
	    $text .= ': not found (the object, or this FortiSIEM version has no such request)';
	return $text;
    }

    //the elements $name anywhere in $tree (an XML answer as util\Xml::toArray; a JSON one too), outermost first, as one list
    public static function find($tree, $name, $depth = 0) {
	if (!is_array($tree) || $depth > 12)
	    return [];
	if (!array_is_list($tree) && array_key_exists($name, $tree))
	    return \util\Xml::children($tree, $name);
	$found = [];
	foreach($tree as $v)
	    if (is_array($v))
		array_push($found, ...self::find($v, $name, $depth + 1));
	return $found;
    }

    //an XML element of util\Xml::toArray as a plain object: its attributes without @, its #text as `value` (when it has attributes or children), children as they are
    public static function plain($el) {
	if (!is_array($el))
	    return $el;
	if (array_is_list($el))
	    return array_map([ self::class, 'plain' ], $el);
	$out = [];
	foreach($el as $k => $v) {
	    $k = (string)$k;
	    $out[$k === '#text' ? 'value' : ltrim($k, '@')] = self::plain($v);
	}
	return $out;
    }

    //a time as FortiSIEM's epoch milliseconds: a number (ms, or s when below 10^11) or a date text (strtotime: `-1 hour`, `yesterday`, ISO 8601)
    public static function ms($value, $label) {
	$v = trim(\util\Expression::toText($value));
	if (preg_match('/^\d{1,15}$/', $v))
	    return (int)$v < 100000000000 ? (int)$v * 1000 : (int)$v;
	$t = strtotime($v);
	if ($v === '' || $t === false)
	    throw new \RuntimeException("{$label}: not a date / time: `" . mb_substr($v, 0, 64) . '`');
	return $t * 1000;
    }

    //epoch milliseconds as ISO 8601 (UTC), '' for none
    public static function iso($ms) {
	return is_numeric($ms) && (int)$ms > 0 ? gmdate('Y-m-d\TH:i:s\Z', intdiv((int)$ms, 1000)) : '';
    }
}
