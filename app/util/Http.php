<?php

/*
    the HTTP requests of the app (curl), one place for what each caller repeated: the protocols, timeouts, the User-Agent,
    the largest answer kept, the answer streamed to a file, an upload from a stream, redirects, the response headers, a public-address guard (no request to this machine
    or its network: each address the host resolves to is checked, the one checked is the one connected to, for each redirect too).

    $r = \util\Http::request('POST', 'https://host/api', [ 'headers' => [ 'Authorization' => 'Bearer ...' ], 'json' => [ ... ], 'timeout' => 30 ]);
    if ($r['error'] !== null) ...          //no answer: a curl error, too large, refused by the guard
    elseif ($r['status'] >= 400) ...       //an answer with an error status
    $data = json_decode($r['body'], true);

    Options:
	headers         [ name => value ] or [ "Name: value" ] (CR / LF in values replaced by spaces); a User-Agent is added unless one is given
	body            the request body (text), or
	json            a value sent as JSON (util\JSON::encode, slashes and Unicode unescaped; Content-Type: application/json unless one is given), or
	form            [ name => value ] sent urlencoded (Content-Type unless one is given), or
	upload          [ stream, size ]: the body read from a stream (not kept in memory)
	timeout         seconds for the whole request, redirects included (default 30); connectTimeout (default the smaller of 10 and timeout)
	maxBytes        the largest answer kept (default MAX_BYTES); larger: error, tooLarge
	sink            a stream the answer is written to (body then ''; size counts it)
	redirects       how many redirects are followed (default 0); 303 (and 301 / 302 of a POST) continue as GET without a body; Authorization / Cookie dropped for another host
	https           https:// only (redirects too)
	public          the public-address guard
	private         with `public`: addresses of a private network (10/8, 172.16/12, 192.168/16, 100.64/10, fc00::/7) are accepted too; never this machine (its own
	                addresses, loopback), link-local or reserved ones on-premises servers, e.g. a GravityZone console: the account's allow_private_addresses)
	allow           with `public`: hosts and networks accepted though not public, this machine too (isAllowed's entries; aiGuard())
	insecure        the server's TLS certificate is not checked (a self-signed one)
	auth            [ 'ntlm' | 'basic', user, password ]: curl signs in (NTLM: its challenge / response, e.g. Windows Remote Management); not sent to another host after a redirect
	clientCert      a client certificate (PEM, its chain may follow) with clientKey (its PEM private key, unencrypted): TLS client authentication (mTLS), from memory
	caCerts         PEM certificates also trusted for the server's certificate (the system's CAs stay trusted): a private or corporate CA

	compressed      accept gzip / deflate / br (decoded)

    The answer: ok (no error, status 1..399), status, reason (the status line's text after the code; , error (null when there is an answer), tooLarge, headers [ lower-case name => value ] (the last of a repeated one),
    headerList [ [ name, value ] ] (all, in order), body, size, contentType (as sent), mime (lower case, no parameters), url (the last address, after redirects), time_ms
*/

namespace util;

class Http {
    const USER_AGENT = 'qflows-Workflow';
    const MAX_BYTES = 5 * 1024 * 1024;
    const REDIRECT_STATUSES = [ 301, 302, 303, 307, 308 ];

    public static function request($method, $url, array $o = []) {
	$method = strtoupper((string)$method);
	$url = (string)$url;
	$timeout = max(1, (int)($o['timeout'] ?? 30));
	$connectTimeout = max(1, min($timeout, (int)($o['connectTimeout'] ?? 10)));
	$maxBytes = (int)($o['maxBytes'] ?? self::MAX_BYTES);
	$https = !empty($o['https']);
	$redirects = max(0, (int)($o['redirects'] ?? 0));
	$sink = $o['sink'] ?? null;
	$upload = $o['upload'] ?? null;

	//headers and body
	$headers = self::headerLines((array)($o['headers'] ?? []));
	$body = isset($o['body']) ? (string)$o['body'] : null;
	if (array_key_exists('json', $o)) {
	    $body = JSON::encode($o['json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	    $headers = self::withDefault($headers, 'Content-Type', 'application/json');
	} elseif (isset($o['form'])) {
	    $body = http_build_query((array)$o['form'], '', '&');
	    $headers = self::withDefault($headers, 'Content-Type', 'application/x-www-form-urlencoded');
	}
	$headers = self::withDefault($headers, 'User-Agent', self::USER_AGENT);
	//no "Expect: 100-continue" wait before a body
	$headers = self::withDefault($headers, 'Expect', '');

	$r = [ 'ok' => false, 'status' => 0, 'reason' => '', 'error' => null, 'tooLarge' => false, 'headers' => [], 'headerList' => [], 'body' => '', 'size' => 0, 'contentType' => '', 'mime' => '', 'url' => $url, 'time_ms' => 0 ];
	//CLD: 2026-11-11T23:00:00+02:00: TLS client authentication and extra trusted CAs (the SAP plugin's Cloud Integration credentials: service keys with a certificate)
	$tls = self::tlsOptions($o);
	if (is_string($tls)) {
	    $r['error'] = $tls;
	    return $r;
	}
	try {
	    return self::requestHops($method, $url, $o, $r, $tls, $timeout, $connectTimeout, $maxBytes, $https, $redirects, $sink, $upload, $headers, $body);
	} finally {
	    if (!empty($tls['caFile']))
		@unlink($tls['caFile']);
	}
    }

    //the TLS options of request(): [ cert, key, caFile (a temporary file: the system's CAs + caCerts) ], or the error (text)
    protected static function tlsOptions(array $o) {
	$tls = [];
	if (trim((string)($o['clientCert'] ?? '')) !== '') {
	    if (trim((string)($o['clientKey'] ?? '')) === '')
		return 'a client certificate without its private key';
	    if (!defined('CURLOPT_SSLCERT_BLOB'))
		return 'client certificates need curl 7.71 or later';
	    $tls['cert'] = (string)$o['clientCert'];
	    $tls['key'] = (string)$o['clientKey'];
	}
	$cas = Certificate::certificates((string)($o['caCerts'] ?? ''));
	foreach($cas as $pem) {
	    if (@openssl_x509_read($pem) === false) {
		Certificate::opensslError();
		return 'a trusted CA certificate is not a valid certificate';
	    }
	}
	if (trim((string)($o['caCerts'] ?? '')) !== '' && !$cas)
	    return 'the trusted CA certificates hold no PEM certificate';
	if ($cas) {
	    $system = Certificate::systemCaFile();
	    $tls['caFile'] = Certificate::tempFile(array_merge($system ? [ (string)file_get_contents($system) ] : [], $cas));
	}
	return $tls;
    }

    protected static function requestHops($method, $url, array $o, array $r, array $tls, $timeout, $connectTimeout, $maxBytes, $https, $redirects, $sink, $upload, array $headers, $body) {
	$start = microtime(true);
	for ($hop = 0; ; $hop++) {
	    $left = $timeout * 1000 - (int)((microtime(true) - $start) * 1000);
	    if ($left <= 0) {
		$r['error'] = "the request took more than {$timeout} s";
		break;
	    }
	    $follow = $hop < $redirects && $upload === null;
	    //private, insecure
	    $answer = self::once($method, $r['url'], $headers, $body, $upload, $sink, $maxBytes, $https, !empty($o['public']) ? (!empty($o['private']) ? 'private' : 'public') : false,
		!empty($o['compressed']), $left, $connectTimeout, $follow, !empty($o['insecure']),
		//auth, for the first host only
		isset($o['auth']) && $hop > 0 && parse_url($r['url'], PHP_URL_HOST) !== parse_url($url, PHP_URL_HOST) ? null : ($o['auth'] ?? null),
		//the client certificate, for the first host only
		$hop > 0 && parse_url($r['url'], PHP_URL_HOST) !== parse_url($url, PHP_URL_HOST) ? [ 'caFile' => $tls['caFile'] ?? null ] : $tls,
		isset($o['allow']) ? (array)$o['allow'] : null);
	    $location = $answer['headers']['location'] ?? null;
	    $r = array_merge($r, $answer);
	    if ($answer['error'] !== null || $location === null || !in_array($answer['status'], self::REDIRECT_STATUSES, true) || !$follow)
		break;

	    //the next address; the method (and body) as browsers and curl change them
	    $next = self::resolveUrl($r['url'], $location);
	    if ($next === null) {
		$r['error'] = 'a redirect to an address that is not http:// or https://';
		break;
	    }
	    if ($answer['status'] === 303 || (in_array($answer['status'], [ 301, 302 ], true) && $method === 'POST')) {
		if ($method !== 'HEAD')
		    $method = 'GET';
		$body = null;
		$headers = array_values(array_filter($headers, fn($l) => !preg_match('/^content-(type|length):/i', $l)));
	    }
	    if (strtolower((string)parse_url($next, PHP_URL_HOST)) !== strtolower((string)parse_url($r['url'], PHP_URL_HOST)))
		$headers = array_values(array_filter($headers, fn($l) => !preg_match('/^(authorization|cookie):/i', $l)));
	    $r['url'] = $next;
	}
	if ($redirects > 0 && $r['error'] === null && isset($r['headers']['location']) && in_array($r['status'], self::REDIRECT_STATUSES, true) && $upload === null)
	    $r['error'] = "more than {$redirects} redirects";
	$r['time_ms'] = (int)round((microtime(true) - $start) * 1000);
	$r['ok'] = $r['error'] === null && $r['status'] > 0 && $r['status'] < 400;
	return $r;
    }

    //GET (or POST) with a JSON answer: request()'s answer + data (the decoded JSON; null when it is not JSON)
    public static function json($method, $url, array $o = []) {
	$o['headers'] = self::withDefault(self::headerLines((array)($o['headers'] ?? [])), 'Accept', 'application/json');
	$r = self::request($method, $url, $o);
	$r['data'] = $r['body'] !== '' ? json_decode($r['body'], true) : null;
	return $r;
    }

    //"Name: value" lines of [ name => value ] or of lines as they are
    public static function headerLines(array $headers) {
	$lines = [];
	foreach($headers as $name => $value)
	    $lines[] = is_int($name) ? (string)$value : $name . ': ' . str_replace([ "\r", "\n" ], ' ', (string)$value);
	return $lines;
    }

    //the address without its query and fragment (for messages: a key in the query is not shown)
    public static function shown($url) {
	return preg_replace('/[?#].*$/', '', (string)$url);
    }

    //the addresses $host resolves to, when all are public: [ ips, null ]; else [ [], the reason ]
    //$private: addresses of a private network accepted too (util\Ip::isPrivateNetwork); $allow: what isAllowed() accepts, for a connection to $port, too
    public static function publicAddresses($host, $private = false, array $allow = [], $port = null) {
	$host = trim((string)$host, '[]');
	if ($host === '')
	    return [ [], 'no host' ];
	if (\util\Validator::rule('ip', $host))
	    $ips = [ $host ];
	else {
	    //IPv4 through the system's resolver (as curl: /etc/hosts too), IPv6 from DNS
	    $ips = array_merge(@gethostbynamel($host) ?: [], array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
	    if (!$ips)
		return [ [], "the host {$host} is not found" ];
	}
	foreach($ips as $ip) {
	    if (!Ip::isPublic($ip) && !($private && Ip::isPrivateNetwork($ip)) && !self::isAllowed($host, $ip, $port, $allow))
		return [ [], "the host {$host} is not " . ($private ? 'a public or private network address (this machine, link-local and reserved ones are refused)' : 'a public address') ];
	}
	return [ $ips, null ];
    }

    //CLD: 2027-01-02T20:00:00+02:00: whether $host (as the URL names it), resolved to $ip, is in the list $allow: a host name (whatever it resolves to), an IP address or a network (CIDR),
    //each for every port, or for one: name:port, 10.0.0.0/8:port, [IPv6]:port
    protected static function isAllowed($host, $ip, $port, array $allow) {
	foreach($allow as $entry) {
	    $name = strtolower(trim((string)$entry));
	    $only = null;
	    if (preg_match('~^\[([^\]]+)\](?::(\d+))?$~', $name, $m) || preg_match('~^([^:]+):(\d+)$~', $name, $m)) {
		$name = $m[1];
		$only = $m[2] ?? null;
	    }
	    if ($only !== null && (int)$only !== (int)$port)
		continue;
	    if ($name !== '' && ($name === strtolower((string)$host) || Ip::isIn($ip, $name)))
		return true;
	}
	return false;
    }

    //CLD: 2027-01-02T20:00:00+02:00: the options of the requests to the servers the accounts name for AI (the AI steps, the Assistant, embeddings, MCP servers, the tests of their credentials): public
    //addresses only, and those the installation allows (app.env AI_ALLOW_HOSTS). $installation: a server the installation itself names (the System AI, mcp.json): not checked
    public static function aiGuard($installation = false) {
	return $installation ? [] : [ 'public' => true, 'allow' => (array)\V::app()->config('ai.allow_hosts') ];
    }

    //the check suites' servers on this machine: [ host => its addresses ], not looked up and not checked
    public static $testing = [];

    //CLD: 2027-01-02T17:00:00+02:00: the addresses a server of account $aid is connected to (IMAP, FTP / SFTP, SQL, LDAP; $host: a name or an IP): all of them public, or of a private
    //network when the account allows those; never this machine. Connect to these, not to the name: DNS may answer otherwise the next time. \RuntimeException when refused
    public static function serverAddresses($host, $aid) {
	$host = trim((string)$host, " []");
	if (isset(self::$testing[$host]))
	    return self::$testing[$host];
	if (!\util\Validator::rule('hostname', $host) && !\util\Validator::rule('ip', $host))
	    throw new \RuntimeException('not a host name or IP address: `' . mb_substr($host, 0, 64) . '`');
	$account = $aid ? \V::app()->om->findById('Account', (string)$aid) : null;
	[ $ips, $why ] = self::publicAddresses($host, (bool)($account->allow_private_addresses ?? false));
	if (!$ips)
	    throw new \RuntimeException($why . ($account && empty($account->allow_private_addresses) ? ' (a server on a private network: the account must allow private network addresses)' : ''));
	return $ips;
    }

    // ------------------------------------------------------------------------------------

    //one exchange (no redirect followed): the answer's status, error, tooLarge, headers, headerList, body, size, contentType, mime; $follow: a redirect's body is not kept (it is followed)
    //$public: false, 'public' or 'private' (private network addresses accepted too); $insecure: the certificate not checked; $auth: [ ntlm | basic, user, password ] or null
    //$tls: [ cert, key (PEM: a client certificate), caFile (the CAs trusted) ]; $allow: with $public, what isAllowed() accepts too (the error names the setting)
    protected static function once($method, $url, array $headers, $body, $upload, $sink, $maxBytes, $https, $public, $compressed, $timeoutMs, $connectTimeout, $follow, $insecure = false, $auth = null, array $tls = [], ?array $allow = null) {
	$r = [ 'status' => 0, 'reason' => '', 'error' => null, 'tooLarge' => false, 'headers' => [], 'headerList' => [], 'body' => '', 'size' => 0, 'contentType' => '', 'mime' => '' ];
	$parts = parse_url($url);
	$scheme = strtolower((string)($parts['scheme'] ?? ''));
	if (!in_array($scheme, $https ? [ 'https' ] : [ 'http', 'https' ], true) || empty($parts['host'])) {
	    $r['error'] = $https ? 'not an https:// address' : 'not an http:// or https:// address';
	    return $r;
	}

	$opts = [
	    CURLOPT_HTTPHEADER => $headers,
	    CURLOPT_PROTOCOLS => $https ? CURLPROTO_HTTPS : CURLPROTO_HTTP | CURLPROTO_HTTPS,
	    CURLOPT_FOLLOWLOCATION => false,
	    CURLOPT_CONNECTTIMEOUT => $connectTimeout,
	    CURLOPT_TIMEOUT_MS => $timeoutMs,
	];
	if ($public) {
	    //the address checked is the one connected to (pinned: no second lookup)
	    $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
	    [ $ips, $why ] = self::publicAddresses($parts['host'], $public === 'private', $allow ?? [], $port);
	    if ($why !== null) {
		$r['error'] = $why . ($allow !== null && !str_ends_with($why, 'is not found') ? ' (the installation\'s administrator may allow it: AI_ALLOW_HOSTS in app.env)' : '');
		return $r;
	    }
	    $host = trim($parts['host'], '[]');
	    if (!\util\Validator::rule('ip', $host))
		$opts[CURLOPT_RESOLVE] = [ "{$host}:{$port}:" . (str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0]) ];
	}
	if ($compressed)
	    $opts[CURLOPT_ENCODING] = '';
	if ($insecure) {
	    $opts[CURLOPT_SSL_VERIFYPEER] = false;
	    $opts[CURLOPT_SSL_VERIFYHOST] = 0;
	}
	if (!empty($tls['cert'])) {
	    $opts[CURLOPT_SSLCERT_BLOB] = $tls['cert'];
	    $opts[CURLOPT_SSLCERTTYPE] = 'PEM';
	    $opts[CURLOPT_SSLKEY_BLOB] = $tls['key'];
	    $opts[CURLOPT_SSLKEYTYPE] = 'PEM';
	}
	if (!empty($tls['caFile']))
	    $opts[CURLOPT_CAINFO] = $tls['caFile'];
	//curl signs in
	if (is_array($auth) && count($auth) === 3) {
	    $opts[CURLOPT_HTTPAUTH] = $auth[0] === 'ntlm' ? CURLAUTH_NTLM : CURLAUTH_BASIC;
	    $opts[CURLOPT_USERPWD] = (string)$auth[1] . ':' . (string)$auth[2];
	}

	if ($method === 'GET')
	    $opts[CURLOPT_HTTPGET] = true;
	elseif ($method === 'HEAD')
	    $opts[CURLOPT_NOBODY] = true;
	else
	    $opts[CURLOPT_CUSTOMREQUEST] = $method;
	if ($upload !== null) {
	    [ $stream, $size ] = $upload;
	    $opts[CURLOPT_UPLOAD] = true;
	    $opts[CURLOPT_INFILESIZE_LARGE] = (int)$size;
	    $opts[CURLOPT_READFUNCTION] = fn($ch, $fd, $length) => (string)fread($stream, $length);
	    if ($method !== 'PUT')
		$opts[CURLOPT_CUSTOMREQUEST] = $method;
	} elseif ($body !== null)
	    $opts[CURLOPT_POSTFIELDS] = $body;

	//the headers of the answer; the body of a redirect followed is not kept
	$redirect = false;
	$opts[CURLOPT_HEADERFUNCTION] = function($ch, $line) use (&$r) {
	    if (preg_match('~^HTTP/\S+\s+(\d+)(?:[ \t]+([^\r\n]*))?~', $line, $m)) {
		//a new answer (e.g. after 100 Continue): its headers only
		$r['status'] = (int)$m[1];
		//the reason phrase (Proxmox VE puts its error messages there; none in HTTP/2)
		$r['reason'] = trim((string)($m[2] ?? ''));
		$r['headers'] = $r['headerList'] = [];
	    } elseif (($p = strpos($line, ':')) !== false) {
		$name = trim(substr($line, 0, $p));
		$value = trim(substr($line, $p + 1));
		$r['headerList'][] = [ $name, $value ];
		$r['headers'][strtolower($name)] = $value;
	    }
	    return strlen($line);
	};
	$opts[CURLOPT_WRITEFUNCTION] = function($ch, $chunk) use (&$r, &$redirect, $sink, $maxBytes, $follow) {
	    if ($redirect || ($follow && in_array($r['status'], self::REDIRECT_STATUSES, true) && isset($r['headers']['location']))) {
		$redirect = true;
		return strlen($chunk);
	    }
	    if ($r['size'] + strlen($chunk) > $maxBytes) {
		$r['tooLarge'] = true;
		return 0;
	    }
	    $r['size'] += strlen($chunk);
	    if ($sink !== null)
		return fwrite($sink, $chunk);
	    $r['body'] .= $chunk;
	    return strlen($chunk);
	};

	$ch = curl_init($url);
	curl_setopt_array($ch, $opts);
	$ok = curl_exec($ch);
	$r['status'] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$r['contentType'] = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
	$r['mime'] = strtolower(trim(explode(';', $r['contentType'])[0]));
	if ($r['tooLarge'])
	    $r['error'] = 'the answer is larger than ' . Format::bytes($maxBytes);
	elseif ($ok === false)
	    $r['error'] = curl_error($ch) ?: 'no answer';
	curl_close($ch);
	return $r;
    }

    //$location (absolute, or relative to $base) as an absolute http(s) address; null for another scheme
    public static function resolveUrl($base, $location) {
	$location = trim((string)$location);
	if (preg_match('~^([a-z][a-z0-9+.-]*):~i', $location, $m))
	    return in_array(strtolower($m[1]), [ 'http', 'https' ], true) ? $location : null;
	$b = parse_url($base);
	$origin = $b['scheme'] . '://' . (str_contains($b['host'], ':') && $b['host'][0] !== '[' ? '[' . $b['host'] . ']' : $b['host']) . (isset($b['port']) ? ':' . $b['port'] : '');
	if (str_starts_with($location, '//'))
	    return $b['scheme'] . ':' . $location;
	if (str_starts_with($location, '/'))
	    return $origin . $location;
	if (str_starts_with($location, '?'))
	    return $origin . ($b['path'] ?? '/') . $location;
	$dir = preg_replace('~/[^/]*$~', '/', $b['path'] ?? '/');
	return $origin . $dir . $location;
    }

    //$lines with "$name: $value" added unless a header of that name is there
    protected static function withDefault(array $lines, $name, $value) {
	foreach($lines as $l) {
	    if (stripos($l, $name . ':') === 0)
		return $lines;
	}
	$lines[] = $value === '' ? $name . ':' : $name . ': ' . $value;
	return $lines;
    }
}
