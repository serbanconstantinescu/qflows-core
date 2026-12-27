<?php

/*
    a local HTTP server for the check suite (CheckCommand::suiteHttp: util\Http and the HTTP steps), run by PHP's built-in server:
    php -S 127.0.0.1:<port> HttpTestServer.php
	/echo                   JSON: { method, headers (lower-case names), body, query }
	/redirect?status=&to=   that status with Location: to (default 302, /echo)
	/loop                   302 to itself
	/bytes?n=               n bytes (x), text/plain
	/status?code=           that status, a JSON error { error: { message } }
	/file                   a small CSV with Content-Disposition: attachment; filename="report.csv"
	/items?n=&size=         CLD: 2026-12-26T23:00:00+02:00: a list of n items ({ id }) in pages, as `as` says: link (Link header, relative), next ({ data, paging: { next } }; `host`: at another host),
	                        token ({ data, next_cursor, has_more }: cursor=, or in a JSON body variables.after), page (page=, from 1; 404=1: past the end), offset (offset=)
	                        fail=<n>: that page answers 500; busy=<file>: 429 the first time (the file is made); a request needs key=k when `need` is given
	/oauth/token            CLD: 2026-12-27T17:00:00+02:00: an OAuth provider's token endpoint; the code / refresh token `revoked`, `busy`, `unticked` fail so
	/page                   a small HTML page (the Read a web page step)
*/

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
switch($path) {
    case '/echo':
	$headers = [];
	foreach(getallheaders() as $n => $v)
	    $headers[strtolower($n)] = $v;
	header('Content-Type: application/json');
	header('X-Check: one');
	header('X-Check: two', false);
	//raw_query: the query string as sent ($_GET keeps one value per name)
	echo json_encode([ 'method' => $_SERVER['REQUEST_METHOD'], 'headers' => $headers, 'body' => file_get_contents('php://input'), 'query' => $_GET,
	    'raw_query' => $_SERVER['QUERY_STRING'] ?? '' ], JSON_UNESCAPED_SLASHES);
	break;
    case '/redirect':
	http_response_code((int)($_GET['status'] ?? 302));
	header('Location: ' . ($_GET['to'] ?? '/echo'));
	echo 'moved';
	break;
    case '/loop':
	http_response_code(302);
	header('Location: /loop');
	break;
    //the token endpoint of an OAuth provider: the access token says the client and the grant
    case '/oauth/token':
	header('Content-Type: application/json');
	$p = $_POST;
	$grant = $p['code'] ?? $p['refresh_token'] ?? '';
	if ($grant === 'revoked') {
	    http_response_code(400);
	    echo json_encode([ 'error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.' ]);
	    break;
	}
	if ($grant === 'busy') {
	    http_response_code(503);
	    echo json_encode([ 'error' => 'temporarily_unavailable' ]);
	    break;
	}
	$claims = rtrim(strtr(base64_encode(json_encode([ 'email' => 'Ana@example.com' ])), '+/', '-_'), '=');
	echo json_encode([ 'access_token' => "{$p['client_id']}/{$p['client_secret']}/{$grant}", 'refresh_token' => 'again', 'expires_in' => 3600, 'id_token' => "x.{$claims}.x",
	    'scope' => $grant === 'unticked' ? 'openid' : 'openid files' ]);
	break;
    case '/bytes':
	header('Content-Type: text/plain');
	echo str_repeat('x', (int)($_GET['n'] ?? 10));
	break;
    case '/status':
	http_response_code((int)($_GET['code'] ?? 500));
	header('Content-Type: application/json');
	echo json_encode([ 'error' => [ 'message' => 'check error' ] ]);
	break;
    case '/file':
	header('Content-Type: text/csv');
	header('Content-Disposition: attachment; filename="report.csv"');
	echo "a,b\n1,2\n";
	break;
    //a small HTML page (the Read a web page step)
    case '/page':
	header('Content-Type: text/html; charset=utf-8');
	echo '<!doctype html><html><head><title>Check &amp; page</title><style>p { color: red }</style></head><body><h1>Hello</h1><p>First <b>line</b></p><script>x()</script></body></html>';
	break;
    case '/items':
	$g = $_GET;
	$body = json_decode(file_get_contents('php://input'), true);
	$size = (int)($g['size'] ?? 2);
	$as = $g['as'] ?? 'page';
	$from = match($as) { 'page' => ((int)($g['page'] ?? 1) - 1) * $size, 'offset' => (int)($g['offset'] ?? 0), 'token' => (int)substr((string)($g['cursor'] ?? $body['variables']['after'] ?? 'c0'), 1), default => (int)($g['from'] ?? 0) };
	$no = intdiv($from, $size) + 1;
	$n = (int)($g['n'] ?? 5);
	header('Content-Type: application/json');
	if (isset($g['need']) && substr_count($_SERVER['QUERY_STRING'], 'key=k') !== 1) {
	    http_response_code(401);
	    echo '{"error":"no key"}';
	    break;
	}
	if (isset($g['busy']) && !is_file($g['busy'])) {
	    touch($g['busy']);
	    http_response_code(429);
	    header('Retry-After: 1');
	    echo '{}';
	    break;
	}
	if ((int)($g['fail'] ?? 0) === $no || (isset($g['404']) && $from >= $n)) {
	    http_response_code(isset($g['404']) ? 404 : 500);
	    echo '{"error":"check"}';
	    break;
	}
	$items = [];
	for ($i = $from; $i < min($n, $from + $size); $i++)
	    $items[] = [ 'id' => $i + 1 ];
	$more = $from + $size < $n;
	unset($g['key']);
	$next = '/items?' . http_build_query([ 'from' => $from + $size ] + $g);
	if ($as === 'link') {
	    if ($more)
		header("Link: </items?from=0>; rel=\"first\", <{$next}>; title=\"a, b\"; rel=\"next last\"");
	    echo json_encode($items);
	} elseif ($as === 'next')
	    echo json_encode([ 'data' => $items, 'paging' => [ '@odata.next' => $more ? (isset($g['host']) ? "http://{$g['host']}" : "https://{$_SERVER['HTTP_HOST']}") . $next : null ] ]);
	elseif ($as === 'token')
	    echo json_encode([ 'data' => $items, 'next_cursor' => isset($g['same']) ? 'c0' : 'c' . ($from + $size), 'has_more' => $more, 'empty' => $body['empty'] ?? null ]);
	else
	    echo json_encode($as === 'page' ? [ 'data' => $items, 'total' => $n ] : $items);
	break;
    default:
	http_response_code(404);
	echo 'not found';
}
