<?php

/*
    the TED plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method of the check command (->check(),
    ->fail(), ->account, ->project, ->runFlow(), ->startServer()), so the core is checked without this plugin (CLD: 2026-12-13T12:00:00+02:00: until 0.99.1039 part of RegionalEU's regionaleu).
      ted    against the fake service tests/TedTestServer.php: the expert query of the filters, a notice made plain in a language, a search's pages, a notice by number in both
             forms, its PDF saved, TED's error; the TED notice trigger (the first check notes today's, then the new ones once, the oldest first); the AI family (public, only
             Download writes)
*/

return [
    'ted' => function() {
	$om = \V::app()->om;
	$T = \plugins\TED\util\Ted::class;
	$TT = \plugins\TED\models\node\NodeTriggerEuTed::class;
	$n = fn($id, $fq, $config = []) => [ 'wfid' => $id, 'isNode' => true, 'parentId' => null, 'fqname' => $fq, 'title' => $id, 'geometry' => [ 'x' => 0, 'y' => 0, 'w' => 120, 'h' => 120 ], 'config' => $config ];
	$e = fn($id, $from, $to, $port = 0) => [ 'wfid' => $id, 'isEdge' => true, 'fromNode' => $from, 'fromPort' => $port, 'toNode' => $to, 'toPort' => 0, 'branch' => null ];

	// ---------------------------------------------------------------------------------- without the service
	$this->check('ted: TED: the expert query of the filters; publication numbers (both forms, leading zeros); countries (two letters, three)', [
	    'FT~"road works" AND buyer-country IN (ROU DEU) AND classification-cpv IN (45233140) AND form-type IN (competition) AND publication-date>=20261101 AND (procedure-type=open) SORT BY publication-date DESC',
	    [ '787856-2026', '787856-2026', null ], [ 'ROU', 'GRC', 'ROU', null ] ], [
	    $T::query([ 'keywords' => [ 'road "works"' ], 'countries' => [ 'ROU', 'DEU' ], 'cpv' => [ '45233140' ], 'kinds' => [ 'competition' ], 'from' => '2026-11-01', 'more' => 'procedure-type=open' ]),
	    [ $T::number('2026/S 219-787856'), $T::number('00787856-2026'), $T::number('nope') ], [ $T::country('ro'), $T::country('EL'), $T::country('ROU'), $T::country('Romania') ] ]);
	$plain = $T::notice([ 'publication-number' => '1-2026', 'notice-title' => [ 'eng' => 'Road works', 'ron' => 'Lucrări de drumuri' ], 'buyer-name' => [ 'ron' => [ 'Primăria X', 'Primăria X' ] ],
	    'publication-date' => '2026-11-12+01:00', 'deadline-receipt-tender-date-lot' => [ '2026-12-15+02:00', '2026-12-10+02:00' ], 'estimated-value-lot' => [ '100.5', '200' ],
	    'estimated-value-cur-lot' => [ 'RON' ], 'classification-cpv' => [ '45233140', '45233140' ], 'description-lot' => [ 'eng' => 'Lot 1' ] ], 'ron');
	$this->check('ted: a TED notice made plain: the title and buyer in the language (else English), the earliest deadline, the lots\' value summed, codes once, More fields', [
	    [ 'Lucrări de drumuri', 'Primăria X', '2026-11-12', '2026-12-10', 300.5, 'RON', [ '45233140' ], [ 'description-lot' => 'Lot 1' ] ], 'Road works' ], [
	    [ $plain['title'], $plain['buyer'], $plain['publicationDate'], $plain['deadline'], $plain['estimatedValue'], $plain['currency'], $plain['cpv'], $plain['fields'] ?? null ],
	    $T::notice([ 'notice-title' => [ 'eng' => 'Road works', 'ron' => 'x' ] ], 'deu')['title'] ]);
	$A = \util\agent\Tools::class;
	$ops = $A::operations('euTed');
	$this->check('ted: the AI family: public (no credential); the tools; only Download writes', [ false, [ 'eu_ted_search', 'eu_ted_get', 'eu_ted_download' ], [ 'eu_ted_download' ] ], [
	    $A::families()['euTed']['credential'] ?? null, array_keys($ops), array_keys(array_filter($ops, fn($o) => !empty($o['writes']))) ]);

	// ---------------------------------------------------------------------------------- the fake service
	$dir = sys_get_temp_dir() . '/qflows-check-ted-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('ted', '../../plugins/TED/tests/TedTestServer.php', $dir, [ 'TED_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$base = "http://127.0.0.1:{$port}/";
	$T::$testing = "{$base}ted/";
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$files = [];
	$wfs = [];
	$started = [];
	try {
	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $requests) {
		$requests();
		$exe = $this->runFlow("ted {$fq}", [ $n('m', 'trigger::manual'), $n('s', $fq, $cfg + [ 'onError' => 'output' ]),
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

	    //TED
	    $notices = [];
	    foreach([ [ '100-2026', '2026-11-10', 'ROU' ], [ '101-2026', '2026-11-11', 'DEU' ], [ '102-2026', '2026-11-11', 'ROU' ], [ '103-2026', '2026-11-12', 'ROU' ] ] as [ $num, $d, $c ])
		$notices[] = [ 'publication-number' => $num, 'publication-date' => "{$d}+01:00", 'buyer-country' => [ $c ], 'notice-title' => [ 'eng' => "Tender {$num}" ], 'buyer-name' => [ 'eng' => [ "Buyer {$c}" ] ],
		    'form-type' => 'competition', 'notice-type' => 'cn-standard' ];
	    file_put_contents("{$dir}/notices.json", json_encode($notices));
	    [ $t1, $sentT ] = $step('app::eu-ted', [ 'operation' => 'search', 'countries' => 'RO', 'from' => '2026-11-01', 'kinds' => [ 'competition' ], 'maxItems' => 2, 'variable' => 't' ]);
	    [ $t2, ] = $step('app::eu-ted', [ 'operation' => 'get', 'number' => '2026/S 220-102', 'variable' => 't' ]);
	    [ $t3, ] = $step('app::eu-ted', [ 'operation' => 'get', 'number' => '999-2026', 'variable' => 't' ]);
	    [ $t4, ] = $step('app::eu-ted', [ 'operation' => 'download', 'number' => '103-2026', 'format' => 'pdf', 'variable' => 't' ]);
	    if ($t4?->getVariable('t')['id'] ?? null)
		$files[] = $t4->getVariable('t')['id'];
	    [ $t5, ] = $step('app::eu-ted', [ 'operation' => 'search', 'query' => 'nosuch=1', 'variable' => 't' ]);
	    [ $t6, ] = $step('app::eu-ted', [ 'operation' => 'search', 'cpv' => '4523', 'variable' => 't' ]);
	    $saved = $t4?->getVariable('t')['id'] ?? null ? (string)$om->findOne('File', [ '_id' => $t4->getVariable('t')['id'] ])?->getContents() : null;
	    $this->check('ted: TED: a search (the buyers\' country, published from, a kind; the newest first, At most 2 of 3, the fields asked); a notice by its OJ number; none: null; '
		. 'its PDF saved; TED\'s error said; a CPV code of the wrong shape refused', [
		[ [ '103-2026', '102-2026' ], 3, true, 'ACTIVE', true ], [ '102-2026', 'Tender 102-2026', 'Buyer ROU' ], [ null, 'TED has no notice 999-2026' ],
		[ 'ted-103-2026.pdf', "%PDF-1.4\nnotice 103-2026\n%%EOF" ], 'TED answered HTTP 400: Unknown search field \'nosuch\' found in expert query', 'CPV codes: not a CPV code (8 digits): `4523`' ], [
		[ array_column($t1?->getVariable('t')['items'] ?? [], 'publicationNumber'), $t1?->getVariable('t')['total'] ?? null, $t1?->getVariable('t')['truncated'] ?? null,
		    $sentT[0]['body']['scope'] ?? null, in_array('notice-title', (array)($sentT[0]['body']['fields'] ?? []), true) ],
		[ $t2?->getVariable('t')['publicationNumber'] ?? null, $t2?->getVariable('t')['title'] ?? null, $t2?->getVariable('t')['buyer'] ?? null ],
		[ $t3?->getVariable('t'), $logOf($t3, 'TED Tenders get: ') ], [ $t4?->getVariable('t')['filename'] ?? null, $saved ], $logOf($t5, 'TED Tenders search: '), $logOf($t6, 'TED Tenders search: ') ]);

	    //the TED notice trigger
	    $wf = $this->workflow('ted ted', [ $n('t', 'trigger::eu-ted-notice', [ 'countries' => 'RO', 'kinds' => [ 'competition' ], 'runs' => 'each', 'variable' => 'notice',
		'mode' => 'interval', 'every' => 1, 'every_unit' => 'hours' ]), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ notice.publicationNumber }}' ]), $e('e1', 't', 's') ]);
	    $this->check('ted: TED notice: the workflow is valid', true, $wf->validates());
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $node = $wf->nodes['t'];
	    [ $d0, $none ] = $TT::check($wf, $node, [], '2026-11-11');
	    $notices[] = [ 'publication-number' => '104-2026', 'publication-date' => '2026-11-12+01:00', 'buyer-country' => [ 'ROU' ], 'notice-title' => [ 'eng' => 'Tender 104-2026' ] ];
	    $notices[] = [ 'publication-number' => '105-2026', 'publication-date' => '2026-11-12+01:00', 'buyer-country' => [ 'DEU' ], 'notice-title' => [ 'eng' => 'Tender 105-2026' ] ];
	    file_put_contents("{$dir}/notices.json", json_encode($notices));
	    [ $d1, $first ] = $TT::check($wf, $node, $d0, '2026-11-12');
	    [ $d2, $second ] = $TT::check($wf, $node, $d1, '2026-11-12');
	    $started = array_merge($started, $first, $second);
	    $this->check('ted: TED notice: the first check notes the notices published since its day (102, 103); then the new ones of the filters once (104; not 105: DEU); '
		. 'checked again: none; since moves to the newest day, seen keeps its notices', [
		[ [], [ '102-2026', '103-2026' ], [ '104-2026' ], [], '2026-11-12', [ '103-2026', '104-2026' ] ] ], [
		[ $none, array_column($d0['seen'] ?? [], 0), array_map(fn($x) => $x->getVariable('notice')['publicationNumber'] ?? null, $first), $second, $d2['since'] ?? null, array_column($d2['seen'] ?? [], 0) ] ]);
	    $now = $TT::startNow($wf, $node);
	    $started = array_merge($started, $now['executions'] ?? []);
	    $this->check('ted: TED notice: Run in the designer: the newest notice the filters find', 'Run with the newest notice: 104-2026 Tender 104-2026', $now['message'] ?? null);
	} finally {
	    $T::$testing = null;
	    foreach($started as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf)
		\models\TriggerState::beforeWorkflowDelete($wf);
	    foreach($files as $f)
		$om->findOne('File', [ '_id' => $f ])?->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
