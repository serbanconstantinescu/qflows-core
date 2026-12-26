<?php

/*
    CLD: 2026-12-26T16:00:00+02:00: the services of the Threat Intelligence step, asked about one indicator; only look-ups by address, name or hash:
	abuseipdb      IP                GET  api.abuseipdb.com/api/v2/check (Key): the abuse confidence score of the last 90 days, the reports
	greynoise      IP                GET  api.greynoise.io/v3/community/<ip> (key): seen scanning the internet and as what; a common business service (riot); 404: not seen
	virustotal     IP, domain, hash  GET  www.virustotal.com/api/v3/{ip_addresses,domains,files}/<x> (x-apikey): how many engines call it malicious; 404: not known
	threatfox      IP, domain, hash  POST threatfox-api.abuse.ch/api/v1/ (Auth-Key): an indicator of a malware family, its confidence (indicators expire after 6 months)
	urlhaus        IP, domain        POST urlhaus-api.abuse.ch/v1/host/ (Auth-Key): addresses on it that spread malware, online or not
	malwarebazaar  hash              POST mb-api.abuse.ch/api/v1/ (Auth-Key): a known malware sample
    The last three share abuse.ch's one key.
	ThreatIntel::indicator($text, $type)   [ type (ip | domain | hash), value ]: defanged text understood (example[.]com), a URL's host or an email's domain taken (nothing more of it is
	                                       sent); \RuntimeException: not one, or a private / internal one (it is not sent)
	->ask($source, $type, $value)          [ verdict, summary, + the service's own figures ]; \RuntimeException: no answer, a refused key, over its limit
	ThreatIntel::verdict($answers)         the verdict of them all: malicious | suspicious | clean | unknown
    A verdict is `unknown` when the service does not know the indicator: not "clean". A service that fails is an error, never a verdict.
    ThreatIntel::$testing: the check suite's local server instead of the services
*/

namespace plugins\ThreatIntel\util;

use util\vendor\Rest;

class ThreatIntel {
    //source => [ label, the credential's key, the types it knows ]
    const SOURCES = [
	'abuseipdb' => [ 'AbuseIPDB', 'abuseipdbKey', [ 'ip' ] ],
	'greynoise' => [ 'GreyNoise', 'greynoiseKey', [ 'ip' ] ],
	'virustotal' => [ 'VirusTotal', 'virustotalKey', [ 'ip', 'domain', 'hash' ] ],
	'threatfox' => [ 'ThreatFox', 'abusechKey', [ 'ip', 'domain', 'hash' ] ],
	'urlhaus' => [ 'URLhaus', 'abusechKey', [ 'ip', 'domain' ] ],
	'malwarebazaar' => [ 'MalwareBazaar', 'abusechKey', [ 'hash' ] ],
    ];
    const BASES = [
	'abuseipdb' => 'https://api.abuseipdb.com/',
	'greynoise' => 'https://api.greynoise.io/',
	'virustotal' => 'https://www.virustotal.com/',
	'threatfox' => 'https://threatfox-api.abuse.ch/',
	'urlhaus' => 'https://urlhaus-api.abuse.ch/',
	'malwarebazaar' => 'https://mb-api.abuse.ch/',
    ];
    const VERDICTS = [ 'malicious', 'suspicious', 'clean', 'unknown' ];
    //names that exist only inside a network: not sent
    const INTERNAL = '/(^|\.)(local|localhost|localdomain|internal|intranet|lan|corp|home|private|test|invalid|home\.arpa)$/';
    //one service does not hold the others back
    const SOURCE_TIMEOUT = 20;

    //the check suite's server (http://127.0.0.1:<port>/): each service under /<source>/
    public static $testing = null;

    protected $cred;
    protected $timeout;
    protected $start;

    public function __construct($cred, $timeout) {
	$this->cred = $cred;
	$this->timeout = $timeout;
	$this->start = microtime(true);
    }

    // ------------------------------------------------------------------------------------
    //the indicator

    public static function indicator($text, $type = '') {
	$t = trim((string)$text);
	$t = preg_replace([ '/\[\.\]|\(\.\)|\[dot\]/i', '/\[:\]/', '/^hxxp/i' ], [ '.', ':', 'http' ], $t);
	$shown = mb_substr($t, 0, 80);
	if ($t === '')
	    throw new \RuntimeException('Indicator: none given');
	if (preg_match('/^([a-f0-9]{32}|[a-f0-9]{40}|[a-f0-9]{64})$/i', $t))
	    $found = [ 'hash', strtolower($t) ];
	else {
	    //the host of a URL or the domain of an email address: the rest stays here
	    if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $t))
		$t = (string)parse_url($t, PHP_URL_HOST);
	    elseif (preg_match('/^[^@\s\/]+@([^@\s\/]+)$/', $t, $m))
		$t = $m[1];
	    $t = trim($t, '[]');
	    if (filter_var($t, FILTER_VALIDATE_IP)) {
		if (!filter_var($t, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || preg_match('/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $t))
		    throw new \RuntimeException("Indicator: `{$shown}` is a private or reserved address: not sent");
		$found = [ 'ip', strtolower($t) ];
	    } else {
		$t = rtrim(strtolower($t), '.');
		//a name with accents: as DNS has it (PHP's intl extension, not one the app needs)
		if (preg_match('/[^\x00-\x7F]/', $t)) {
		    if (!function_exists('idn_to_ascii'))
			throw new \RuntimeException("Indicator: write `{$shown}` as xn--... (PHP has no intl extension here)");
		    $t = (string)idn_to_ascii(mb_strtolower($t), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
		}
		if (preg_match(self::INTERNAL, $t))
		    throw new \RuntimeException("Indicator: `{$shown}` is an internal name: not sent");
		if (strlen($t) > 253 || !preg_match('/^([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $t))
		    throw new \RuntimeException("Indicator: `{$shown}` is not an IP address, a domain or a hash (MD5, SHA-1, SHA-256)");
		$found = [ 'domain', $t ];
	    }
	}
	if ($type !== '' && $type !== $found[0])
	    throw new \RuntimeException("Indicator: `{$shown}` is not " . [ 'ip' => 'an IP address', 'domain' => 'a domain', 'hash' => 'a hash' ][$type]);
	return $found;
    }

    //the services with a key that know $type (of those in $only, when given)
    public function sources($type, array $only = []) {
	return array_keys(array_filter(self::SOURCES, fn($s, $k) => in_array($type, $s[2], true) && trim((string)$this->cred->{$s[1]}) !== '' && (!$only || in_array($k, $only, true)), ARRAY_FILTER_USE_BOTH));
    }

    // ------------------------------------------------------------------------------------
    //the services

    //a request of $source: its answer's data; [] for a status of $none
    protected function request($source, $method, $path, array $o, array $none = []) {
	if (self::$testing)
	    $o += [ 'https' => false, 'public' => false ];
	$left = min(self::SOURCE_TIMEOUT, Rest::left($this->start, $this->timeout));
	$r = Rest::send($method, (self::$testing ? self::$testing . "{$source}/" : self::BASES[$source]) . $path, $o + [ 'timeout' => $left ], microtime(true), $left);
	if (in_array($r['status'], $none, true))
	    return [];
	if ($r['status'] >= 400 || !is_array($r['data'])) {
	    //AbuseIPDB's: { errors: [ { detail } ] }
	    $text = (string)($r['data']['errors'][0]['detail'] ?? '') ?: Rest::message($r['data'], [ 'message', 'error', 'errors', 'detail' ]);
	    throw new \RuntimeException(match($r['status']) {
		401, 403 => 'the key is refused' . ($text !== '' ? ": {$text}" : ''),
		429 => 'over the limit of requests of the key\'s plan',
		default => "HTTP status {$r['status']}" . ($text !== '' ? ": {$text}" : ($r['status'] < 400 ? ': not JSON' : '')),
	    });
	}
	return $r['data'];
    }

    protected function key($source) {
	return trim((string)$this->cred->{self::SOURCES[$source][1]});
    }

    //abuse.ch's answers: query_status ok, one of $none (not known: []), else an error (an unknown one too: never taken for "not known")
    protected function abuseCh($source, $path, array $o, array $none) {
	$d = $this->request($source, 'POST', $path, $o + [ 'headers' => [ 'Auth-Key' => $this->key($source) ] ]);
	$status = (string)($d['query_status'] ?? '');
	if (in_array($status, $none, true))
	    return [];
	if ($status !== 'ok')
	    throw new \RuntimeException('the answer: `' . mb_substr($status !== '' ? $status : 'no query_status', 0, 60) . '`');
	return $d;
    }

    public function ask($source, $type, $value) {
	return $this->$source($type, $value);
    }

    protected function abuseipdb($type, $value) {
	$d = $this->request('abuseipdb', 'GET', 'api/v2/check' . Rest::query([ 'ipAddress' => $value, 'maxAgeInDays' => 90 ]), [ 'headers' => [ 'Key' => $this->key('abuseipdb'), 'Accept' => 'application/json' ] ])['data'] ?? null;
	if (!is_array($d) || !isset($d['abuseConfidenceScore']))
	    throw new \RuntimeException('an answer without a score');
	$score = (int)$d['abuseConfidenceScore'];
	$reports = (int)($d['totalReports'] ?? 0);
	return [ 'verdict' => $score >= 75 ? 'malicious' : ($score >= 25 ? 'suspicious' : (!empty($d['isWhitelisted']) ? 'clean' : 'unknown')),
	    'summary' => "abuse score {$score}%, " . \util\Format::plural($reports, 'report') . ' in 90 days', 'score' => $score, 'reports' => $reports, 'country' => $d['countryCode'] ?? null,
	    'trusted' => !empty($d['isWhitelisted']), 'isp' => $d['isp'] ?? null, 'tor' => !empty($d['isTor']), 'lastReported' => $d['lastReportedAt'] ?? null ];
    }

    protected function greynoise($type, $value) {
	$d = $this->request('greynoise', 'GET', 'v3/community/' . rawurlencode($value), [ 'headers' => [ 'key' => $this->key('greynoise') ] ], [ 404 ]);
	$class = (string)($d['classification'] ?? '');
	$riot = !empty($d['riot']);
	$noise = !empty($d['noise']);
	return [ 'verdict' => $riot || $class === 'benign' ? 'clean' : (in_array($class, [ 'malicious', 'suspicious' ], true) ? $class : 'unknown'),
	    'summary' => $riot ? 'a common business service' . (($d['name'] ?? '') !== '' ? " ({$d['name']})" : '') : ($noise ? 'scans the internet, ' . ($class !== '' ? $class : 'not classified') : 'not seen scanning the internet'),
	    'trusted' => $riot || $class === 'benign', 'noise' => $noise, 'riot' => $riot, 'classification' => $class !== '' ? $class : null, 'name' => $d['name'] ?? null, 'lastSeen' => $d['last_seen'] ?? null ];
    }

    protected function virustotal($type, $value) {
	$d = $this->request('virustotal', 'GET', 'api/v3/' . [ 'ip' => 'ip_addresses', 'domain' => 'domains', 'hash' => 'files' ][$type] . '/' . rawurlencode($value),
	    [ 'headers' => [ 'x-apikey' => $this->key('virustotal') ] ], [ 404 ]);
	if (!$d)
	    return [ 'verdict' => 'unknown', 'summary' => 'not known', 'malicious' => 0, 'suspicious' => 0, 'engines' => 0, 'name' => null ];
	$a = (array)($d['data']['attributes'] ?? []);
	if (!is_array($a['last_analysis_stats'] ?? null))
	    throw new \RuntimeException('an answer without an analysis');
	$s = array_map('intval', $a['last_analysis_stats']);
	$bad = $s['malicious'] ?? 0;
	$odd = $s['suspicious'] ?? 0;
	$engines = $bad + $odd + ($s['harmless'] ?? 0) + ($s['undetected'] ?? 0);
	//one or two engines are often wrong
	return [ 'verdict' => $bad >= 5 ? 'malicious' : ($bad + $odd >= 1 ? 'suspicious' : ($engines ? 'clean' : 'unknown')),
	    'summary' => ($bad + $odd) . " of {$engines} engines flag it", 'malicious' => $bad, 'suspicious' => $odd, 'engines' => $engines,
	    'name' => $a['popular_threat_classification']['suggested_threat_label'] ?? $a['meaningful_name'] ?? $a['as_owner'] ?? null ];
    }

    protected function threatfox($type, $value) {
	$d = $this->abuseCh('threatfox', 'api/v1/', [ 'json' => $type === 'hash' ? [ 'query' => 'search_hash', 'hash' => $value ]
	    : [ 'query' => 'search_ioc', 'search_term' => $value, 'exact_match' => $type === 'domain' ] ], [ 'no_result' ]);
	//an IP is listed with its port (ip:port): the search is not an exact one, so only its own are kept
	$own = array_values(array_filter((array)($d['data'] ?? []), fn($x) => is_array($x) && ($type !== 'ip' || preg_match('/^\[?' . preg_quote($value, '/') . '\]?(:\d+)?$/i', (string)($x['ioc'] ?? '')))));
	if (!$own)
	    return [ 'verdict' => 'unknown', 'summary' => 'not listed', 'malware' => null, 'confidence' => null, 'threat' => null ];
	usort($own, fn($a, $b) => (int)($b['confidence_level'] ?? 0) <=> (int)($a['confidence_level'] ?? 0));
	$x = $own[0];
	$c = (int)($x['confidence_level'] ?? 0);
	return [ 'verdict' => $c >= 75 ? 'malicious' : 'suspicious', 'summary' => ($x['malware_printable'] ?? 'malware') . ", confidence {$c}%", 'malware' => $x['malware_printable'] ?? null,
	    'confidence' => $c, 'threat' => $x['threat_type'] ?? null, 'lastSeen' => $x['last_seen'] ?? $x['first_seen'] ?? null ];
    }

    protected function urlhaus($type, $value) {
	$d = $this->abuseCh('urlhaus', 'v1/host/', [ 'form' => [ 'host' => $value ] ], [ 'no_results' ]);
	if (!$d)
	    return [ 'verdict' => 'unknown', 'summary' => 'not listed', 'urls' => 0, 'online' => 0 ];
	$urls = (array)($d['urls'] ?? []);
	$online = count(array_filter($urls, fn($u) => ($u['url_status'] ?? '') === 'online'));
	$n = max((int)($d['url_count'] ?? 0), count($urls));
	return [ 'verdict' => $online ? 'malicious' : ($n ? 'suspicious' : 'unknown'), 'summary' => \util\Format::plural($n, 'malware address', 'malware addresses') . ", {$online} online", 'urls' => $n, 'online' => $online,
	    'firstSeen' => $d['firstseen'] ?? null ];
    }

    protected function malwarebazaar($type, $value) {
	$d = $this->abuseCh('malwarebazaar', 'api/v1/', [ 'form' => [ 'query' => 'get_info', 'hash' => $value ] ], [ 'hash_not_found' ]);
	$x = (array)($d['data'][0] ?? []);
	if (!$x)
	    return [ 'verdict' => 'unknown', 'summary' => 'not known', 'malware' => null, 'filename' => null ];
	return [ 'verdict' => 'malicious', 'summary' => 'a malware sample' . (($x['signature'] ?? '') != '' ? " ({$x['signature']})" : ''), 'malware' => $x['signature'] ?? null, 'filename' => $x['file_name'] ?? null,
	    'firstSeen' => $x['first_seen'] ?? null ];
    }

    //malicious when one says so, but only suspicious when another knows the address as a legitimate one (`trusted`: AbuseIPDB's whitelist, GreyNoise's business services);
    //engines that find nothing (VirusTotal's clean) do not soften it: new malware looks like that. One that does not know the indicator says nothing
    public static function verdict(array $answers) {
	$v = array_column($answers, 'verdict');
	if (in_array('malicious', $v, true))
	    return array_filter(array_column($answers, 'trusted')) ? 'suspicious' : 'malicious';
	foreach([ 'suspicious', 'clean' ] as $x)
	    if (in_array($x, $v, true))
		return $x;
	return 'unknown';
    }
}
