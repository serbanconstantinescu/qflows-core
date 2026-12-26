<?php

/*
    CLD: 2026-12-26T16:00:00+02:00: the ThreatIntel plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method of the
    check command (->check(), ->account, ->project, ->runFlow(), ->startServer()), against the fake services in tests/
*/

return [
    //the indicators (defanged, a URL's host, private ones refused), the credential (a key at least, its test), the step: each verdict, a service that fails or gives an answer not
    //known is never "clean", only the services with a key are asked, another address of ThreatFox's inexact search left out, nothing sent for a private address
    'threatintel' => function() {
	$T = \plugins\ThreatIntel\util\ThreatIntel::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$sha = '275a021bbfb6489e54d471899f7db9d1663fc695ec2fe2a2c4538aabf651fd0f';
	$of = function($text, $type = '') use ($T) {
	    try {
		return implode(' ', $T::indicator($text, $type));
	    } catch (\RuntimeException $x) {
		return preg_replace('/^Indicator: (`[^`]*` )?/', '', $x->getMessage());
	    }
	};
	$not = 'is not an IP address, a domain or a hash (MD5, SHA-1, SHA-256)';
	$this->check('threatintel: the indicators: defanged, of a URL and an email only the domain, a hash in lower case, IPv6', [ 'ip 198.51.100.23', 'domain evil.example', 'domain evil.example', 'domain evil.example',
	    "hash {$sha}", 'ip 2001:4860:4860::8888' ], [ $of('198[.]51[.]100[.]23'), $of('Evil[.]Example.'), $of('hxxps://user:pw@evil.example:8443/a?token=secret'), $of('ana@evil.example'), $of(strtoupper($sha)),
	    $of('https://[2001:4860:4860::8888]/') ]);
	$private = 'is a private or reserved address: not sent';
	$internal = 'is an internal name: not sent';
	$this->check('threatintel: not sent: private and reserved addresses, internal names, what is not an indicator, another type', [ $private, $private, $private, $private, $internal, $internal, $not, $not, 'none given', 'is not a hash' ],
	    [ $of('10.0.0.5'), $of('100.64.1.1'), $of('http://127.0.0.1/x'), $of('fd00::1'), $of('dc01.corp'), $of('localhost'), $of('server1'), $of('a b.com'), $of(' '), $of('8.8.8.8', 'hash') ]);
	$ops = \util\agent\Tools::operations('threatIntel');
	$this->check('threatintel: the AI family: one tool, which writes nothing', [ [ 'threat_intel_lookup' ], [] ], [ array_keys($ops), array_keys(array_filter($ops, fn($o) => !empty($o['writes']))) ]);

	$dir = sys_get_temp_dir() . '/qflows-check-ti-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('threatintel', '../../plugins/ThreatIntel/tests/ThreatIntelTestServer.php', $dir, [ 'TI_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$T::$testing = "http://127.0.0.1:{$port}/";
	$asked = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true)['source'], array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$creds = [];
	try {
	    $make = function(array $keys) use ($om, &$creds) {
		$c = $om->create('CredentialThreatIntel', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: threat intel ' . uniqid() ] + $keys);
		if (!$c->validates())
		    return json_encode($c->errors());
		$c->save();
		return $creds[] = $c;
	    };
	    $test = function($c) {
		try {
		    return $c->test();
		} catch (\Exception $x) {
		    return $x->getMessage();
		}
	    };
	    $all = $make([ 'abuseipdbKey' => 'good', 'greynoiseKey' => 'good', 'virustotalKey' => 'good', 'abusechKey' => 'good' ]);
	    $some = $make([ 'abuseipdbKey' => 'good', 'virustotalKey' => 'old' ]);
	    $none = $make([]);
	    $this->check('threatintel: the credential: a key at least; its test: each key, a refused one named', [ true, 'the keys work: AbuseIPDB, GreyNoise, VirusTotal, abuse.ch', 'VirusTotal: the key is refused: WrongCredentialsError; Wrong API key (working: AbuseIPDB)', 'AbuseIPDB: the key is refused: Authentication failed' ],
		[ is_string($none) && str_contains($none, 'at least one key'), $test($all), $test($some), $test($make([ 'abuseipdbKey' => 'old' ])) ]);
	    $asked();

	    $look = function($c, $indicator, array $more = []) use ($n, $e, $asked) {
		$asked();
		$exe = $this->runFlow('threatintel', [ $n('m', 'trigger::manual'), $n('s', 'app::threat-intel', [ 'credential' => (string)$c->_id, 'operation' => 'lookup', 'indicator' => $indicator, 'variable' => 'r',
		    'onError' => 'output' ] + $more), $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 's'), $e('e2', 's', 'err', 1) ]);
		$r = $exe?->getVariable('r');
		return [ $r['verdict'] ?? ($exe?->getVariable('route') ?? null), $asked(), $r ];
	    };
	    [ $v, $s, $r ] = $look($all, '198.51.100.23');
	    $this->check('threatintel: a bad address: malicious, by every service of addresses', [ 'malicious', [ 'abuseipdb', 'greynoise', 'virustotal', 'threatfox', 'urlhaus' ], [ 100, 42 ], 'Cobalt Strike', [] ],
		[ $v, $s, [ $r['sources']['abuseipdb']['score'] ?? null, $r['sources']['abuseipdb']['reports'] ?? null ], $r['sources']['threatfox']['malware'] ?? null, $r['failed'] ?? null ]);
	    [ $v, , $r ] = $look($all, '8.8.8.8');
	    $this->check('threatintel: a business service: clean; ThreatFox\'s line of another address left out', [ 'clean', true, 'unknown' ], [ $v, $r['trusted'] ?? null, $r['sources']['threatfox']['verdict'] ?? null ]);
	    [ $v, , $r ] = $look($all, '203.0.114.9');
	    $this->check('threatintel: an address nobody knows: unknown, not clean', [ 'unknown', false, 5 ], [ $v, $r['trusted'] ?? null, count($r['answered'] ?? []) ]);
	    [ $v, $s ] = $look($all, 'hxxp://evil[.]example/login?u=ana');
	    $this->check('threatintel: a domain', [ 'malicious', [ 'virustotal', 'threatfox', 'urlhaus' ] ], [ $v, $s ]);
	    [ $v, $s ] = $look($all, $sha);
	    $this->check('threatintel: a hash', [ 'malicious', [ 'virustotal', 'threatfox', 'malwarebazaar' ] ], [ $v, $s ]);
	    [ $v, $s ] = $look($all, '198.51.100.23', [ 'sources' => [ 'greynoise' ] ]);
	    $this->check('threatintel: the services chosen', [ 'malicious', [ 'greynoise' ] ], [ $v, $s ]);

	    //a service over its limit, one whose answer is not known: failed, the others count
	    file_put_contents("{$dir}/down-greynoise", '1');
	    [ $v, , $r ] = $look($all, '203.0.114.9');
	    [ $v2, , $r2 ] = $look($all, 'odd.example');
	    [ $v3, , $r3 ] = $look($some, '203.0.114.9');
	    $this->check('threatintel: a service over its limit, with an answer not known, or a refused key: in failed, not "not known"', [ [ 'unknown', [ 'greynoise' ] ], [ 'unknown', [ 'urlhaus' ] ], [ 'unknown', [ 'virustotal' ], [ 'abuseipdb' ] ] ],
		[ [ $v, array_column($r['failed'] ?? [], 'source') ], [ $v2, array_column($r2['failed'] ?? [], 'source') ], [ $v3, array_column($r3['failed'] ?? [], 'source'), $r3['answered'] ?? null ] ]);
	    file_put_contents("{$dir}/down-abuseipdb", '1');
	    [ $v ] = $look($some, '198.51.100.23');
	    [ $v2, $s2 ] = $look($all, '192.168.1.10');
	    [ $v3, $s3 ] = $look($make([ 'abuseipdbKey' => 'good' ]), 'evil.example');
	    $this->check('threatintel: errors: no service answers; a private address (nothing sent); no key for a domain', [ 'error', 'error', [], 'error', [] ], [ $v, $v2, $s2, $v3, $s3 ]);
	    $this->check('threatintel: the verdict of several: one malicious is enough (VirusTotal finding nothing does not soften it), a known legitimate address makes it suspicious', [ 'malicious', 'suspicious', 'suspicious', 'clean', 'unknown' ], [
		$T::verdict([ [ 'verdict' => 'malicious' ], [ 'verdict' => 'clean' ] ]), $T::verdict([ [ 'verdict' => 'malicious' ], [ 'verdict' => 'clean', 'trusted' => true ] ]),
		$T::verdict([ [ 'verdict' => 'suspicious' ], [ 'verdict' => 'clean', 'trusted' => true ] ]), $T::verdict([ [ 'verdict' => 'unknown' ], [ 'verdict' => 'clean' ] ]), $T::verdict([ [ 'verdict' => 'unknown' ] ]) ]);
	} finally {
	    $T::$testing = null;
	    proc_terminate($proc);
	    foreach($creds as $c)
		$c->delete();
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },

    //CVE Intelligence: each operation; a source that does not answer is in failed and its values null, never "not exploited" or "not vulnerable"; NVD over its limit asked again
    'cve' => function() {
	$C = \plugins\ThreatIntel\util\Cve::class;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$ops = \util\agent\Tools::operations('cve');
	$this->check('cve: the AI family: four tools without a credential, none writes', [ false, [ 'cve_lookup', 'cve_search', 'cve_advisories', 'cve_packages' ], [] ],
	    [ \util\agent\Tools::families()['cve']['credential'] ?? null, array_keys($ops), array_keys(array_filter($ops, fn($o) => !empty($o['writes']))) ]);

	$dir = sys_get_temp_dir() . '/qflows-check-cve-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('cve', '../../plugins/ThreatIntel/tests/CveTestServer.php', $dir, [ 'CVE_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$C::$testing = "http://127.0.0.1:{$port}/";
	$C::$wait = 1;
	$C::$kevMin = 1;
	$C::$kev = null;
	$asked = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return array_values($list);
	};
	$down = function(array $sources) use ($dir) {
	    foreach(glob("{$dir}/down-*") as $f)
		unlink($f);
	    foreach($sources as $s)
		file_put_contents("{$dir}/down-{$s}", '1');
	};
	//[ the result (`error`: the error output), the requests ]
	$do = function($op, array $cfg, array $vars = []) use ($n, $e, $asked) {
	    $asked();
	    $exe = $this->runFlow("cve {$op}", [ $n('m', 'trigger::manual'), $n('s', 'app::cve', $cfg + [ 'operation' => $op, 'variable' => 'r', 'onError' => 'output', 'timeout' => 20 ]),
		$n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 's'), $e('e2', 's', 'err', 1) ], $vars);
	    return [ $exe?->getVariable('route') ?? $exe?->getVariable('r'), $asked() ];
	};
	try {
	    file_put_contents("{$dir}/busy", '1');
	    [ $r, $sent ] = $do('lookup', [ 'cves' => "cve-2024-6387, CVE-2099-99999\nnonsense, CVE-2024-6387" ]);
	    $f = $r['first'] ?? [];
	    $this->check('cve: lookup: NVD\'s own CVSS, the text on a line, EPSS, exploited; one NVD does not have; a text without a CVE; each once; NVD over its limit asked again', [
		2, [ 'CVE-2024-6387', true, 'A race condition', 8.1, 'HIGH', 0.9, true, '2024-07-23', true, [ 'CWE-364' ], 1 ], [ 'CVE-2024-6387' ], [ 'CVE-2099-99999' ], [ 'nonsense' ], [], [ false, null, null, false ], 3 ], [
		$r['count'] ?? null, [ $f['cve'] ?? null, $f['found'] ?? null, $f['description'] ?? null, $f['score'] ?? null, $f['severity'] ?? null, $f['epss'] ?? null, $f['exploited'] ?? null, $f['kev']['due'] ?? null,
		    $f['kev']['ransomware'] ?? null, $f['cwe'] ?? null, count($f['references'] ?? []) ], $r['exploited'] ?? null, $r['notFound'] ?? null, $r['invalid'] ?? null, $r['failed'] ?? null,
		[ $r['items'][1]['found'] ?? 'x', $r['items'][1]['score'] ?? null, $r['items'][1]['epss'] ?? null, $r['items'][1]['exploited'] ?? 'x' ], count(array_filter($sent, fn($q) => $q['source'] === 'nvd')) ]);
	    $down([ 'kev' ]);
	    $C::$kev = null;
	    [ $r, $sent ] = $do('lookup', [ 'cves' => '{{ list }}' ], [ 'list' => [ [ 'cve' => 'CVE-2024-6387' ] ] ]);
	    $this->check('cve: lookup: a list of objects; the catalog\'s second address', [ true, true, [] ], [ $r['first']['exploited'] ?? null, in_array('kevcopy', array_column($sent, 'source'), true), $r['failed'] ?? null ]);
	    $down([ 'kev', 'kevcopy', 'nvd' ]);
	    $C::$kev = null;
	    [ $r ] = $do('lookup', [ 'cves' => 'CVE-2024-6387, CVE-2024-1001' ]);
	    $down([ 'kev', 'kevcopy', 'nvd', 'epss' ]);
	    [ $r2 ] = $do('lookup', [ 'cves' => 'CVE-2024-6387' ]);
	    $down([]);
	    $this->check('cve: lookup: the catalog and NVD down: exploited and found not known, in failed; all down: an error', [ [ null, null, 0.9 ], [ 'kev', 'nvd' ], [], 'error' ],
		[ array_key_exists('exploited', $r['first'] ?? []) ? [ $r['first']['exploited'], $r['first']['found'], $r['first']['epss'] ] : null, array_column($r['failed'] ?? [], 'source'), $r['notFound'] ?? null, $r2 ]);

	    [ $r, $sent ] = $do('search', [ 'keyword' => 'openssh', 'severity' => 'HIGH', 'days' => '30', 'maxItems' => 2 ]);
	    $q = $sent[1]['query'] ?? [];
	    $this->check('cve: search: the newest first, with EPSS and exploited; cut; what is asked', [ [ 'CVE-2024-1005', 'CVE-2024-1004' ], 2, 5, true, 0.9, false, [ 'openssh', 'HIGH', '3', true ] ],
		[ array_column($r['items'] ?? [], 'cve'), $r['count'] ?? null, $r['total'] ?? null, $r['truncated'] ?? null, $r['items'][0]['epss'] ?? null, $r['items'][0]['exploited'] ?? null,
		[ $q['keywordSearch'] ?? null, $q['cvssV3Severity'] ?? null, $q['startIndex'] ?? null, isset($q['pubStartDate'], $q['pubEndDate']) ] ]);
	    $this->check('cve: search: nothing asked, too many days: errors', [ 'error', 'error' ], [ $do('search', [])[0], $do('search', [ 'keyword' => 'x', 'days' => '200' ])[0] ]);

	    [ $r ] = $do('advisories', [ 'cve' => 'CVE-2024-6387' ]);
	    $this->check('cve: advisories: the fixes of two vendors (a product once, its version, its own notice), those without one, not affected, Red Hat\'s mitigation', [ true, [
		[ 'Red Hat Enterprise Linux 9', 'openssh', '8.7p1-38.el9_4.1', 'RHSA-2024:4312' ], [ 'OpenShift 4', 'openshift4/x:v4.1', null, 'RHSA-1' ], [ 'Ubuntu 22.04 (jammy)', 'openssh', '1:8.9p1-3ubuntu0.10', 'USN-1' ] ],
		[ 'Will not fix', 'needed' ], [ 'Red Hat Enterprise Linux 8', 'Ubuntu 18.04 (bionic)' ], 'LoginGraceTime 0', [ 'redhat', 'ubuntu' ], [ 'redhat', 'microsoft', 'ubuntu' ] ],
		[ $r['known'] ?? null, array_map(fn($x) => [ $x['product'], $x['package'], $x['version'], $x['advisory'] ], $r['fixes'] ?? []), array_column($r['unfixed'] ?? [], 'state'), array_column($r['notAffected'] ?? [], 'product'),
		$r['mitigation'] ?? null, array_keys($r['vendors'] ?? []), $r['answered'] ?? null ]);
	    [ $r ] = $do('advisories', [ 'cve' => 'CVE-2024-6387', 'product' => 'enterprise linux 9, ubuntu 22' ]);
	    [ $r2, $sent ] = $do('advisories', [ 'cve' => 'CVE-2024-38063', 'vendors' => [ 'microsoft' ] ]);
	    $this->check('cve: advisories: only the products named; only Microsoft, both pages', [ [ 2, 0 ], [ 'KB5041160', '10.0.20348.2655' ], [ 'Windows 10' ], [ 'microsoft' ] ], [ [ count($r['fixes'] ?? []), count($r['unfixed'] ?? [ 1 ]) ],
		[ $r2['fixes'][0]['advisory'] ?? null, $r2['fixes'][0]['version'] ?? null ], array_column($r2['unfixed'] ?? [], 'product'), array_values(array_unique(array_column($sent, 'source'))) ]);
	    [ $r ] = $do('advisories', [ 'cve' => 'CVE-2099-99999' ]);
	    $down([ 'redhat' ]);
	    [ $r2 ] = $do('advisories', [ 'cve' => 'CVE-2099-99999' ]);
	    $down([ 'redhat', 'ubuntu', 'microsoft' ]);
	    [ $r3 ] = $do('advisories', [ 'cve' => 'CVE-2024-6387' ]);
	    $down([]);
	    $this->check('cve: advisories: known to none; none and one down: not known; all down, no CVE: errors', [ [ false, [] ], [ null, [ 'redhat' ] ], 'error', 'error' ], [
		is_array($r) ? [ $r['known'], $r['failed'] ] : $r, is_array($r2) ? [ $r2['known'], array_column($r2['failed'], 'source') ] : $r2, $r3, $do('advisories', [ 'cve' => 'x' ])[0] ]);

	    [ $r ] = $do('packages', [ 'packages' => "@a/b@1.0.0\nclean@2.0\nnoversion", 'ecosystem' => 'npm' ]);
	    [ $r2 ] = $do('packages', [ 'packages' => '{{ list }}', 'ecosystem' => 'npm' ], [ 'list' => [ [ 'name' => '@a/b', 'version' => '1.0.0' ], [ 'name' => 'x', 'version' => '1', 'ecosystem' => 'nonsense' ] ] ]);
	    [ $r3 ] = $do('packages', [ 'packages' => 'x@1', 'ecosystem' => 'nonsense' ]);
	    $this->check('cve: packages: a scoped name, both pages, a withdrawn one left out, its own fixed versions; a clean one; without a version; one not checked is not "not vulnerable"; none checked: an error', [
		[ 2, 1, 2, [ true, false ], [ [ 'CVE-2024-0001' ], [ '1.0.1' ], 'HIGH' ], [ 'noversion' ] ], [ [ true, null ], 1, [ 'x@1' ] ], 'error' ], [
		[ $r['count'] ?? null, $r['vulnerable'] ?? null, $r['vulnerabilities'] ?? null, array_column($r['items'] ?? [], 'vulnerable'), [ $r['items'][0]['vulnerabilities'][0]['cves'] ?? null,
		    $r['items'][0]['vulnerabilities'][0]['fixed'] ?? null, $r['items'][0]['vulnerabilities'][0]['severity'] ?? null ], $r['invalid'] ?? null ],
		[ array_map(fn($i) => $i['vulnerable'], $r2['items'] ?? []), $r2['count'] ?? null, array_column($r2['failed'] ?? [], 'source') ], $r3 ]);
	} finally {
	    $C::$testing = $C::$kev = null;
	    $C::$wait = 6;
	    $C::$kevMin = $C::KEV_MIN;
	    proc_terminate($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
