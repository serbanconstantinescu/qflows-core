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
];
