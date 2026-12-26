<?php

/*
    CLD: 2026-12-26T15:00:00+02:00: the public sources of the CVE Intelligence step, none with a credential:
	NVD        services.nvd.nist.gov: a CVE's description, CVSS, weaknesses; the search. 5 requests in 30 s for this server's address, 50 with the installation's key
	           (CVE_MCP_NVD_API_KEY of app.env, the CVE server's too); over the limit: asked again while the step's time allows
	EPSS       api.first.org: the probability that it is exploited in the next 30 days
	KEV        cisa.gov, else CISA's copy on GitHub: the catalog of the exploited ones, kept 6 hours in the process
	Red Hat, Ubuntu, Microsoft   the versions that fix it, the products without a fix, those not affected
	OSV        api.osv.dev: the known vulnerabilities of a package's version
    A source that does not answer is a \RuntimeException, never "not known" ([] / null: it answered that it does not know it).
    Cve::$testing: the check suite's local server instead of the sources
*/

namespace plugins\ThreatIntel\util;

use util\vendor\Rest;

class Cve {
    const BASES = [
	'nvd' => 'https://services.nvd.nist.gov/',
	'epss' => 'https://api.first.org/',
	'kev' => 'https://www.cisa.gov/',
	'kevcopy' => 'https://raw.githubusercontent.com/',
	'redhat' => 'https://access.redhat.com/',
	'ubuntu' => 'https://ubuntu.com/',
	'microsoft' => 'https://api.msrc.microsoft.com/',
	'osv' => 'https://api.osv.dev/',
    ];
    const VENDORS = [ 'redhat' => 'Red Hat', 'ubuntu' => 'Ubuntu', 'microsoft' => 'Microsoft' ];
    const KEV_TTL = 21600;
    //fewer entries than this is not the catalog (1867 in December 2026)
    const KEV_MIN = 1000;
    const UBUNTU = [ 'trusty' => '14.04', 'xenial' => '16.04', 'bionic' => '18.04', 'focal' => '20.04', 'jammy' => '22.04', 'noble' => '24.04' ];

    //the check suite's server (http://127.0.0.1:<port>/): each source under /<source>/; its seconds to wait over NVD's limit, its smallest catalog
    public static $testing = null;
    public static $wait = 6;
    public static $kevMin = self::KEV_MIN;
    //the catalog: [ cve => entry ], when it was read
    public static $kev = null;
    private static $kevAt = 0;

    protected $timeout;
    protected $start;

    public function __construct($timeout) {
	$this->timeout = $timeout;
	$this->start = microtime(true);
    }

    protected function left($most = 45) {
	return min($most, Rest::left($this->start, $this->timeout));
    }

    //a request's answer; its status is the caller's
    protected function send($source, $method, $path, array $o = [], $most = 45) {
	if (self::$testing)
	    $o += [ 'https' => false, 'public' => false ];
	$left = $this->left($most);
	return Rest::send($method, (self::$testing ? self::$testing . "{$source}/" : self::BASES[$source]) . $path, $o + [ 'timeout' => $left ], microtime(true), $left);
    }

    //its data, a list or an object; null for a status of $none
    protected function data(array $r, array $none = []) {
	if (in_array($r['status'], $none, true))
	    return null;
	if ($r['status'] >= 400 || !is_array($r['data'])) {
	    $text = Rest::message($r['data']);
	    throw new \RuntimeException("HTTP status {$r['status']}" . ($text !== '' ? ": {$text}" : ($r['status'] < 400 ? ': not JSON' : '')));
	}
	return $r['data'];
    }

    // ------------------------------------------------------------------------------------
    //NVD, EPSS, KEV

    //NVD's answer of the query $params: { totalResults, vulnerabilities }
    protected function nvd(array $params) {
	$key = trim((string)\V::env('CVE_MCP_NVD_API_KEY', ''));
	while(true) {
	    $r = $this->send('nvd', 'GET', 'rest/json/cves/2.0' . Rest::query($params), $key !== '' ? [ 'headers' => [ 'apiKey' => $key ] ] : []);
	    if (!in_array($r['status'], [ 403, 429, 503 ], true))
		break;
	    if (Rest::left($this->start, $this->timeout) <= self::$wait + 2)
		throw new \RuntimeException('over its limit of requests' . ($key === '' ? ' (5 in 30 seconds without a key)' : ''));
	    sleep(self::$wait);
	}
	$d = $this->data($r);
	if (!isset($d['totalResults']) || !is_array($d['vulnerabilities'] ?? null))
	    throw new \RuntimeException('an answer without results');
	return $d;
    }

    //a CVE of NVD as the step gives it
    protected static function record(array $c) {
	$text = '';
	foreach((array)($c['descriptions'] ?? []) as $d)
	    if (($d['lang'] ?? '') === 'en') {
		$text = trim(preg_replace('/\s+/', ' ', (string)($d['value'] ?? '')));
		break;
	    }
	//NVD's own score before another's, version 3 before 4 and 2
	$cvss = null;
	foreach([ 'cvssMetricV31', 'cvssMetricV30', 'cvssMetricV40', 'cvssMetricV2' ] as $k) {
	    $list = (array)($c['metrics'][$k] ?? []);
	    if (!$list)
		continue;
	    usort($list, fn($a, $b) => (($b['type'] ?? '') === 'Primary') <=> (($a['type'] ?? '') === 'Primary'));
	    $m = $list[0];
	    $cvss = [ 'score' => (float)($m['cvssData']['baseScore'] ?? 0), 'severity' => $m['cvssData']['baseSeverity'] ?? $m['baseSeverity'] ?? null, 'vector' => $m['cvssData']['vectorString'] ?? null,
		'version' => $m['cvssData']['version'] ?? null ];
	    break;
	}
	$cwe = [];
	foreach((array)($c['weaknesses'] ?? []) as $w)
	    foreach((array)($w['description'] ?? []) as $d)
		if (str_starts_with((string)($d['value'] ?? ''), 'CWE-'))
		    $cwe[$d['value']] = true;
	return [ 'cve' => (string)($c['id'] ?? ''), 'found' => true, 'description' => $text, 'score' => $cvss['score'] ?? null, 'severity' => $cvss['severity'] ?? null, 'cvss' => $cvss, 'cwe' => array_keys($cwe),
	    'status' => $c['vulnStatus'] ?? null, 'published' => $c['published'] ?? null, 'modified' => $c['lastModified'] ?? null,
	    'references' => array_slice(array_values(array_unique(array_filter(array_column((array)($c['references'] ?? []), 'url')))), 0, 10) ];
    }

    //[ record ] of a CVE, [] when NVD does not have it
    public function cve($id) {
	return array_map(fn($v) => self::record((array)($v['cve'] ?? [])), array_slice($this->nvd([ 'cveId' => $id ])['vulnerabilities'], 0, 1));
    }

    //the newest $n of a search: [ records, how many there are ]. NVD gives the oldest first: the last page
    public function search($keyword, $severity, $days, $n) {
	$p = [ 'keywordSearch' => $keyword, 'cvssV3Severity' => $severity ];
	if ($days) {
	    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	    $p += [ 'pubStartDate' => $now->modify("-{$days} days")->format('Y-m-d\TH:i:s.000P'), 'pubEndDate' => $now->format('Y-m-d\TH:i:s.000P') ];
	}
	$d = $this->nvd($p + [ 'resultsPerPage' => $n ]);
	$total = (int)$d['totalResults'];
	if ($total > $n)
	    $d = $this->nvd($p + [ 'resultsPerPage' => $n, 'startIndex' => $total - $n ]);
	return [ array_reverse(array_map(fn($v) => self::record((array)($v['cve'] ?? [])), $d['vulnerabilities'])), $total ];
    }

    //cve => [ probability, percentile, date ]; one it has no score for is not in it
    public function epss(array $ids) {
	$out = [];
	foreach(array_chunk($ids, 100) as $part) {
	    $d = $this->data($this->send('epss', 'GET', 'data/v1/epss' . Rest::query([ 'cve' => implode(',', $part), 'limit' => 100 ])));
	    if (!is_array($d['data'] ?? null))
		throw new \RuntimeException('an answer without scores');
	    foreach($d['data'] as $x)
		if (isset($x['cve'], $x['epss']))
		    $out[strtoupper($x['cve'])] = [ (float)$x['epss'], (float)($x['percentile'] ?? 0), $x['date'] ?? null ];
	}
	return $out;
    }

    //cve => { added, due, ransomware, action } of CISA's catalog
    public function kev() {
	if (self::$kev !== null && time() - self::$kevAt < self::KEV_TTL)
	    return self::$kev;
	$error = '';
	foreach([ 'kev' => 'sites/default/files/feeds/known_exploited_vulnerabilities.json', 'kevcopy' => 'cisagov/kev-data/develop/known_exploited_vulnerabilities.json' ] as $source => $path) {
	    try {
		$list = $this->data($this->send($source, 'GET', $path, [], 20))['vulnerabilities'] ?? null;
		if (!is_array($list) || count($list) < self::$kevMin)
		    throw new \RuntimeException('not the whole catalog');
		$kev = [];
		foreach($list as $x)
		    $kev[strtoupper((string)($x['cveID'] ?? ''))] = [ 'added' => $x['dateAdded'] ?? null, 'due' => $x['dueDate'] ?? null, 'ransomware' => ($x['knownRansomwareCampaignUse'] ?? '') === 'Known',
			'action' => $x['requiredAction'] ?? null ];
		self::$kevAt = time();
		return self::$kev = $kev;
	    } catch (\RuntimeException $e) {
		$error = $e->getMessage();
	    }
	}
	throw new \RuntimeException($error);
    }

    // ------------------------------------------------------------------------------------
    //the vendors: { severity, url, title, statement, mitigation, fixes, unfixed, notAffected }, null when the vendor has nothing about it
    //a fix: { vendor, product, package, version, advisory, date, url }; the others: { vendor, product, package, state }

    public function vendor($vendor, $id) {
	return $this->$vendor($id);
    }

    protected static function text($v) {
	return trim((string)(is_array($v) ? implode("\n", array_filter($v, 'is_string')) : $v)) ?: null;
    }

    protected function redhat($id) {
	$d = $this->data($this->send('redhat', 'GET', "hydra/rest/securitydata/cve/{$id}.json"), [ 404 ]);
	if ($d === null)
	    return null;
	$fixes = $unfixed = $fine = [];
	foreach((array)($d['affected_release'] ?? []) as $r) {
	    //openssh-0:8.7p1-38.el9_4.1; a container's image has no such version
	    $p = (string)($r['package'] ?? '');
	    $has = preg_match('/^(.+)-(\d+:[^-]+-[^-]+)$/', $p, $m);
	    $a = (string)($r['advisory'] ?? '');
	    $row = [ 'vendor' => 'redhat', 'product' => (string)($r['product_name'] ?? ''), 'package' => $has ? $m[1] : ($p !== '' ? $p : null), 'version' => $has ? preg_replace('/^0:/', '', $m[2]) : null,
		'advisory' => $a !== '' ? $a : null, 'date' => substr((string)($r['release_date'] ?? ''), 0, 10) ?: null, 'url' => $a !== '' ? "https://access.redhat.com/errata/{$a}" : null ];
	    //one product, several CPEs
	    $fixes[json_encode($row)] = $row;
	}
	foreach((array)($d['package_state'] ?? []) as $s) {
	    $row = [ 'vendor' => 'redhat', 'product' => (string)($s['product_name'] ?? ''), 'package' => $s['package_name'] ?? null, 'state' => (string)($s['fix_state'] ?? '') ];
	    if ($row['state'] === 'Not affected')
		$fine[] = $row;
	    else
		$unfixed[] = $row;
	}
	return [ 'severity' => $d['threat_severity'] ?? null, 'url' => "https://access.redhat.com/security/cve/{$id}", 'title' => self::text($d['bugzilla']['description'] ?? null), 'statement' => self::text($d['statement'] ?? null),
	    'mitigation' => self::text($d['mitigation']['value'] ?? $d['mitigation'] ?? null), 'fixes' => array_values($fixes), 'unfixed' => $unfixed, 'notAffected' => $fine ];
    }

    protected function ubuntu($id) {
	$d = $this->data($this->send('ubuntu', 'GET', "security/cves/{$id}.json"), [ 404 ]);
	if ($d === null)
	    return null;
	$fixes = $unfixed = $fine = [];
	//the release's own notice: the first one that has it
	$notices = [];
	foreach((array)($d['notices'] ?? []) as $n)
	    foreach(array_keys((array)($n['release_packages'] ?? [])) as $c)
		$notices[$c] ??= $n;
	foreach((array)($d['packages'] ?? []) as $p)
	    foreach((array)($p['statuses'] ?? []) as $s) {
		$code = (string)($s['release_codename'] ?? '');
		$notice = $notices[$code] ?? [];
		//esm-infra, esm-apps: only with Ubuntu Pro
		$esm = str_starts_with((string)($s['pocket'] ?? ''), 'esm') ? ', Ubuntu Pro' : '';
		$product = $code === 'upstream' ? 'upstream' : (isset(self::UBUNTU[$code]) ? 'Ubuntu ' . self::UBUNTU[$code] . " ({$code}{$esm})" : "Ubuntu {$code}" . ($esm ? ' (Ubuntu Pro)' : ''));
		$row = [ 'vendor' => 'ubuntu', 'product' => $product, 'package' => $p['name'] ?? null ];
		$state = (string)($s['status'] ?? '');
		$note = trim((string)($s['description'] ?? ''));
		if ($state === 'released')
		    $fixes[] = $row + [ 'version' => $note !== '' ? $note : null, 'advisory' => $notice['id'] ?? null, 'date' => substr((string)($notice['published'] ?? ''), 0, 10) ?: null,
			'url' => isset($notice['id']) ? "https://ubuntu.com/security/notices/{$notice['id']}" : null ];
		elseif ($state === 'not-affected')
		    $fine[] = $row + [ 'state' => $state . ($note !== '' ? ": {$note}" : '') ];
		//DNE: the release does not have the package
		elseif ($state !== 'DNE' && $state !== '')
		    $unfixed[] = $row + [ 'state' => $state . ($note !== '' ? ": {$note}" : '') ];
	    }
	return [ 'severity' => $d['priority'] ?? null, 'url' => "https://ubuntu.com/security/{$id}", 'title' => self::text($d['notices'][0]['title'] ?? null), 'statement' => self::text($d['ubuntu_description'] ?? null),
	    'mitigation' => self::text($d['mitigation'] ?? null), 'fixes' => $fixes, 'unfixed' => $unfixed, 'notAffected' => $fine ];
    }

    protected function microsoft($id) {
	$get = function($what, $skip = 0) use ($id) {
	    $d = $this->data($this->send('microsoft', 'GET', "sug/v2.0/en-US/{$what}" . Rest::query([ '$filter' => "cveNumber eq '{$id}'", '$skip' => $skip ?: null ])));
	    if (!is_array($d['value'] ?? null))
		throw new \RuntimeException('an answer without values');
	    return $d;
	};
	$v = $get('vulnerability')['value'][0] ?? null;
	if (!$v)
	    return null;
	$rows = [];
	do {
	    $d = $get('affectedProduct', count($rows));
	    $rows = array_merge($rows, $d['value']);
	} while ($d['value'] && count($rows) < (int)($d['@odata.count'] ?? 0));
	$fixes = $unfixed = [];
	foreach($rows as $r) {
	    $kbs = array_filter((array)($r['kbArticles'] ?? []), fn($k) => trim((string)($k['articleName'] ?? '')) !== '');
	    foreach($kbs as $k) {
		$n = (string)$k['articleName'];
		$row = [ 'vendor' => 'microsoft', 'product' => (string)($r['product'] ?? ''), 'package' => null, 'version' => trim((string)($k['fixedBuildNumber'] ?? '')) ?: null, 'advisory' => ctype_digit($n) ? "KB{$n}" : $n,
		    'date' => substr((string)($r['releaseDate'] ?? ''), 0, 10) ?: null, 'url' => $k['articleUrl'] ?? null ];
		$fixes[json_encode($row)] = $row;
	    }
	    if (!$kbs)
		$unfixed[] = [ 'vendor' => 'microsoft', 'product' => (string)($r['product'] ?? ''), 'package' => null, 'state' => 'no update listed' ];
	}
	return [ 'severity' => $v['severity'] ?? null, 'url' => "https://msrc.microsoft.com/update-guide/vulnerability/{$id}", 'title' => self::text($v['cveTitle'] ?? null), 'statement' => self::text($v['latestSoftwareRelease'] ?? null),
	    'mitigation' => null, 'fixes' => array_values($fixes), 'unfixed' => $unfixed, 'notAffected' => [] ];
    }

    // ------------------------------------------------------------------------------------
    //OSV

    //the known vulnerabilities of a package's version: [ { id, cves, severity, summary, fixed, published, url } ]
    public function package($ecosystem, $name, $version) {
	$out = [];
	$token = null;
	for($page = 0; $page < 10; $page++) {
	    $d = $this->data($this->send('osv', 'POST', 'v1/query', [ 'json' => [ 'package' => [ 'name' => $name, 'ecosystem' => $ecosystem ], 'version' => $version ] + ($token ? [ 'page_token' => $token ] : []) ]));
	    foreach((array)($d['vulns'] ?? []) as $v) {
		if (!empty($v['withdrawn']))
		    continue;
		$fixed = [];
		foreach((array)($v['affected'] ?? []) as $a)
		    if (strcasecmp((string)($a['package']['name'] ?? ''), $name) === 0 && str_starts_with((string)($a['package']['ecosystem'] ?? ''), $ecosystem))
			foreach((array)($a['ranges'] ?? []) as $r)
			    if (($r['type'] ?? '') !== 'GIT')
				foreach((array)($r['events'] ?? []) as $x)
				    if (isset($x['fixed']))
					$fixed[(string)$x['fixed']] = true;
		//the CVEs: its own id, its other names, those a distribution's notice is about
		$cves = array_values(array_unique(array_filter(array_merge([ $v['id'] ?? '' ], (array)($v['aliases'] ?? []), (array)($v['upstream'] ?? []), (array)($v['related'] ?? [])), fn($i) => preg_match('/^CVE-\d{4}-\d{4,}$/', (string)$i))));
		$own = array_values(array_filter((array)($v['severity'] ?? []), fn($s) => str_starts_with((string)($s['type'] ?? ''), 'CVSS')));
		$out[] = [ 'id' => (string)($v['id'] ?? ''), 'cves' => $cves, 'severity' => $v['database_specific']['severity'] ?? null, 'vector' => $own[0]['score'] ?? null, 'summary' => trim((string)($v['summary'] ?? '')) ?: mb_substr(trim((string)($v['details'] ?? '')), 0, 300),
		    'fixed' => array_map('strval', array_keys($fixed)), 'published' => $v['published'] ?? null, 'url' => 'https://osv.dev/vulnerability/' . rawurlencode((string)($v['id'] ?? '')) ];
	    }
	    $token = $d['next_page_token'] ?? null;
	    if (!$token)
		return $out;
	}
	throw new \RuntimeException('too many vulnerabilities to read');
    }
}
