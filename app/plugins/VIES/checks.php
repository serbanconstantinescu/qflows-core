<?php

/*
    the VIES plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method of the check command (->check(),
    ->fail(), ->account, ->project, ->runFlow(), ->startServer()), so the core is checked without this plugin (CLD: 2026-12-13T12:00:00+02:00: until 0.99.1039 part of RegionalEU's regionaleu).
      vies   against the fake service tests/ViesTestServer.php: VAT numbers split and their shapes (prefixes, GR as EL, a default country), VIES (valid with a consultation
             number, not valid, a state's register not answering: not an error, a busy VIES asked again, the requester refused, the trader matched; the status), the AI family
             (public, none writes)
*/

return [
    'vies' => function() {
	$V = \plugins\VIES\util\Vies::class;
	$n = fn($id, $fq, $config = []) => [ 'wfid' => $id, 'isNode' => true, 'parentId' => null, 'fqname' => $fq, 'title' => $id, 'geometry' => [ 'x' => 0, 'y' => 0, 'w' => 120, 'h' => 120 ], 'config' => $config ];
	$e = fn($id, $from, $to, $port = 0) => [ 'wfid' => $id, 'isEdge' => true, 'fromNode' => $from, 'fromPort' => $port, 'toNode' => $to, 'toPort' => 0, 'branch' => null ];

	// ---------------------------------------------------------------------------------- without the service
	$this->check('vies: VAT numbers: a prefix, spaces and dots, GR as EL, the default country, a Dutch B, the wrong shape, not a VIES country', [
	    [ 'RO', '14399840' ], [ 'EL', '094014201' ], [ 'RO', '14399840' ], [ 'NL', '004495445B01' ], null, null ], [
	    $V::split('ro 1439.9840'), $V::split('GR094014201'), $V::split('14399840', 'RO'), $V::split('NL 0044 95445 B01'), $V::split('DE12345'), $V::split('US123456789') ]);
	$A = \util\agent\Tools::class;
	$ops = $A::operations('euVies');
	$this->check('vies: the AI family: public (no credential); the tools; none writes', [ false, [ 'eu_vies_check', 'eu_vies_status' ], [] ], [
	    $A::families()['euVies']['credential'] ?? null, array_keys($ops), array_keys(array_filter($ops, fn($o) => !empty($o['writes']))) ]);

	// ---------------------------------------------------------------------------------- the fake service
	$dir = sys_get_temp_dir() . '/qflows-check-vies-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('vies', '../../plugins/VIES/tests/ViesTestServer.php', $dir, [ 'VIES_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$base = "http://127.0.0.1:{$port}/";
	$V::$testing = "{$base}vies/";
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	try {
	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $requests) {
		$requests();
		$exe = $this->runFlow("vies {$fq}", [ $n('m', 'trigger::manual'), $n('s', $fq, $cfg + [ 'onError' => 'output' ]),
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

	    //VIES
	    file_put_contents("{$dir}/busy.json", '1');
	    [ $v1, $sent ] = $step('app::eu-vies', [ 'operation' => 'check', 'numbers' => 'RO14399840', 'requester' => 'RO 14399840', 'traderName' => 'Dante International', 'variable' => 'v' ]);
	    [ $v2, ] = $step('app::eu-vies', [ 'operation' => 'check', 'numbers' => [ '14399840', [ 'vat' => 'DE811115368' ], 'RO123', 'nonsense' ], 'country' => 'RO', 'variable' => 'v' ]);
	    [ $v3, ] = $step('app::eu-vies', [ 'operation' => 'check', 'numbers' => 'xx, yy', 'variable' => 'v' ]);
	    [ $v4, ] = $step('app::eu-vies', [ 'operation' => 'check', 'numbers' => 'RO14399840', 'requester' => 'RO000', 'variable' => 'v' ]);
	    [ $v5, ] = $step('app::eu-vies', [ 'operation' => 'status', 'variable' => 'v' ]);
	    $first = $v1?->getVariable('v')['first'] ?? [];
	    $this->check('vies: VIES: valid (a busy VIES asked again), its name and address, the consultation number with a requester, the name matched; several (a default country, an object): '
		. 'one not valid, one state not answering (not an error), the texts not VAT numbers; none valid: an error; a wrong requester: an error; the status', [
		[ 2, true, 'DANTE INTERNATIONAL SA', "STR. GARA HERĂSTRĂU Nr. 6", 'WAPIAAAA-check', [ 'name' => true ], 'RO', '14399840' ],
		[ 3, false, [ true, null, false ], [ 'DE811115368' ], [ 'nonsense' ], 'MS_UNAVAILABLE' ], 'error', 'VIES: the requester\'s country or VAT number is not valid',
		[ true, [ 'DE' ], 'VIES answers, not available: DE' ] ], [
		[ count(array_filter($sent, fn($r) => $r['path'] === '/vies/check-vat-number')), $first['valid'] ?? null, $first['name'] ?? null, $first['address'] ?? null, $first['consultationNumber'] ?? null,
		    $first['match'] ?? null, $sent[0]['body']['requesterMemberStateCode'] ?? null, $sent[0]['body']['requesterNumber'] ?? null ],
		[ $v2?->getVariable('v')['count'] ?? null, $v2?->getVariable('v')['valid'] ?? null, array_column($v2?->getVariable('v')['items'] ?? [], 'valid'), $v2?->getVariable('v')['unavailable'] ?? null,
		    $v2?->getVariable('v')['invalid'] ?? null, $v2?->getVariable('v')['items'][1]['error'] ?? null ], $v3?->getVariable('route'), $logOf($v4, 'VIES VAT Check check: '),
		[ $v5?->getVariable('v')['available'] ?? null, $v5?->getVariable('v')['unavailable'] ?? null, $logOf($v5, 'VIES VAT Check status: ') ] ]);
	} finally {
	    $V::$testing = null;
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
