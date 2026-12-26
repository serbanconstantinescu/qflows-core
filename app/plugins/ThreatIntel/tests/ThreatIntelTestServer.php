<?php

/*
    CLD: 2026-12-26T16:00:00+02:00: the check suite's threat intelligence services (plugins\ThreatIntel\util\ThreatIntel::$testing), each under /<source>/, its key `good` (else 401, as they do);
    the requests in <state>/requests.jsonl; <state>/down-<source>: that one answers 429.
	198.51.100.23 and evil.example, SHA below: bad everywhere; 8.8.8.8: a business service, with a ThreatFox line of another address; what else: not known
*/

$state = getenv('TI_STATE') ?: sys_get_temp_dir();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$headers = array_change_key_case(getallheaders(), CASE_LOWER);
$raw = file_get_contents('php://input');
[ , $source ] = explode('/', $path);
$body = $source === 'threatfox' ? json_decode($raw, true) : $_POST;
file_put_contents("{$state}/requests.jsonl", json_encode([ 'source' => $source, 'path' => $path, 'query' => $_GET, 'body' => $body ]) . "\n", FILE_APPEND);
$answer = function($status, $data) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
};
$sha = '275a021bbfb6489e54d471899f7db9d1663fc695ec2fe2a2c4538aabf651fd0f';
$key = $headers[ [ 'abuseipdb' => 'key', 'greynoise' => 'key', 'virustotal' => 'x-apikey' ][$source] ?? 'auth-key' ] ?? '';
if ($key !== 'good')
    $answer(401, in_array($source, [ 'threatfox', 'urlhaus', 'malwarebazaar' ], true) ? [ 'error' => 'Unauthorized' ] : ($source === 'virustotal' ? [ 'error' => [ 'code' => 'WrongCredentialsError', 'message' => 'Wrong API key' ] ] : [ 'errors' => [ [ 'detail' => 'Authentication failed', 'status' => 401 ] ] ]));
if (is_file("{$state}/down-{$source}"))
    $answer(429, [ 'message' => 'rate limit' ]);
$last = basename($path);
switch($source) {
    case 'abuseipdb':
	$bad = ($_GET['ipAddress'] ?? '') === '198.51.100.23';
	$answer(200, [ 'data' => [ 'ipAddress' => $_GET['ipAddress'], 'isWhitelisted' => ($_GET['ipAddress'] ?? '') === '8.8.8.8', 'abuseConfidenceScore' => $bad ? 100 : 0, 'countryCode' => 'NL', 'isp' => 'Test', 'isTor' => false,
	    'totalReports' => $bad ? 42 : 0, 'lastReportedAt' => null ] ]);
    case 'greynoise':
	if ($last === '8.8.8.8')
	    $answer(200, [ 'ip' => $last, 'noise' => false, 'riot' => true, 'classification' => 'benign', 'name' => 'Google Public DNS', 'last_seen' => '2026-12-01', 'message' => 'Success' ]);
	if ($last === '198.51.100.23')
	    $answer(200, [ 'ip' => $last, 'noise' => true, 'riot' => false, 'classification' => 'malicious', 'name' => 'unknown', 'last_seen' => '2026-12-01', 'message' => 'Success' ]);
	$answer(404, [ 'ip' => $last, 'noise' => false, 'riot' => false, 'message' => 'IP not observed scanning the internet.' ]);
    case 'virustotal':
	$bad = in_array($last, [ '198.51.100.23', 'evil.example', $sha ], true);
	if (!$bad && $last !== '8.8.8.8' && $last !== 'example.com')
	    $answer(404, [ 'error' => [ 'code' => 'NotFoundError', 'message' => 'not found' ] ]);
	$answer(200, [ 'data' => [ 'attributes' => [ 'last_analysis_stats' => [ 'malicious' => $bad ? 12 : 0, 'suspicious' => 0, 'harmless' => 60, 'undetected' => 20 ] ] ] ]);
    case 'threatfox':
	$term = $body['search_term'] ?? $body['hash'] ?? '';
	if ($term === '8.8.8.8')
	    $answer(200, [ 'query_status' => 'ok', 'data' => [ [ 'ioc' => '18.8.8.8:443', 'malware_printable' => 'Cobalt Strike', 'confidence_level' => 100 ] ] ]);
	if (in_array($term, [ '198.51.100.23', 'evil.example' ], true))
	    $answer(200, [ 'query_status' => 'ok', 'data' => [ [ 'ioc' => $term . ($term[0] === '1' ? ':443' : ''), 'threat_type' => 'botnet_cc', 'malware_printable' => 'Cobalt Strike', 'confidence_level' => 100, 'first_seen' => '2026-12-01' ] ] ]);
	$answer(200, [ 'query_status' => 'no_result', 'data' => 'Your search did not yield any results' ]);
    case 'urlhaus':
	if (($body['host'] ?? '') === 'odd.example')
	    $answer(200, [ 'query_status' => 'something_new' ]);
	$answer(200, ($body['host'] ?? '') === 'evil.example' ? [ 'query_status' => 'ok', 'firstseen' => '2026-12-01', 'url_count' => '2', 'urls' => [ [ 'url_status' => 'online' ], [ 'url_status' => 'offline' ] ] ] : [ 'query_status' => 'no_results' ]);
    case 'malwarebazaar':
	$answer(200, ($body['hash'] ?? '') === $sha ? [ 'query_status' => 'ok', 'data' => [ [ 'sha256_hash' => $sha, 'file_name' => 'a.exe', 'signature' => 'Emotet', 'first_seen' => '2026-12-01' ] ] ] : [ 'query_status' => 'hash_not_found' ]);
}
$answer(404, [ 'message' => 'no such path' ]);
