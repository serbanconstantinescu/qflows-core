<?php

/*
    the ECB plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method of the check command (->check(),
    ->fail(), ->account, ->project, ->runFlow(), ->startServer()), so the core is checked without this plugin (CLD: 2026-12-13T12:00:00+02:00: until 0.99.1039 part of RegionalEU's regionaleu).
      ecb    against the fake service tests/EcbTestServer.php: the ECB's rates (the latest, a weekend: the day before, an old day: the whole history, a conversion through the
             euro, the rates between two days), the AI family (public, none writes)
*/

return [
    'ecb' => function() {
	$E = \plugins\ECB\util\Ecb::class;
	$n = fn($id, $fq, $config = []) => [ 'wfid' => $id, 'isNode' => true, 'parentId' => null, 'fqname' => $fq, 'title' => $id, 'geometry' => [ 'x' => 0, 'y' => 0, 'w' => 120, 'h' => 120 ], 'config' => $config ];
	$e = fn($id, $from, $to, $port = 0) => [ 'wfid' => $id, 'isEdge' => true, 'fromNode' => $from, 'fromPort' => $port, 'toNode' => $to, 'toPort' => 0, 'branch' => null ];

	// ---------------------------------------------------------------------------------- without the service
	$A = \util\agent\Tools::class;
	$ops = $A::operations('euEcb');
	$this->check('ecb: the AI family: public (no credential); the tools; none writes', [ false, [ 'eu_ecb_rates', 'eu_ecb_convert', 'eu_ecb_history' ], [] ], [
	    $A::families()['euEcb']['credential'] ?? null, array_keys($ops), array_keys(array_filter($ops, fn($o) => !empty($o['writes']))) ]);

	// ---------------------------------------------------------------------------------- the fake service
	$dir = sys_get_temp_dir() . '/qflows-check-ecb-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('ecb', '../../plugins/ECB/tests/EcbTestServer.php', $dir, [ 'ECB_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$base = "http://127.0.0.1:{$port}/";
	$E::$testing = "{$base}ecb/";
	(new \ReflectionProperty($E, 'files'))->setValue(null, []);
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	try {
	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $requests) {
		$requests();
		$exe = $this->runFlow("ecb {$fq}", [ $n('m', 'trigger::manual'), $n('s', $fq, $cfg + [ 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 's'), $e('e2', 's', 'err', 1) ], $vars);
		return [ $exe, $requests() ];
	    };
	    $logOf = function($exe, $prefix) {
		$line = null;
		foreach((array)$exe?->messages() as $l)
		    if (str_starts_with((string)$l['message'], $prefix))
			$line = (string)$l['message'];
		return preg_replace('/ \(\d+ ms\)$/', '', str_replace($prefix, '', (string)$line));
	    };

	    //ECB
	    [ $r1, ] = $step('app::eu-ecb-rates', [ 'operation' => 'rates', 'variable' => 'r' ]);
	    [ $r2, ] = $step('app::eu-ecb-rates', [ 'operation' => 'rates', 'date' => '2026-11-08', 'currencies' => 'ron', 'variable' => 'r' ]);
	    [ $r3, $sent3 ] = $step('app::eu-ecb-rates', [ 'operation' => 'rates', 'date' => '2010-01-05', 'variable' => 'r' ]);
	    [ $r4, ] = $step('app::eu-ecb-rates', [ 'operation' => 'convert', 'amount' => '1 000,50', 'fromCurrency' => 'usd', 'toCurrency' => 'RON', 'decimals' => '2', 'variable' => 'r' ]);
	    [ $r5, ] = $step('app::eu-ecb-rates', [ 'operation' => 'history', 'from' => '2026-11-06', 'to' => '2026-11-11', 'currencies' => 'USD', 'variable' => 'r' ]);
	    [ $r6, ] = $step('app::eu-ecb-rates', [ 'operation' => 'rates', 'currencies' => 'XYZ', 'variable' => 'r' ]);
	    $this->check('ecb: ECB: the latest rates (EUR left out); a Sunday: the Friday before, one currency; an old day: the whole history read; a conversion through the euro; '
		. 'the days between two; a currency the ECB has not: an error', [
		[ '2026-11-12', [ 'USD' => 1.1081, 'RON' => 5.3473 ] ], [ '2026-11-06', [ 'RON' => 5.33 ] ], [ '2010-01-04', true ], [ 1000.5, 4828.06, '2026-11-12' ],
		[ [ '2026-11-06', '2026-11-11' ], [ 'USD' => 1.11 ] ], 'Currencies: the ECB has no rate of XYZ on 2026-11-12' ], [
		[ $r1?->getVariable('r')['date'] ?? null, $r1?->getVariable('r')['rates'] ?? null ], [ $r2?->getVariable('r')['date'] ?? null, $r2?->getVariable('r')['rates'] ?? null ],
		[ $r3?->getVariable('r')['date'] ?? null, in_array('/ecb/eurofxref-hist.xml', array_column($sent3, 'path'), true) ],
		[ $r4?->getVariable('r')['amount'] ?? null, $r4?->getVariable('r')['result'] ?? null, $r4?->getVariable('r')['date'] ?? null ],
		[ array_column($r5?->getVariable('r')['items'] ?? [], 'date'), $r5?->getVariable('r')['items'][1]['rates'] ?? null ], $logOf($r6, 'ECB Exchange Rates rates: ') ]);
	} finally {
	    $E::$testing = null;
	    (new \ReflectionProperty($E, 'files'))->setValue(null, []);
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
