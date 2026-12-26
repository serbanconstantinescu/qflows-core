<?php

/*
    CLD: 2026-12-26T23:00:00+02:00: a curl command (from an API's documentation, or a browser's "Copy as cURL", bash or cmd) as the settings of the HTTP Request step
    (WorkflowController::curl). The command is only read: nothing is run, no file is opened.

    [ $config, $notes ] = Curl::parse("curl -H 'Accept: application/json' https://api.example.com/items?limit=5");
	$config     method, url, query, headers, bodyType, body, form, jsonRpc, timeout (when given), credential ('' when the command signs in by a header)
	$notes      what the step does otherwise than the command (texts, translated)
    \ErrorException when it is not a curl command, or the step cannot send it
*/

namespace util;

class Curl {
    const MAX_LENGTH = 262144;

    //options with a value, by what is done with them; the short ones by their long name
    const SHORT = [ 'X' => 'request', 'H' => 'header', 'd' => 'data', 'u' => 'user', 'A' => 'user-agent', 'e' => 'referer', 'b' => 'cookie', 'F' => 'form', 'm' => 'max-time', 'x' => 'proxy', 'T' => 'upload-file',
	'o' => 'output', 'w' => 'write-out', 'c' => 'cookie-jar', 'E' => 'cert', 'K' => 'config', 'r' => 'range', 'D' => 'dump-header', 'y' => 'speed-time', 'Y' => 'speed-limit', 'z' => 'time-cond', 'U' => 'proxy-user',
	'G' => 'get', 'I' => 'head', 'k' => 'insecure', 'L' => 'location' ];
    const USED = [ 'request', 'header', 'data', 'data-raw', 'data-ascii', 'data-binary', 'data-urlencode', 'json', 'user', 'user-agent', 'referer', 'cookie', 'form', 'form-string', 'max-time', 'url', 'url-query',
	'oauth2-bearer', 'range' ];
    //left out, with a note
    const REFUSED = [ 'proxy', 'proxy-user', 'upload-file', 'cert', 'key', 'cacert', 'capath', 'config', 'resolve', 'connect-to', 'unix-socket', 'aws-sigv4', 'time-cond' ];
    //left out: they do not change the request
    const IGNORED = [ 'output', 'write-out', 'cookie-jar', 'dump-header', 'speed-time', 'speed-limit', 'connect-timeout', 'retry', 'retry-delay', 'retry-max-time', 'max-redirs', 'limit-rate', 'stderr', 'trace',
	'trace-ascii', 'output-dir', 'keepalive-time', 'max-filesize', 'ciphers', 'tls-max', 'noproxy', 'interface', 'cert-type', 'key-type', 'pass', 'proto', 'proto-default', 'expect100-timeout' ];
    //flags that matter; the others are ignored
    const FLAGS_NOTED = [ 'insecure', 'digest', 'ntlm', 'negotiate', 'anyauth' ];
    //headers curl or the step make themselves, and those only a browser sends
    const DROPPED = '/^(host|content-length|accept-encoding|connection|priority|te|upgrade-insecure-requests|sec-.*|:.*)$/i';

    public static function parse($text) {
	$text = trim((string)$text);
	if (strlen($text) > self::MAX_LENGTH)
	    throw new \ErrorException(\V::t('The command is too long'));
	$args = self::words($text);
	//"$ curl", a path to it
	if (($args[0] ?? '') === '$')
	    array_shift($args);
	if (!preg_match('~^(.*[/\\\\])?curl(\.exe)?$~i', $args[0] ?? ''))
	    throw new \ErrorException(\V::t('Not a cURL command: it starts with curl'));
	array_shift($args);

	$notes = $urls = $headers = $data = $extra = $refused = [];
	$method = null;
	$get = $head = $multipart = $json = false;
	$config = [];
	$addHeader = function($name, $value) use (&$headers) { $headers[strtolower($name)] = [ $name, $value ]; };
	while ($args) {
	    $a = array_shift($args);
	    if ($a === '' || $a[0] !== '-' || $a === '-') {
		$urls[] = $a;
		continue;
	    }
	    if ($a === '--')
		continue;
	    //-sSL, -XPOST, -uuser:password: letters, the first one with a value takes the rest
	    $options = [];
	    if ($a[1] !== '-') {
		for ($i = 1; $i < strlen($a); $i++) {
		    $name = self::SHORT[$a[$i]] ?? '';
		    if (!self::takesValue($name)) {
			$options[] = [ $name, null ];
			continue;
		    }
		    $rest = substr($a, $i + 1);
		    $options[] = [ $name, $rest !== '' ? $rest : (string)array_shift($args) ];
		    break;
		}
	    } else {
		$name = substr($a, 2);
		$options[] = [ $name, self::takesValue($name) ? (string)array_shift($args) : null ];
	    }

	    foreach($options as [ $name, $value ]) {
		switch($name) {
		    case 'request': $method = strtoupper($value); break;
		    case 'get': $get = true; break;
		    case 'head': $head = true; break;
		    case 'url': $urls[] = $value; break;
		    case 'user-agent': $addHeader('User-Agent', $value); break;
		    case 'referer': $addHeader('Referer', $value); break;
		    case 'range': $addHeader('Range', "bytes={$value}"); break;
		    case 'oauth2-bearer': $addHeader('Authorization', "Bearer {$value}"); break;
		    case 'user': $addHeader('Authorization', 'Basic ' . base64_encode(str_contains($value, ':') ? $value : "{$value}:")); break;
		    case 'max-time': $config['timeout'] = max(1, min(\models\node\NodeAppHttp::MAX_TIMEOUT, (int)ceil((float)$value))); break;
		    case 'cookie':
			//name=value, else a file of cookies
			if (str_contains($value, '='))
			    $addHeader('Cookie', $value);
			else
			    $refused[] = '--cookie ' . $value;
			break;
		    case 'header':
			//"Name;": an empty header; "Name:": one of curl's own removed
			if (preg_match('/^([^:;]+);\s*$/', $value, $m))
			    $addHeader(trim($m[1]), '');
			elseif (preg_match('/^(:?[^:]+):\s*(.+)$/s', $value, $m))
			    $addHeader(trim($m[1]), trim($m[2]));
			break;
		    case 'data': case 'data-ascii': case 'data-binary': case 'json':
			if (str_starts_with($value, '@')) {
			    $refused[] = "--{$name} {$value}";
			    break;
			}
			$json = $json || $name === 'json';
			$data[] = $value;
			break;
		    case 'data-raw': $data[] = $value; break;
		    case 'data-urlencode': case 'url-query':
			$plain = $name === 'url-query' && str_starts_with($value, '+');
			//content, =content, name=content; name@file is not read
			if (!$plain && preg_match('/^[^=]*@/', $value)) {
			    $refused[] = "--{$name} {$value}";
			    break;
			}
			$p = strpos($value, '=');
			$part = $plain ? substr($value, 1) : ($p ? substr($value, 0, $p) . '=' : '') . rawurlencode($p === false ? $value : substr($value, $p + 1));
			if ($name === 'url-query')
			    $extra[] = $part;
			else
			    $data[] = $part;
			break;
		    case 'form': case 'form-string': $multipart = true; break;
		    default:
			if (in_array($name, self::REFUSED, true) || in_array($name, self::FLAGS_NOTED, true))
			    $refused[] = "--{$name}";
		}
	    }
	}

	if (!$urls)
	    throw new \ErrorException(\V::t('The command has no address'));
	if (count($urls) > 1)
	    $notes[] = \V::t('Only the first address is used');
	$url = trim($urls[0]);
	if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url))
	    $url = "http://{$url}";
	if (!Validator::rule('httpUrl', $url))
	    throw new \ErrorException(\V::t('The address must start with http:// or https://'));
	$url = preg_replace('/#.*$/s', '', $url);
	if ($json) {
	    $headers += [ 'content-type' => [ 'Content-Type', 'application/json' ], 'accept' => [ 'Accept', 'application/json' ] ];
	    $text = implode('', $data);
	} else
	    $text = implode('&', $data);

	if ($get || $head) {
	    $extra = array_merge($extra, $data);
	    $data = [];
	}
	$method ??= $head ? 'HEAD' : ($data || $multipart ? 'POST' : 'GET');
	if (!isset(\models\node\NodeAppHttp::METHODS[$method]))
	    throw new \ErrorException(\V::t('The step cannot send the method {:method}', [ 'method' => $method ]));
	if ($multipart)
	    $notes[] = \V::t('The form (-F) is left out: the step does not send multipart forms');

	//the address's parameters as rows; those that cannot be (a name alone) stay in it
	[ $base, $query ] = explode('?', $url, 2) + [ 1 => '' ];
	$query = implode('&', array_filter([ $query, ...$extra ], fn($q) => $q !== ''));
	$rows = self::pairs($query);
	$config += [ 'method' => $method, 'url' => $rows === null ? "{$base}?{$query}" : $base, 'query' => $rows ?? [], 'bodyType' => 'none', 'body' => '', 'form' => [], 'jsonRpc' => false ];

	if ($data && in_array($method, [ 'GET', 'HEAD' ], true)) {
	    $notes[] = \V::t('The body is left out: the step sends none with {:method}', [ 'method' => $method ]);
	    unset($headers['content-type']);
	} elseif ($data) {
	    $type = strtolower(trim(explode(';', $headers['content-type'][1] ?? '')[0]));
	    $isJson = json_decode($text) !== null;
	    $form = $type === '' || $type === 'application/x-www-form-urlencoded' ? self::pairs($text) : null;
	    //curl would call it a form; no service expects JSON as one
	    if ($type === '' && $isJson && in_array($text[0] ?? '', [ '{', '[' ], true)) {
		$notes[] = \V::t('The body is sent as JSON (the command names no Content-Type)');
		$type = 'application/json';
	    }
	    if ($type === 'application/json' && $isJson) {
		$config = [ 'bodyType' => 'json', 'body' => $text ] + $config;
		unset($headers['content-type']);
	    } elseif ($form && count(array_unique(array_column($form, 'name'))) === count($form)) {
		$config = [ 'bodyType' => 'form', 'form' => $form ] + $config;
		unset($headers['content-type']);
	    } else {
		$config = [ 'bodyType' => 'text', 'body' => $text ] + $config;
		$headers += [ 'content-type' => [ 'Content-Type', 'application/x-www-form-urlencoded' ] ];
	    }
	} elseif ($multipart)
	    unset($headers['content-type']);

	$config['headers'] = [];
	foreach($headers as [ $name, $value ]) {
	    if (preg_match(self::DROPPED, $name))
		continue;
	    if (!preg_match('/' . \models\node\NodeAppHttp::HEADER_NAME . '/D', $name)) {
		$refused[] = $name;
		continue;
	    }
	    $config['headers'][] = [ 'name' => $name, 'value' => $value ];
	}
	if ($refused)
	    $notes[] = \V::t('Left out: {:options}', [ 'options' => mb_substr(implode(', ', array_unique($refused)), 0, 300) ]);
	//a credential would win over the header
	if (isset($headers['authorization']))
	    $config['credential'] = '';
	if (array_filter(array_keys($headers), fn($n) => preg_match('/^(authorization|cookie)$|key|token|secret/', $n)))
	    $notes[] = \V::t('The command\'s secret is now in the step\'s headers (Advanced…), where everyone who can open the workflow can read it. A credential would keep it hidden');
	return [ $config, $notes ];
    }

    private static function takesValue($name) {
	return in_array($name, self::USED, true) || in_array($name, self::REFUSED, true) || in_array($name, self::IGNORED, true);
    }

    //a=1&b=2 as rows (decoded); null when one has no `=` or no name, or there are more than the step's list holds
    private static function pairs($query) {
	$rows = [];
	foreach($query === '' ? [] : explode('&', $query) as $p) {
	    if ($p === '')
		continue;
	    [ $name, $value ] = explode('=', $p, 2) + [ 1 => null ];
	    $name = trim(urldecode($name));
	    if ($value === null || $name === '' || !mb_check_encoding($name . urldecode($value), 'UTF-8'))
		return null;
	    $rows[] = [ 'name' => $name, 'value' => urldecode($value) ];
	}
	return count($rows) <= 50 ? $rows : null;
    }

    //the words of a command as a shell reads them: '...', "...", $'...', \ before a character or the line's end; of Windows' cmd: ^ instead of \. Up to a pipe, ; or >
    private static function words($text) {
	//cmd's: ^ before a quote or at a line's end
	if (preg_match('/\^(["\r\n]|\\\\\^")/', $text))
	    $text = preg_replace([ '/\^\r?\n/', '/\^(.)/s' ], [ ' ', '$1' ], $text);
	$words = [];
	$word = null;
	$n = strlen($text);
	for ($i = 0; $i < $n; $i++) {
	    $c = $text[$i];
	    if ($c === "'" || ($c === '$' && ($text[$i + 1] ?? '') === "'")) {
		$ansi = $c === '$';
		$i += $ansi ? 1 : 0;
		$part = '';
		for ($i++; $i < $n && $text[$i] !== "'"; $i++) {
		    if ($ansi && $text[$i] === '\\' && $i + 1 < $n)
			$part .= $text[$i++];
		    $part .= $text[$i];
		}
		if ($i >= $n)
		    throw new \ErrorException(\V::t('The command is cut: a quote is not closed'));
		$word .= $ansi ? self::ansi($part) : $part;
	    } elseif ($c === '"') {
		$word .= '';
		for ($i++; $i < $n && $text[$i] !== '"'; $i++) {
		    if ($text[$i] === '\\' && $i + 1 < $n && str_contains("\"\\$`\n", $text[$i + 1])) {
			if ($text[++$i] === "\n")
			    continue;
		    }
		    $word .= $text[$i];
		}
		if ($i >= $n)
		    throw new \ErrorException(\V::t('The command is cut: a quote is not closed'));
	    } elseif ($c === '\\') {
		$next = $text[++$i] ?? '';
		if ($next === "\r" && ($text[$i + 1] ?? '') === "\n")
		    $next = $text[++$i];
		if ($next !== "\n")
		    $word .= $next;
	    } elseif (ctype_space($c)) {
		if ($word !== null)
		    $words[] = $word;
		$word = null;
	    } elseif ($c === '|' || $c === ';' || $c === '>' || ($c === '&' && $word === null))
		break;
	    else
		$word .= $c;
	}
	if ($word !== null)
	    $words[] = $word;
	return $words;
    }

    //the escapes of $'...'
    private static function ansi($s) {
	return preg_replace_callback('/\\\\(u[0-9a-fA-F]{1,4}|U[0-9a-fA-F]{1,8}|x[0-9a-fA-F]{1,2}|[0-7]{1,3}|.)/s', function($m) {
	    $e = $m[1];
	    if (($e[0] === 'u' || $e[0] === 'U') && strlen($e) > 1)
		return (string)mb_chr(hexdec(substr($e, 1)), 'UTF-8');
	    if ($e[0] === 'x' && strlen($e) > 1)
		return chr(hexdec(substr($e, 1)));
	    if (ctype_digit($e))
		return chr(octdec($e) & 255);
	    return [ 'n' => "\n", 'r' => "\r", 't' => "\t", 'a' => "\x07", 'b' => "\x08", 'f' => "\f", 'v' => "\v", 'e' => "\e" ][$e] ?? $e;
	}, $s);
    }
}
