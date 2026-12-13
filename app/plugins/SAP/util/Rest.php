<?php

/*
    one request of the SAP plugin's clients (util\Cpi; later SAP Business One, S/4HANA OData), through the core's util\Http: https and the public-address guard (private
    network addresses too when the account allows them), the time left of the step, the largest answer. Rest::send($method, $url, $o, $deadline): Http's answer + `data` (the body
    as JSON, null when it is not); no answer (a network error, too large, a refused address or certificate) is a \RuntimeException whose text never holds the request's
    headers (the secrets).
    Tokens (OAuth client credentials) are kept in the process (token()), never saved: the daemon reuses them until shortly before they expire (SKEW seconds)
    Rest::$testing: the check suite's local server (http://127.0.0.1): no https, no address guard
*/

namespace plugins\SAP\util;

class Rest {
    const MAX_ANSWER = 50 * 1024 * 1024;
    //a token is fetched again this many seconds before it expires
    const SKEW = 120;

    public static $testing = false;

    //key => [ token, expires (unix time) ]
    private static $tokens = [];

    //seconds left until $deadline (a microtime), at least 1; none left: an error
    public static function left($deadline) {
	$left = (int)floor($deadline - microtime(true));
	if ($left < 1)
	    throw new \RuntimeException('the step\'s timeout passed');
	return $left;
    }

    //$o: util\Http's options (headers, body, json, form, clientCert, clientKey, caCerts, sink, ...) + private (the account allows private network addresses)
    public static function send($method, $url, array $o, $deadline) {
	$o += [ 'maxBytes' => self::MAX_ANSWER ];
	$o['timeout'] = self::left($deadline);
	$o['https'] = !self::$testing;
	$o['public'] = !self::$testing;
	$r = \util\Http::request($method, $url, $o);
	if ($r['error'] !== null)
	    throw new \RuntimeException($r['tooLarge'] ? 'the answer is larger than ' . (((int)$o['maxBytes']) >> 20) . ' MB' : 'no answer from ' . \util\Http::shown($url) . ': ' . $r['error']);
	$r['data'] = $r['body'] !== '' ? json_decode((string)$r['body'], true) : null;
	return $r;
    }

    //a token of $key that is not about to expire, else $login() => [ token, expires (unix time) ]; $fresh: always a new one
    public static function token($key, \Closure $login, $fresh = false) {
	if (!$fresh && isset(self::$tokens[$key]) && self::$tokens[$key][1] > time() + self::SKEW)
	    return self::$tokens[$key];
	[ $token, $expires ] = $login();
	self::$tokens[$key] = [ (string)$token, (int)$expires ];
	return self::$tokens[$key];
    }

    public static function forget($key = null) {
	if ($key === null)
	    self::$tokens = [];
	else
	    unset(self::$tokens[$key]);
    }

    //the cookies an answer sets, as one Cookie header value (name=value; ...)
    public static function cookies(array $r) {
	$out = [];
	foreach((array)($r['headerList'] ?? []) as [ $name, $value ]) {
	    if (strcasecmp((string)$name, 'set-cookie') === 0) {
		$pair = trim(explode(';', (string)$value, 2)[0]);
		if ($pair !== '' && str_contains($pair, '='))
		    $out[strtolower(explode('=', $pair, 2)[0])] = $pair;
	    }
	}
	return implode('; ', $out);
    }

    //seconds to wait of a Retry-After header (seconds or an HTTP date); $default when missing
    public static function retryAfter(array $r, $default = 2) {
	$v = trim((string)($r['headers']['retry-after'] ?? ''));
	if ($v === '')
	    return $default;
	if (ctype_digit($v))
	    return (int)$v;
	$t = strtotime($v);
	return $t === false ? $default : max(0, $t - time());
    }

    //a query string of $params (values already text; empty ones dropped)
    public static function query(array $params) {
	$params = array_filter($params, fn($v) => $v !== null && $v !== '');
	return $params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '';
    }

    //text of an answer for an error, cut ($max characters), without markup
    public static function excerpt($body, $max = 300) {
	$t = trim(preg_replace('/\s+/', ' ', strip_tags((string)$body)));
	return mb_strlen($t) > $max ? mb_substr($t, 0, $max) . '…' : $t;
    }
}
