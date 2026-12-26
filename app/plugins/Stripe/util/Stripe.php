<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: the client of Stripe's API (v1), for the Stripe credential, steps and trigger: https://api.stripe.com/v1/<path>, the key as a Bearer token,
    parameters form-encoded (Stripe's nesting: metadata[k], line_items[0][price]; booleans as true / false), answers JSON. Stripe-Version is always sent (VERSION: the shapes the
    steps read), so the account's default version does not matter; Stripe-Account when the credential names a connected account.
    Every POST has an Idempotency-Key (the caller's, else a random one): a request that got no answer, a 409, a 429 or a 5xx is sent again (TRIES in all, while the step's
    timeout allows) and Stripe does it once.

    $s = new Stripe($cred, $timeout);
    $s->get($path, $params) / post($path, $params, $key) / delete($path, $params)     the answer; \RuntimeException with Stripe's message, code and parameter
    $s->all($path, $params, $max)              a list, paged (starting_after; a search: next_page): [ items, truncated ]
    Stripe::form($params)                      the form body
    Stripe::minor($amount, $currency, $label)  "19.90" in the currency's smallest unit (1990; JPY 500 -> 500; KWD 1.250 -> 1250), counted on the text, never as a float
    Stripe::shown($minor, $currency)           1990, ron -> "19.90 RON"
    Stripe::verify($raw, $header, $secret)     a webhook's Stripe-Signature (t=…,v1=…): HMAC-SHA256 of "<t>.<body>", at most TOLERANCE seconds old

    Stripe::$testUrl: the check suite's local server (in place of https://api.stripe.com): no https, no address guard
*/

namespace plugins\Stripe\util;

use util\Http;

class Stripe {
    const URL = 'https://api.stripe.com';
    const VERSION = '2026-12-16.endive';
    const MAX_ANSWER = 20 * 1024 * 1024;
    //the most items Stripe gives in one page
    const PAGE = 100;
    const TRIES = 3;
    const TOLERANCE = 300;
    //the currencies without a smaller unit, and those with thousandths (docs.stripe.com/currencies; the others: hundredths, ISK and UGX too)
    const ZERO_DECIMAL = [ 'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' ];
    const THREE_DECIMAL = [ 'bhd', 'jod', 'kwd', 'omr', 'tnd' ];

    public static $testUrl = null;

    protected $key;
    protected $account;
    protected $timeout;
    protected $start;

    //$account false: the credential's connected account is left out (the platform's own webhook endpoints)
    public function __construct($cred, $timeout = 60, $account = true) {
	$this->key = trim((string)$cred->secretKey);
	$this->account = $account ? trim((string)$cred->account) : '';
	$this->timeout = max(1, (int)$timeout);
	$this->start = microtime(true);
    }

    protected function left() {
	return \util\vendor\Rest::left($this->start, $this->timeout);
    }

    // ------------------------------------------------------------------------------------
    //requests

    public function get($path, array $params = []) {
	return $this->request('GET', $path, $params);
    }

    public function post($path, array $params = [], $key = '') {
	return $this->request('POST', $path, $params, $key);
    }

    public function delete($path, array $params = []) {
	return $this->request('DELETE', $path, $params);
    }

    public function request($method, $path, array $params = [], $key = '') {
	$testing = self::$testUrl !== null;
	$url = ($testing ? self::$testUrl : self::URL) . '/v1/' . ltrim((string)$path, '/');
	$headers = [ 'Authorization' => 'Bearer ' . $this->key, 'Stripe-Version' => self::VERSION ];
	if ($this->account !== '')
	    $headers['Stripe-Account'] = $this->account;
	$form = self::form($params);
	$o = [ 'https' => !$testing, 'public' => !$testing, 'maxBytes' => self::MAX_ANSWER ];
	if ($method === 'POST') {
	    $headers += [ 'Idempotency-Key' => (string)$key !== '' ? (string)$key : 'qflows-' . bin2hex(random_bytes(16)), 'Content-Type' => 'application/x-www-form-urlencoded' ];
	    $o['body'] = $form;
	} elseif ($form !== '')
	    $url .= (str_contains($url, '?') ? '&' : '?') . $form;
	$o['headers'] = $headers;

	for ($try = 1; ; $try++) {
	    $r = Http::json($method, $url, $o + [ 'timeout' => $this->left() ]);
	    $again = $r['error'] !== null ? !$r['tooLarge'] && $method !== 'DELETE'
		: ($r['headers']['stripe-should-retry'] ?? '') !== 'false' && ($r['status'] === 409 || $r['status'] === 429 || $r['status'] >= 500);
	    $wait = max($try, min(20, (int)($r['headers']['retry-after'] ?? 0)));
	    if (!$again || $try >= self::TRIES || $this->timeout - (microtime(true) - $this->start) <= $wait + 1)
		break;
	    sleep($wait);
	}
	if ($r['error'] !== null)
	    throw new \RuntimeException($r['tooLarge'] ? 'the answer is larger than ' . (self::MAX_ANSWER >> 20) . ' MB' : "no answer from Stripe: {$r['error']}"
		. ($method === 'GET' ? '' : ' (Stripe may have done it: check before running it again)'));
	if ($r['status'] >= 400 || !is_array($r['data']))
	    throw new \RuntimeException(self::errorText($r));
	return $r['data'];
    }

    //Stripe's error as one line: its message (code, decline code; parameter)
    protected static function errorText(array $r) {
	$e = is_array($r['data']) ? (array)($r['data']['error'] ?? []) : [];
	$codes = array_unique(array_filter([ (string)($e['code'] ?? ''), (string)($e['decline_code'] ?? '') ], fn($c) => $c !== ''));
	$about = implode(', ', $codes) . (!empty($e['param']) ? ($codes ? '; ' : '') . "parameter {$e['param']}" : '');
	$message = trim((string)($e['message'] ?? ''));
	if ($message === '')
	    $message = [ 401 => 'the key is refused', 403 => 'the key does not have the permission', 404 => 'not found', 429 => 'too many requests' ][$r['status']] ?? ($r['data'] === null ? 'the answer is not JSON' : '');
	return mb_substr("HTTP status {$r['status']}" . ($message !== '' ? ": {$message}" : '') . ($about !== '' ? " ({$about})" : ''), 0, 1000);
    }

    //the items of a list (or a search: its `query` given), at most $max: [ items, truncated ]
    public function all($path, array $params, $max) {
	$max = max(1, (int)$max);
	$items = [];
	while (true) {
	    $d = $this->get($path, [ 'limit' => min(self::PAGE, $max - count($items)) ] + $params);
	    $page = array_values((array)($d['data'] ?? []));
	    array_push($items, ...$page);
	    $more = !empty($d['has_more']) && $page;
	    if (!$more || count($items) >= $max)
		return [ array_slice($items, 0, $max), (bool)$more ];
	    if (isset($params['query']))
		$params['page'] = (string)($d['next_page'] ?? '');
	    else
		$params['starting_after'] = (string)(end($page)['id'] ?? '');
	}
    }

    //the form body: null left out, '' kept (it empties a field), booleans as true / false
    public static function form(array $params) {
	$text = function($v) use (&$text) {
	    if (is_array($v))
		return array_map($text, array_filter($v, fn($x) => $x !== null));
	    return is_bool($v) ? ($v ? 'true' : 'false') : $v;
	};
	return http_build_query($text($params), '', '&', PHP_QUERY_RFC3986);
    }

    // ------------------------------------------------------------------------------------
    //amounts

    public static function decimals($currency) {
	$c = strtolower((string)$currency);
	return in_array($c, self::ZERO_DECIMAL, true) ? 0 : (in_array($c, self::THREE_DECIMAL, true) ? 3 : 2);
    }

    public static function minor($amount, $currency, $label = 'Amount') {
	$t = str_replace(',', '.', trim((string)$amount));
	if (!preg_match('/^(\d{1,12})(?:\.(\d+))?$/', $t, $m))
	    throw new \RuntimeException("{$label}: not an amount: `" . mb_substr($t, 0, 40) . '`');
	$n = self::decimals($currency);
	$fraction = rtrim($m[2] ?? '', '0');
	if (strlen($fraction) > $n)
	    throw new \RuntimeException("{$label}: " . strtoupper((string)$currency) . ($n ? " has {$n} decimals" : ' has no decimals') . ": `{$t}`");
	return (int)($m[1] . str_pad($fraction, $n, '0'));
    }

    public static function shown($minor, $currency) {
	$n = self::decimals($currency);
	return number_format((int)$minor / 10 ** $n, $n, '.', '') . ' ' . strtoupper((string)$currency);
    }

    // ------------------------------------------------------------------------------------
    //webhooks

    //why the signature is not good; '' when it is
    public static function verify($raw, $header, $secret, $now = null) {
	if ((string)$secret === '')
	    return 'no signing secret';
	$time = '';
	$signatures = [];
	foreach(explode(',', (string)$header) as $part) {
	    [ $k, $v ] = array_pad(explode('=', trim($part), 2), 2, '');
	    if ($k === 't')
		$time = $v;
	    elseif ($k === 'v1')
		$signatures[] = $v;
	}
	if (!ctype_digit($time) || !$signatures)
	    return 'no signature';
	$expected = hash_hmac('sha256', "{$time}.{$raw}", (string)$secret);
	if (!array_filter($signatures, fn($s) => hash_equals($expected, $s)))
	    return 'the signature does not match the signing secret';
	return abs(($now ?? time()) - (int)$time) > self::TOLERANCE ? 'the signature is too old' : '';
    }
}
