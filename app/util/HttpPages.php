<?php

/*
    CLD: 2026-12-26T23:00:00+02:00: all the pages of a list read with one HTTP Request step (models\node\NodeAppHttp): where the next page is, when the list ends, the items joined.

    $r = HttpPages::read([ 'mode' => 'token', 'next' => 'paging.next', 'param' => 'after', 'items' => 'results', 'url' => $url, ... ], fn($url, $body) => NodeAppHttp::request(...));

    Options:
	mode        link: the Link header (rel="next"); next: the next page's address in the answer; token: a cursor in the answer, sent as a parameter;
	            page: a page number; offset: how many items were read
	next        where the address / cursor is in the answer (a path: paging.next.link; a name that has dots is found too: @odata.nextLink)
	param       the parameter of the cursor / number; inBody: a field of the body (JSON: a path; form), else in the query
	first       the first number (default 1; offset 0)
	items       where the list is in the answer ('': the answer is the list); more: a field telling whether more pages follow ('': none)
	max         the most pages read; whole: the result is each page's answer, not the items joined
	url, query (pairs), auth (the credential's parameters: name => value, sent with every page), json (the body's text) or form (name => value) or body

    The answer: that of the last page, with body = the items (or the pages), time_ms of all, pages (how many were read), truncated (stopped by max).
    A page that fails: ok false, error `page <n>: ...`, body = what was read before (the first one: its own body)
*/

namespace util;

class HttpPages {
    const MODES = [ 'none' => 'Off: one request', 'link' => 'Link header (rel="next")', 'next' => 'Next address in the answer', 'token' => 'Cursor in the answer', 'page' => 'Page number', 'offset' => 'Offset' ];
    const MAX_PAGES = 1000;
    //all the pages: kept in one variable (WfExecution::VALUE_MAX), read by one step
    const MAX_BYTES = 14 * 1024 * 1024;
    const MAX_SECONDS = 600;
    //too many requests (429): asked again after Retry-After, when it is short
    const BUSY_TRIES = 3;
    const BUSY_WAIT = 30;

    //$request($url, $body): one request, answered as NodeAppHttp::request
    public static function read(array $o, \Closure $request) {
	$mode = (string)$o['mode'];
	$counted = in_array($mode, [ 'page', 'offset' ], true);
	$whole = !empty($o['whole']);
	$itemsPath = trim((string)($o['items'] ?? ''));
	$max = max(1, min(self::MAX_PAGES, (int)($o['max'] ?? 100)));
	$start = microtime(true);
	$all = [];
	$pages = $bytes = $ms = 0;
	$truncated = false;
	$seen = [];
	$last = null;

	//the first page: a number is sent from the start, a cursor is not known yet
	$at = $counted ? (int)($o['first'] ?? ($mode === 'page' ? 1 : 0)) : null;
	$address = null;
	while (true) {
	    [ $url, $body ] = $address !== null ? [ self::withoutQuery($address, array_keys($o['auth'] ?? [])), self::bodyOf($o, null) ] : self::requestOf($o, $at);
	    if ($address !== null)
		$url = \models\node\NodeAppHttp::withQuery($url, [], $o['auth'] ?? []);
	    for ($try = 1; ; $try++) {
		$r = $request($url, $body);
		$ms += $r['time_ms'];
		$wait = $r['headers']['retry-after'] ?? 2;
		if ($r['status'] !== 429 || $try >= self::BUSY_TRIES || !is_numeric($wait) || $wait > self::BUSY_WAIT)
		    break;
		sleep(max(1, (int)$wait));
	    }
	    $no = $pages + 1;
	    $fail = function($why) use (&$r, &$all, &$pages, &$ms, $no) {
		$body = $pages ? $all : $r['body'];
		return [ 'ok' => false, 'body' => $body, 'error' => "page {$no}: {$why}", 'time_ms' => $ms, 'pages' => $pages, 'truncated' => false ] + $r;
	    };

	    //past the last page some services answer 404
	    if ($counted && $pages && $r['status'] === 404) {
		$r = $last;
		break;
	    }
	    if (!$r['ok'])
		return $fail($r['error']);
	    if (!is_array($r['body']))
		return $fail('the answer is not JSON');

	    $items = [];
	    if (!$whole || $counted) {
		[ $found, $items ] = $itemsPath === '' ? [ true, $r['body'] ] : self::valueAt($r['body'], $itemsPath);
		if ($found && $items === null)
		    $items = [];
		if (!$found || !is_array($items) || !array_is_list($items)) {
		    $lists = array_keys(array_filter($r['body'], fn($v) => is_array($v) && $v && array_is_list($v)));
		    return $fail(($itemsPath === '' ? 'the answer is not a list: say in Items which field holds it' : "the answer has no list at `{$itemsPath}`") . ($lists ? ' (lists in it: ' . implode(', ', array_slice($lists, 0, 5)) . ')' : ''));
		}
		//the parameter not known to the service: the first page for ever
		$hash = $items ? md5(serialize($items)) : null;
		if ($counted && $hash !== null && $hash === ($last['hash'] ?? null))
		    return $fail('the same items as the page before: check the parameter\'s name, or set More pages');
	    }
	    $bytes += strlen(JSON::encode($whole ? $r['body'] : $items));
	    if ($bytes > self::MAX_BYTES)
		return $fail('the pages together are larger than ' . (self::MAX_BYTES >> 20) . ' MB: read fewer');
	    if ($whole)
		$all[] = $r['body'];
	    else
		array_push($all, ...$items);
	    $pages++;
	    $last = $r + [ 'hash' => $hash ?? null ];

	    //the next page; none: the end
	    if (trim((string)($o['more'] ?? '')) !== '' && !self::isMore(self::valueAt($r['body'], trim((string)$o['more']))[1]))
		break;
	    if ($counted) {
		if (!$items)
		    break;
		$at += $mode === 'page' ? 1 : count($items);
	    } else {
		$next = $mode === 'link' ? self::linkNext($r['headers']['link'] ?? null) : self::valueAt($r['body'], trim((string)($o['next'] ?? '')))[1];
		if (!self::isMore($next))
		    break;
		if (!is_scalar($next) || $next === true)
		    return $fail('the next page is not a text or a number');
		$next = (string)$next;
		if (isset($seen[$next]))
		    return $fail('the service gave the same next page twice');
		$seen[$next] = true;
		if ($mode === 'token')
		    $at = $next;
		else {
		    $address = self::nextAddress((string)$o['url'], $url, $next);
		    if ($address === null)
			return $fail('the next page is at another host: not followed');
		}
	    }
	    if ($pages >= $max) {
		$truncated = true;
		break;
	    }
	    if (microtime(true) - $start > self::MAX_SECONDS)
		return $fail('reading the pages took more than ' . (self::MAX_SECONDS / 60) . ' minutes');
	}
	unset($r['hash']);
	return [ 'body' => $all, 'time_ms' => $ms, 'pages' => $pages, 'truncated' => $truncated ] + $r;
    }

    //[ url, body ] of the page at $at (a cursor or a number; null: the first page of a cursor, without it)
    private static function requestOf(array $o, $at) {
	$inBody = !empty($o['inBody']);
	$override = $o['auth'] ?? [];
	$url = (string)$o['url'];
	if ($at !== null && !$inBody) {
	    $override = [ (string)$o['param'] => $at ] + $override;
	    $url = self::withoutQuery($url, [ (string)$o['param'] ]);
	}
	return [ \models\node\NodeAppHttp::withQuery($url, $o['query'] ?? [], $override), self::bodyOf($o, $inBody ? $at : null) ];
    }

    //the body of a page: with $at in the field `param`, unless null
    private static function bodyOf(array $o, $at) {
	if (isset($o['form']))
	    return http_build_query(($at !== null ? [ (string)$o['param'] => $at ] : []) + $o['form'], '', '&');
	if ($at === null || !isset($o['json']))
	    return $o['json'] ?? $o['body'] ?? null;
	//objects stay objects ({} is not [])
	$root = json_decode((string)$o['json']);
	if (!is_object($root))
	    throw new \ErrorException('HTTP Request: the content must be a JSON object to hold the page\'s field');
	$ref = &$root;
	foreach(explode('.', (string)$o['param']) as $key) {
	    if (is_array($ref))
		$ref = &$ref[$key];
	    else {
		if (!is_object($ref))
		    $ref = new \stdClass();
		$ref = &$ref->{$key};
	    }
	}
	$ref = $at;
	unset($ref);
	return json_encode($root, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    //whether a value of the answer says there is a next page
    private static function isMore($v) {
	return !in_array($v, [ null, false, 0, '', '0', 'false', [] ], true);
    }

    //[ found, value ] at $path of $data: names separated by dots, a name with dots of its own found first (@odata.nextLink)
    public static function valueAt($data, $path) {
	if (!is_array($data))
	    return [ false, null ];
	if (array_key_exists($path, $data))
	    return [ true, $data[$path] ];
	for ($p = strrpos($path, '.'); $p; $p = strrpos(substr($path, 0, $p), '.')) {
	    $name = substr($path, 0, $p);
	    if (array_key_exists($name, $data) && ($r = self::valueAt($data[$name], substr($path, $p + 1)))[0])
		return $r;
	}
	return [ false, null ];
    }

    //the address of rel="next" in the Link header(s); null: none
    public static function linkNext($header) {
	preg_match_all('/<([^>]*)>((?:\s*;\s*[^\s=;,]+\s*(?:=\s*(?:"[^"]*"|[^\s",;]*))?)*)/', implode(', ', (array)$header), $links, PREG_SET_ORDER);
	foreach($links as [ , $url, $params ])
	    if (preg_match('/;\s*rel\s*=\s*(?:"([^"]*)"|([^\s",;]+))/i', $params, $m) && in_array('next', preg_split('/\s+/', strtolower($m[1] !== '' ? $m[1] : ($m[2] ?? ''))), true))
		return $url;
	return null;
    }

    //the next page's address $next (absolute, or relative to $current) at the scheme, host and port of $first (behind a proxy a service may give http://); null: another host,
    //which must not get the credential
    public static function nextAddress($first, $current, $next) {
	$url = Http::resolveUrl($current, $next);
	$host = fn($u) => strtolower((string)parse_url((string)$u, PHP_URL_HOST));
	if ($url === null || $host($url) === '' || $host($url) !== $host($first))
	    return null;
	$origin = fn($u) => preg_match('~^[a-z]+://[^/?#]+~i', $u, $m) ? $m[0] : '';
	return $origin($first) . substr($url, strlen($origin($url)));
    }

    //$url without the parameters $names of its query
    public static function withoutQuery($url, array $names) {
	$url = preg_replace('/#.*$/s', '', (string)$url);
	[ $base, $query ] = explode('?', $url, 2) + [ 1 => '' ];
	$names = array_map('strval', $names);
	$kept = array_filter(explode('&', $query), fn($p) => $p !== '' && !in_array(urldecode(explode('=', $p, 2)[0]), $names, true));
	return $base . ($kept ? '?' . implode('&', $kept) : '');
    }
}
