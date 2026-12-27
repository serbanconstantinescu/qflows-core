<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the Fortinet plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a
    method of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->workflow(), ->startServer(), self::logLine()), against the fake server in tests/, so
    the core is checked without this plugin
*/

return [
    //FortiGate against a fake FortiOS (tests/FortiGateTestServer.php; plugins\Fortinet\util\FortiGate::$testing: http, no address guard): the client (the token, the VDOM, FortiOS's
    //errors named), the credential's test, the steps' requests (blocking and unblocking IPs: done already is fine; a subnet from a CIDR; bans with their expiry; a policy
    //disabled; the configuration backup in Files), the event trigger (its FortiOS CLI; a stitch's webhook starts a run, a wrong secret does not)
    'fortigate' => function() {
	$F = \plugins\Fortinet\util\FortiGate::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$A = \plugins\Fortinet\models\node\NodeAppFgtAddresses::class;
	$thrown = function(\Closure $f) {
	    try {
		$f();
		return 'no error';
	    } catch (\Throwable $e) {
		return $e->getMessage();
	    }
	};
	$this->check('fortigate: an address without /api; a subnet from an IP, a CIDR, "ip mask"; a bad one refused; FortiOS\'s error numbers named', [
	    'https://fw:8443', '10.1.2.3 255.255.255.255', '10.1.2.0 255.255.255.0', '10.1.0.0 255.255.0.0', true, 'HTTP status 500: an object of that name already exists (-5)' ], [
	    $F::baseUrl('https://fw:8443/api/v2/'), $A::subnet('10.1.2.3'), $A::subnet('10.1.2.0/24'), $A::subnet('10.1.0.0 255.255.0.0'),
	    str_contains($thrown(fn() => $A::subnet('10.1.2.0/33')), 'not a subnet'), $F::errorText([ 'status' => 'error', 'http_status' => 500, 'error' => -5 ], 500) ]);
	$this->check('fortigate: IPs from text or a list of objects (srcip), checked; one not an IP refused', [ [ '198.51.100.1', '2001:db8::1' ], [ '192.0.2.5' ], true ], [
	    \util\Ip::addresses("198.51.100.1, 2001:db8::1\n198.51.100.1", 'IPs'), \util\Ip::addresses([ [ 'srcip' => '192.0.2.5' ] ], 'IPs'),
	    str_contains($thrown(fn() => \util\Ip::addresses('1.2.3.4; evil.example', 'IPs')), 'not an IP address: `evil.example`') ]);

	$dir = sys_get_temp_dir() . '/qflows-check-fgt-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('fortigate', '../../plugins/Fortinet/tests/FortiGateTestServer.php', $dir, [ 'FGT_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$F::$testing = true;
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$objects = fn() => json_decode((string)@file_get_contents("{$dir}/objects.json"), true);
	$creds = [];
	$files = [];
	$wfs = [];
	$runs = [];
	try {
	    $make = function($token, $vdom = '') use ($om, $port, &$creds) {
		$c = $om->create('CredentialFortiGate', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: FortiGate ' . uniqid(),
		    'serverUrl' => "https://127.0.0.1:{$port}", 'apiToken' => $token, 'vdom' => $vdom ]);
		if (!$c->validates() || !$c->save()) {
		    $this->fail('fortigate: the credential was not saved: ' . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		$c->serverUrl = "http://127.0.0.1:{$port}";
		$c->save([ 'validate' => false ]);
		return $om->findById('CredentialFortiGate', (string)$c->_id);
	    };
	    $cred = $make('fgtoken', 'root');
	    $wrong = $make('nope');
	    if (!$cred || !$wrong)
		return;
	    $bad = $om->create('CredentialFortiGate', [ 'name' => 'x', 'serverUrl' => 'http://fw', 'apiToken' => 't', 'vdom' => 'a b' ]);
	    $bad->validates();
	    $requests();
	    $this->check('fortigate: the form (https, a VDOM name); Test: the firewall, the token as Bearer, the VDOM; a wrong token: said so', [
		[ 'serverUrl', 'vdom' ], 'connected to FGT-HQ (FortiGate 100F), FortiOS v7.4.4 build 2662, serial FG100FTK20000001, VDOM root', 'root', true ], [
		array_values(array_intersect([ 'serverUrl', 'vdom' ], array_keys((array)$bad->errors()))), $cred->test(), $requests()[0]['query']['vdom'] ?? null,
		str_contains($thrown(fn() => $wrong->test()), 'the API token is refused') ]);

	    $id = (string)$cred->_id;
	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $id, $requests) {
		$requests();
		$exe = $this->runFlow("fgt {$fq}", [ $n('m', 'trigger::manual'), $n('f', $fq, $cfg + [ 'credential' => $id, 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 'f'), $e('e2', 'f', 'err', 1) ], $vars);
		return [ $exe, array_map(fn($r) => $r['method'] . ' ' . $r['path'], $requests()) ];
	    };
	    [ $exe, $sent ] = $step('app::fgt-addresses', [ 'operation' => 'block', 'ips' => '{{ ips }}', 'group' => 'Blocked', 'comment' => 'IOC' ],
		[ 'ips' => [ '203.0.113.9', '2001:db8::66' ] ]);
	    $o = $objects();
	    [ $again, ] = $step('app::fgt-addresses', [ 'operation' => 'block', 'ips' => '203.0.113.9', 'group' => 'Blocked' ]);
	    $this->check('fortigate: block: an address per IP (IPv6 in address6; one that exists kept), each in the group (v4 / v6); blocking again: fine', [
		'end', [ 'POST /api/v2/cmdb/firewall/address', 'POST /api/v2/cmdb/firewall/addrgrp/Blocked/member', 'POST /api/v2/cmdb/firewall/address6', 'POST /api/v2/cmdb/firewall/addrgrp6/Blocked/member' ],
		[ 'r22-block-203.0.113.9' ], [ 'r22-block-2001:db8::66' ], '2001:db8::66/128', 2, 'end' ], [
		$exe?->state, $sent, $o['addrgrp']['Blocked'] ?? null, $o['addrgrp6']['Blocked'] ?? null, $o['address6']['r22-block-2001:db8::66']['ip6'] ?? null,
		$exe?->getVariable('addresses')['count'] ?? null, $again?->state ]);
	    [ $exe, $sent ] = $step('app::fgt-addresses', [ 'operation' => 'unblock', 'ips' => '203.0.113.9, 198.51.100.200', 'group' => 'Blocked', 'deleteAddress' => true ]);
	    $o = $objects();
	    $this->check('fortigate: unblock: out of the group and deleted; one never blocked: fine', [ 'end', [], false ],
		[ $exe?->state, $o['addrgrp']['Blocked'] ?? null, isset($o['address']['r22-block-203.0.113.9']) ]);
	    [ $exe, ] = $step('app::fgt-addresses', [ 'operation' => 'create', 'name' => 'Office LAN', 'addrType' => 'ipmask', 'value' => '10.20.0.0/16', 'comment' => 'HQ' ]);
	    [ $dup, ] = $step('app::fgt-addresses', [ 'operation' => 'create', 'name' => 'Office LAN', 'addrType' => 'ipmask', 'value' => '10.20.0.0/16' ]);
	    [ $list, $sent ] = $step('app::fgt-addresses', [ 'operation' => 'list', 'contains' => 'office' ]);
	    $this->check('fortigate: create a subnet from a CIDR; again: the error output named; list: the name filter, the VDOM', [
		'10.20.0.0 255.255.0.0', 'error', true, [ 'Office LAN' ] ], [
		$objects()['address']['Office LAN']['subnet'] ?? null, $dup?->getVariable('route'), str_contains((string)self::logLine($dup, 'FortiGate Addresses create: '), 'already exists (-5)'),
		array_column($list?->getVariable('addresses')['items'] ?? [], 'name') ]);
	    [ $exe, ] = $step('app::fgt-banned', [ 'operation' => 'ban', 'ips' => '192.0.2.44', 'minutes' => 30 ]);
	    $this->check('fortigate: ban: the IP for 30 minutes (expiry in seconds)', [ 'end', [ '192.0.2.44' => 1800 ] ], [ $exe?->state, $objects()['banned'] ?? null ]);
	    [ $exe, ] = $step('app::fgt-banned', [ 'operation' => 'unban', 'ips' => '192.0.2.44' ]);
	    $this->check('fortigate: unban', [], $objects()['banned'] ?? null);
	    [ $exe, ] = $step('app::fgt-policies', [ 'operation' => 'disable', 'policyId' => '{{ 7 }}' ]);
	    [ $nan, ] = $step('app::fgt-policies', [ 'operation' => 'disable', 'policyId' => 'seven' ]);
	    $this->check('fortigate: a policy disabled; a policy ID that is not a number: the error output', [ 'disable', 'error' ], [ $objects()['policy'][7]['status'] ?? null, $nan?->getVariable('route') ]);
	    [ $exe, ] = $step('app::fgt-system', [ 'operation' => 'backup', 'variable' => 'bk' ]);
	    $bk = $exe?->getVariable('bk');
	    $file = !empty($bk['id']) ? $om->findOne('File', [ '_id' => $bk['id'] ]) : null;
	    if ($file)
		$files[] = $file;
	    $this->check('fortigate: the configuration backup in Files (<hostname>-<time>.txt)', [ 'end', true, true ],
		[ $exe?->state, (bool)preg_match('/^FGT-HQ-\d{8}-\d{6}\.txt$/', (string)($bk['filename'] ?? '')), $file && str_starts_with($file->getContents(), '#config-version=FG100F') ]);
	    [ $exe, ] = $step('app::fgt-api', [ 'method' => 'GET', 'path' => '/api/v2/cmdb/firewall/policy', 'variable' => 'raw' ]);
	    [ $err, ] = $step('app::fgt-api', [ 'method' => 'GET', 'path' => '/api/v2/../../etc/passwd' ]);
	    $this->check('fortigate: API: the whole answer; a path outside the API refused', [ 'success', 'Deny blocked', 'error' ],
		[ $exe?->getVariable('raw')['status'] ?? null, $exe?->getVariable('raw')['results'][0]['name'] ?? null, $err?->getVariable('route') ]);

	    //CLD: 2026-12-27T21:00:00+02:00: the firmware: what is offered, the path, one version installed after a backup, never twice, the wait until the firewall is back
	    $W = \plugins\Fortinet\models\node\NodeAppFgtFirmware::class;
	    $row = fn($a, $b) => [ 'from' => array_combine([ 'major', 'minor', 'patch' ], explode('.', $a)), 'to' => array_combine([ 'major', 'minor', 'patch' ], explode('.', $b)) ];
	    $table = [ $row('6.0.13', '6.2.10'), $row('6.2.10', '6.4.8'), $row('6.4.8', '7.0.5'), $row('6.0.13', '6.0.14'), $row('6.0.14', '6.2.10'), $row('7.0.5', '6.0.13') ];
	    $this->check('fortigate: firmware: the fewest versions of the table, never past the target; none: null; versions read from texts', [ [ '6.2.10', '6.4.8', '7.0.5' ], [ '6.0.14' ], null, null, [], '7.4.10', true, true ], [
		$W::pathOf($table, '6.0.13', '7.0.5'), $W::pathOf($table, '6.0.13', '6.0.14'), $W::pathOf($table, '7.0.5', '6.0.13'), $W::pathOf($table, '6.0.13', '7.0.6'), $W::pathOf($table, '7.0.5', '7.0.5'),
		$W::version('v7.4.10 build2795', 'x'), str_contains($thrown(fn() => $W::version('7.4', 'x')), 'not a FortiOS version'), str_contains($thrown(fn() => $W::version('7.4.8.1', 'x')), 'not a FortiOS version') ]);
	    $fw = function(array $more) use ($dir) {
		file_put_contents("{$dir}/fw.json", json_encode($more));
	    };
	    $fwNow = fn() => json_decode((string)@file_get_contents("{$dir}/fw.json"), true);
	    $firm = fn(array $cfg, $vars = []) => $step('app::fgt-firmware', $cfg + [ 'variable' => 'fw' ], $vars);
	    $posts = fn(array $sent) => array_values(array_filter($sent, fn($r) => str_starts_with($r, 'POST')));
	    $keep = function($exe) use ($om, &$files) {
		$f = ($id = $exe?->getVariable('fw')['backup']['id'] ?? null) ? $om->findOne('File', [ '_id' => $id ]) : null;
		if ($f)
		    $files[] = $f;
		return (bool)$f;
	    };
	    $fw([ 'version' => '7.4.4' ]);
	    [ $exe, ] = $firm([ 'operation' => 'check' ]);
	    $r = $exe?->getVariable('fw');
	    $fw([ 'version' => '7.6.2' ]);
	    [ $top, ] = $firm([ 'operation' => 'check' ]);
	    $this->check('fortigate: firmware: check: the newer versions, the newest first, that of the branch; on the newest: none', [ 'FGT-HQ', '7.4.4', false, '7.6.2', '7.4.8', [ '7.6.2', '7.4.8', '7.4.6' ], 'IMG762', true, null ], [
		$r['hostname'] ?? null, $r['current'] ?? null, $r['up_to_date'] ?? null, $r['latest'] ?? null, $r['latest_in_branch'] ?? null, array_column($r['available'] ?? [], 'version'), $r['available'][0]['id'] ?? null,
		$top?->getVariable('fw')['up_to_date'] ?? null, $top?->getVariable('fw')['latest'] ?? null ]);
	    $fw([ 'version' => '7.4.4' ]);
	    [ $branch, ] = $firm([ 'operation' => 'path' ]);
	    [ $latest, ] = $firm([ 'operation' => 'path', 'target' => 'latest' ]);
	    [ $none, ] = $firm([ 'operation' => 'path', 'target' => 'version', 'targetVersion' => '7.4.7' ]);
	    [ $down, ] = $firm([ 'operation' => 'path', 'target' => 'version', 'targetVersion' => '7.2.10' ]);
	    [ $same, ] = $firm([ 'operation' => 'path', 'target' => 'version', 'targetVersion' => 'v7.4.4' ]);
	    $this->check('fortigate: firmware: path: to the branch\'s newest, to the newest; no way, older: the error output; there already: none', [ [ '7.4.6', '7.4.8' ], '7.4.6', [ '7.4.6', '7.4.8', '7.6.2' ], 'error', 'error', [ true, null, 0 ] ], [
		array_column($branch?->getVariable('fw')['steps'] ?? [], 'version'), $branch?->getVariable('fw')['next'] ?? null, array_column($latest?->getVariable('fw')['steps'] ?? [], 'version'),
		$none?->getVariable('route'), $down?->getVariable('route'), array_values(array_intersect_key($same?->getVariable('fw') ?? [], [ 'up_to_date' => 1, 'next' => 1, 'count' => 1 ])) ]);

	    //refused before anything is sent
	    $refused = [];
	    foreach([ '7.4.8', '7.2.10', '7.6.9', 'latest', '' ] as $to) {
		[ $exe, $sent ] = $firm([ 'operation' => 'upgrade', 'version' => '{{ to }}' ], [ 'to' => $to ]);
		$refused[] = [ $exe?->getVariable('route'), $posts($sent) ];
	    }
	    file_put_contents("{$dir}/nobackup", '1');
	    [ $exe, $sent ] = $firm([ 'operation' => 'upgrade', 'version' => '7.4.6' ]);
	    unlink("{$dir}/nobackup");
	    $refused[] = [ $exe?->getVariable('route'), $posts($sent) ];
	    $this->check('fortigate: firmware: upgrade refused, nothing sent: a version skipped, an older one, one not offered, not a version, empty; without a backup', array_merge(array_fill(0, 5, [ 'error', [] ]),
		[ [ 'error', [ 'POST /api/v2/monitor/system/config/backup' ] ] ]), $refused);

	    $fw([ 'version' => '7.4.4', 'members' => 2 ]);
	    [ $exe, $sent ] = $firm([ 'operation' => 'upgrade', 'version' => '7.4.6', 'params' => '{"filename": "other", "source": "upload"}' ]);
	    $r = $exe?->getVariable('fw');
	    $this->check('fortigate: firmware: upgrade: the backup, then the image of that version (Other parameters do not change it)', [ 'end', [ 'POST /api/v2/monitor/system/config/backup', 'POST /api/v2/monitor/system/firmware/upgrade' ],
		[ '7.4.4', '7.4.6', true, true, 2 ], true, '7.4.6' ], [ $exe?->state, $posts($sent), [ $r['from'] ?? null, $r['to'] ?? null, $r['started'] ?? null, $r['confirmed'] ?? null, $r['ha_members'] ?? null ], $keep($exe), $fwNow()['next'] ?? null ]);

	    //the wait: refused twice while it restarts, then the new version, the cluster complete
	    $fw([ 'version' => '7.4.4', 'next' => '7.4.6', 'down' => 1, 'members' => 1 ]);
	    [ $exe, ] = $firm([ 'operation' => 'wait', 'version' => '7.4.6', 'haMembers' => '{{ 2 }}', 'waitMinutes' => 10 ]);
	    $wake = function($exe) use ($om) {
		$exe->save();
		$x = $om->findOne('WfExecution', [ '_id' => $exe->_id ]);
		$left = (int)(string)$x->__nodes['f']->resume_at - (int)(microtime(true) * 1000);
		$x->__nodes['f']->resume_at = new \MongoDB\BSON\UTCDateTime((int)(microtime(true) * 1000) - 1000);
		$x->run();
		return [ $x, $left ];
	    };
	    $states = [ $exe?->state ];
	    [ $exe, $left ] = $wake($exe);
	    $states[] = $exe->state;
	    $one = (string)self::logLine($exe, 'FortiGate Firmware: waiting');
	    $fw([ 'members' => 2 ] + $fwNow());
	    [ $exe, ] = $wake($exe);
	    $states[] = $exe->state;
	    $this->check('fortigate: firmware: wait: asleep a minute at a time while it restarts and until the cluster is complete, then the result', [ [ 'sleep', 'sleep', 'end' ], true, true, [ '7.4.6', 2 ] ], [ $states, $left > 50000 && $left <= 60000,
		str_contains($one, '1 of 2 HA members'), [ $exe->getVariable('fw')['current'] ?? null, $exe->getVariable('fw')['ha_members'] ?? null ] ]);
	    //the time is over
	    $fw([ 'version' => '7.4.4' ]);
	    [ $exe, ] = $firm([ 'operation' => 'wait', 'version' => '7.4.6', 'waitMinutes' => 1 ]);
	    $exe->__nodes['f']->waiting = [ 'until' => 1000 ] + $exe->__nodes['f']->waiting;
	    [ $exe, ] = $wake($exe);
	    $this->check('fortigate: firmware: wait: still on the old version at the end: the error output, says so; nothing kept for the next visit', [ 'end', 'error', true, null ],
		[ $exe->state, $exe->getVariable('route'), str_contains((string)self::logLine($exe, 'FortiGate Firmware wait: '), 'not on 7.4.6 after'), $exe->__nodes['f']->waiting ]);

	    [ $exe, $sent ] = $firm([ 'operation' => 'upgrade', 'version' => '7.4.4' ]);
	    $this->check('fortigate: firmware: upgrade: on that version already: nothing sent', [ 'end', [], false ], [ $exe?->state, $posts($sent), $exe?->getVariable('fw')['started'] ?? null ]);
	    $fw([ 'version' => '7.4.4', 'drop' => true ]);
	    [ $exe, $sent ] = $firm([ 'operation' => 'upgrade', 'version' => '7.4.6' ]);
	    $this->check('fortigate: firmware: upgrade: the answer lost: taken as started, not confirmed, sent once', [ 'end', true, false, 1, true ], [ $exe?->state, $exe?->getVariable('fw')['started'] ?? null, $exe?->getVariable('fw')['confirmed'] ?? null,
		count(array_filter($sent, fn($x) => str_ends_with($x, '/firmware/upgrade'))), $keep($exe) ]);
	    $ops = \util\agent\Tools::operations('fortigate');
	    $this->check('fortigate: firmware: no Retry on failure; AI tools: check, path (read), upgrade (changes something), not wait', [ false, false, false, true, false ], [ $W::canRetry(), $ops['fgt_firmware_check']['writes'] ?? null,
		$ops['fgt_firmware_path']['writes'] ?? null, $ops['fgt_firmware_upgrade']['writes'] ?? null, isset($ops['fgt_firmware_wait']) ]);
	    @unlink("{$dir}/fw.json");

	    //the event trigger: its CLI, a stitch's webhook
	    $init = \plugins\Fortinet\models\node\NodeTriggerFortiGate::initConfig();
	    $host = (string)parse_url($init['url'], PHP_URL_HOST);
	    $this->check('fortigate: event: the CLI makes the webhook action: the URI without scheme, the port, %%log%%, the secret as Bearer', [ true, true, true, true ], [
		str_contains($init['setup'], 'set uri "' . $host . '/trigger/fortigate/' . $init['token'] . '"'), str_contains($init['setup'], 'set port ' . ((int)(parse_url($init['url'], PHP_URL_PORT) ?: 443))),
		str_contains($init['setup'], 'set http-body "%%log%%"'), str_contains($init['setup'], 'set value "Bearer ' . $init['secret'] . '"') ]);
	    $wf = $this->workflow('fgt event', [ $n('t', 'trigger::fortigate', $init + [ 'variable' => 'ev' ]), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ ev.logid }}' ]), $e('e1', 't', 's') ]);
	    $this->check('fortigate: event: the workflow is valid; the secret and setup kept', [ true, $init['secret'], $init['setup'] ],
		[ $wf->validates(), $wf->nodes['t']['config']['secret'] ?? null, $wf->nodes['t']['config']['setup'] ?? null ]);
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $version = $om->create('WfVersion', [ 'aid' => $wf->aid, 'project' => $wf->project, 'wf' => $wf->_id, 'number' => 1, 'name' => (string)$wf->name, 'nodes' => $wf->nodes ]);
	    $version->save();
	    $wf->version = $version->_id;
	    $wf->status = \models\Workflow::PUBLISHED;
	    $wf->save();
	    $post = function($secret) use ($init, $host) {
		$ch = curl_init($init['url']);
		curl_setopt_array($ch, [ CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode([ 'logid' => '0100032002', 'type' => 'event', 'subtype' => 'system', 'srcip' => '198.51.100.7',
		    'msg' => 'Administrator login failed' ]), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
		    CURLOPT_HTTPHEADER => [ 'Content-Type: application/json', 'Authorization: Bearer ' . $secret ], CURLOPT_RESOLVE => [ "{$host}:443:127.0.0.1" ],
		    CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0 ]);
		$answer = json_decode((string)curl_exec($ch), true);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return [ $status, $answer ];
	    };
	    [ $status ] = $post('wrong');
	    if ($status === 0) {
		echo "  skipped: the event trigger's address (this installation's web server cannot be reached from here)\n";
	    } else {
		[ $ok, $answer ] = $post($init['secret']);
		$runs = iterator_to_array($om->find('WfExecution', [ 'wf' => $wf->_id, 'trigger' => 'fortigate' ]), false);
		$this->check('fortigate: event: a wrong secret refused; the stitch\'s log starts one run with its fields', [ 401, 200, 1, '0100032002', '198.51.100.7', true ],
		    [ $status, $ok, count($runs), $runs[0]?->getVariable('ev')['logid'] ?? null, $runs[0]?->getVariable('ev')['srcip'] ?? null, isset($runs[0]?->getVariable('ev')['received_at']) ]);
	    }
	} finally {
	    $F::$testing = false;
	    foreach($runs as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf)
		foreach($om->find('WfVersion', [ 'wf' => $wf->_id ]) as $v)
		    $v->delete();
	    foreach($files as $f)
		$f->delete();
	    foreach($creds as $c)
		$c->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
    //CLD: 2026-12-20T12:00:00+02:00: FortiSIEM against a fake Supervisor (tests/FortiSiemTestServer.php; plugins\Fortinet\util\FortiSiem::$testing: http, no address guard): the client
    //(Basic as <organization>/<user>, answers as JSON, XML or text, the watch list API's Failed), the credential's test, the steps' requests (incidents filtered, cleared, ticketed;
    //an event query submitted, polled and read; CMDB lists from XML; watch list values added, removed, disabled), the incident trigger (the first check sets the floor, a new
    //incident starts one run, one below the severity none), the notification trigger (its XML read; Basic; another status ignored)
    'fortisiem' => function() {
	$F = \plugins\Fortinet\util\FortiSiem::class;
	$I = \plugins\Fortinet\models\node\NodeAppFsmIncidents::class;
	$E = \plugins\Fortinet\models\node\NodeAppFsmEvents::class;
	$T = \plugins\Fortinet\models\node\NodeTriggerFortiSiem::class;
	$P = \plugins\Fortinet\models\node\NodeTriggerFortiSiemIncident::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$thrown = function(\Closure $f) {
	    try {
		$f();
		return 'no error';
	    } catch (\Throwable $e) {
		return $e->getMessage();
	    }
	};
	$sample = '<?xml version="1.0"?><incident incidentId="114780" ruleType="PH_RULE_BRUTE_FORCE" severity="HIGH" repeatCount="3" organization="Super" status="New">'
	    . '<name>Brute force</name><description>Many failed logons</description><displayTime>Dec 20 2026 10:00:00</displayTime><incidentSource><entry attribute="srcIpAddr" name="Source IP">198.51.100.7</entry></incidentSource>'
	    . '<incidentTarget><entry attribute="hostName" name="Host Name">web01</entry></incidentTarget><incidentDetails><entry attribute="count" name="Count">12</entry></incidentDetails>'
	    . '<affectedBizSrvc>Web</affectedBizSrvc><identityLocation/></incident>';
	$note = $T::notification($sample);
	$this->check('fortisiem: an address without /phoenix; the user <org>/<user> (super when empty); times from ms, s and text; XML elements found anywhere; an error code named; the query XML escaped', [
	    'https://siem:8443', 'super/admin', 'ACME/ops', 1700000000000, 1700000000000, true, [ 'a', 'b' ], 'error 255: bad query', true ], [
	    $F::baseUrl('https://siem:8443/phoenix/rest/'), $F::user((object)[ 'organization' => '', 'username' => 'admin' ]), $F::user((object)[ 'organization' => 'ACME', 'username' => 'ops' ]),
	    $F::ms('1700000000', 'x'), $F::ms(1700000000000, 'x'), str_contains($thrown(fn() => $F::ms('soon-ish', 'From')), 'not a date'),
	    array_column($F::find(\util\Xml::toArray('<r><x><d><name>a</name></d><d><name>b</name></d></x></r>'), 'd'), 'name'),
	    $E::xmlError(\util\Xml::toArray('<response><result><error code="255"><description>bad query</description></error></result></response>')),
	    str_contains($E::queryXml('user = "a&b"', [ 'user' ], 0, 1000), '<SingleEvtConstr>user = &quot;a&amp;b&quot;</SingleEvtConstr>') ]);
	$this->check('fortisiem: a notification\'s XML: attributes, source / target / details by attribute', [ 114780, 'New', 'Brute force', [ 'srcIpAddr' => '198.51.100.7' ], [ 'hostName' => 'web01' ], 3 ],
	    [ $note['incidentId'] ?? null, $note['status'] ?? null, $note['name'] ?? null, $note['source'] ?? null, $note['target'] ?? null, $note['repeatCount'] ?? null ]);
	$m = $I::matcher([ 'minSeverity' => 5, 'eventTypes' => '', 'contains' => 'web01', 'organizations' => 'super' ]);
	$this->check('fortisiem: the incident filters: severity, text, organization', [ true, false, false ], [
	    $m([ 'eventSeverity' => 10, 'incidentTarget' => 'hostName:web01,', 'customer' => 'Super' ]), $m([ 'eventSeverity' => 4, 'incidentTarget' => 'hostName:web01,', 'customer' => 'Super' ]),
	    $m([ 'eventSeverity' => 10, 'incidentTarget' => 'hostName:web01,', 'customer' => 'ACME' ]) ]);

	$dir = sys_get_temp_dir() . '/qflows-check-fsm-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('fortisiem', '../../plugins/Fortinet/tests/FortiSiemTestServer.php', $dir, [ 'FSM_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$F::$testing = true;
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$state = fn() => json_decode((string)@file_get_contents("{$dir}/state.json"), true);
	$creds = [];
	$wfs = [];
	$runs = [];
	try {
	    $make = function($password) use ($om, $port, &$creds) {
		$c = $om->create('CredentialFortiSiem', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: FortiSIEM ' . uniqid(),
		    'serverUrl' => "https://127.0.0.1:{$port}", 'organization' => 'super', 'username' => 'admin', 'password' => $password ]);
		if (!$c->validates() || !$c->save()) {
		    $this->fail('fortisiem: the credential was not saved: ' . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		$c->serverUrl = "http://127.0.0.1:{$port}";
		$c->save([ 'validate' => false ]);
		return $om->findById('CredentialFortiSiem', (string)$c->_id);
	    };
	    $cred = $make('fsmpass');
	    $wrong = $make('nope');
	    if (!$cred || !$wrong)
		return;
	    $bad = $om->create('CredentialFortiSiem', [ 'name' => 'x', 'serverUrl' => 'http://siem', 'organization' => 'a/b', 'username' => 'u', 'password' => 'p' ]);
	    $bad->validates();
	    $this->check('fortisiem: the form (https, an organization without /); Test: the organizations; a wrong password: said so', [
		[ 'serverUrl', 'organization' ], 'connected to 127.0.0.1 as super/admin, 2 organizations: Super, ACME', true ], [
		array_values(array_intersect([ 'serverUrl', 'organization' ], array_keys((array)$bad->errors()))), $cred->test(),
		str_contains($thrown(fn() => $wrong->test()), 'the user or password is refused') ]);

	    $id = (string)$cred->_id;
	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $id, $requests) {
		$requests();
		$exe = $this->runFlow("fsm {$fq}", [ $n('m', 'trigger::manual'), $n('f', $fq, $cfg + [ 'credential' => $id, 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 'f'), $e('e2', 'f', 'err', 1) ], $vars);
		return [ $exe, $requests() ];
	    };
	    [ $exe, $sent ] = $step('app::fsm-incidents', [ 'operation' => 'search', 'status' => 'active', 'minSeverity' => 5, 'variable' => 'inc' ]);
	    [ $all, ] = $step('app::fsm-incidents', [ 'operation' => 'search', 'status' => 'all', 'variable' => 'inc' ]);
	    [ $one, ] = $step('app::fsm-incidents', [ 'operation' => 'get', 'incidentId' => '{{ 103 }}', 'variable' => 'inc' ]);
	    [ $ev, ] = $step('app::fsm-incidents', [ 'operation' => 'events', 'incidentId' => '101', 'variable' => 'ev' ]);
	    $this->check('fortisiem: search: active on the server, severity here, the time range sent; all: 3, newest first; get: by id, its status named; triggering events', [
		'end', [ 101 ], [ 'status' => [ 0 ] ], true, [ 102, 101, 103 ], 'manually cleared', 2 ], [
		$exe?->state, array_column($exe?->getVariable('inc')['items'] ?? [], 'incidentId'), $sent[0]['body']['filters'] ?? null, isset($sent[0]['body']['timeFrom'], $sent[0]['body']['timeTo']),
		array_column($all?->getVariable('inc')['items'] ?? [], 'incidentId'), $one?->getVariable('inc')['status'] ?? null, $ev?->getVariable('ev')['count'] ?? null ]);
	    [ $exe, ] = $step('app::fsm-incidents', [ 'operation' => 'comment', 'incidentId' => '101', 'comment' => 'Blocked on the firewall' ]);
	    [ $clr, ] = $step('app::fsm-incidents', [ 'operation' => 'clear', 'incidentId' => '102', 'comment' => 'Back up' ]);
	    [ $tk, ] = $step('app::fsm-incidents', [ 'operation' => 'ticket', 'incidentId' => '101', 'ticketId' => 'INC0042', 'ticketState' => 'Assigned', 'ticketUser' => 'jdoe' ]);
	    [ $nf, ] = $step('app::fsm-incidents', [ 'operation' => 'comment', 'incidentId' => '999', 'comment' => 'x' ]);
	    $s = $state();
	    $inc = array_column($s['incidents'] ?? [], null, 'incidentId');
	    $this->check('fortisiem: a comment; cleared by hand (status 2); the external ticket; an unknown incident: the error output', [
		'Blocked on the firewall', 2, 'INC0042', 'Assigned', 'jdoe', 'error' ], [
		$inc[101]['incidentComments'] ?? null, $inc[102]['incidentStatus'] ?? null, $inc[101]['incidentExtTicketId'] ?? null, $inc[101]['incidentExtTicketState'] ?? null,
		$inc[101]['incidentExtUser'] ?? null, $nf?->getVariable('route') ]);

	    [ $exe, $sent ] = $step('app::fsm-events', [ 'operation' => 'search', 'conditions' => 'eventType = "Win-Security-4625"', 'since' => '-2 hours', 'maxItems' => 2, 'variable' => 'evs' ]);
	    [ $cnt, ] = $step('app::fsm-events', [ 'operation' => 'count', 'conditions' => 'user = jdoe', 'variable' => 'c' ]);
	    $this->check('fortisiem: events: the query submitted, polled, read; columns by attribute; At most 2 of 3; count', [
		'end', [ 'POST /phoenix/rest/query/eventQuery', 'GET', 'GET', 'GET' ], '198.51.100.7', 2, 3, true, 3 ], [
		$exe?->state, array_map(fn($r) => $r['method'] === 'GET' ? 'GET' : $r['method'] . ' ' . $r['path'], $sent), $exe?->getVariable('evs')['items'][0]['srcIpAddr'] ?? null,
		$exe?->getVariable('evs')['count'] ?? null, $exe?->getVariable('evs')['total'] ?? null, $exe?->getVariable('evs')['truncated'] ?? null, $cnt?->getVariable('c')['count'] ?? null ]);

	    [ $dev, ] = $step('app::fsm-cmdb', [ 'operation' => 'devices', 'includeIps' => '10.0.0.1-10.0.0.100', 'variable' => 'd' ]);
	    [ $one, ] = $step('app::fsm-cmdb', [ 'operation' => 'device', 'ip' => '10.0.0.5', 'variable' => 'd' ]);
	    [ $none, ] = $step('app::fsm-cmdb', [ 'operation' => 'device', 'ip' => '10.9.9.9', 'variable' => 'd' ]);
	    [ $find, ] = $step('app::fsm-cmdb', [ 'operation' => 'find', 'hostName' => 'web', 'variable' => 'd' ]);
	    [ $orgs, ] = $step('app::fsm-cmdb', [ 'operation' => 'organizations', 'variable' => 'd' ]);
	    $this->check('fortisiem: CMDB: devices from XML; one device; an unknown one: the error output; find (JSON); organizations', [
		[ 'web01', 'sw02' ], 'web01', 'error', [ 968352 ], [ 'Super', 'ACME' ] ], [
		array_column($dev?->getVariable('d')['items'] ?? [], 'name'), $one?->getVariable('d')['name'] ?? null, $none?->getVariable('route'),
		array_column($find?->getVariable('d')['items'] ?? [], 'id'), array_column($orgs?->getVariable('d')['items'] ?? [], 'name') ]);

	    [ $add, $sent ] = $step('app::fsm-watchlists', [ 'operation' => 'add', 'watchlistId' => '500', 'values' => '{{ ips }}', 'description' => 'From qflows', 'ageOut' => '1d' ],
		[ 'ips' => [ '198.51.100.7', '198.51.100.8' ] ]);
	    [ $rm, ] = $step('app::fsm-watchlists', [ 'operation' => 'remove', 'watchlistId' => '500', 'values' => '203.0.113.9, 192.0.2.1' ]);
	    [ $off, ] = $step('app::fsm-watchlists', [ 'operation' => 'state', 'watchlistId' => '500', 'values' => '198.51.100.8', 'enabled' => 'disable' ]);
	    [ $look, ] = $step('app::fsm-watchlists', [ 'operation' => 'lookup', 'value' => '198.51.100.7', 'variable' => 'wl' ]);
	    [ $miss, ] = $step('app::fsm-watchlists', [ 'operation' => 'add', 'watchlistId' => '501', 'values' => 'x' ]);
	    $w = $state()['watchlists'][0] ?? [];
	    $this->check('fortisiem: watch lists: values added (one entry each, the age out); removed by value; disabled; found; an unknown watch list (Failed): the error output', [
		'500', [ '198.51.100.7', '198.51.100.8' ], '1d', [ '198.51.100.7' => 'Enabled', '198.51.100.8' => 'Disabled' ], [ 'Blocked IPs' ], 'error' ], [
		$sent[0]['query']['watchlistId'] ?? null, array_column((array)($sent[0]['body'] ?? []), 'entryValue'), $sent[0]['body'][0]['ageOut'] ?? null,
		array_column($w['entries'] ?? [], 'state', 'entryValue'), array_column($look?->getVariable('wl')['items'] ?? [], 'displayName'), $miss?->getVariable('route') ]);

	    //the incident trigger: the first check sets the floor; a new incident above the severity starts one run, one below does not
	    $node = $n('t', 'trigger::fortisiem-incident', [ 'credential' => $id, 'status' => 'active', 'minSeverity' => 5, 'runs' => 'each', 'variable' => 'incident' ]);
	    $wf = $this->workflow('fsm incident', [ $node, $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ incident.incidentId }}' ]), $e('e1', 't', 's') ]);
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    [ $first, $none ] = $P::check($wf, $wf->nodes['t'], []);
	    $s = $state();
	    $now = (int)floor(microtime(true) * 1000);
	    $s['incidents'][] = [ 'incidentId' => 104, 'incidentTitle' => 'Port scan from 198.51.100.66', 'eventType' => 'PH_RULE_SCAN', 'eventSeverity' => 9, 'eventSeverityCat' => 'HIGH',
		'incidentStatus' => 0, 'incidentFirstSeen' => $now, 'incidentLastSeen' => $now, 'customer' => 'Super' ];
	    $s['incidents'][] = [ 'incidentId' => 105, 'incidentTitle' => 'Low disk', 'eventType' => 'PH_RULE_DISK', 'eventSeverity' => 2, 'eventSeverityCat' => 'LOW',
		'incidentStatus' => 0, 'incidentFirstSeen' => $now, 'incidentLastSeen' => $now, 'customer' => 'Super' ];
	    file_put_contents("{$dir}/state.json", json_encode($s));
	    [ $next, $started ] = $P::check($wf, $wf->nodes['t'], $first);
	    $runs = array_merge($runs, $started);
	    [ $again, $more ] = $P::check($wf, $wf->nodes['t'], $next);
	    $this->check('fortisiem: incident: the first check: the floor, no run; then 104 starts one run, 105 (severity 2) none; checked again: nothing new', [
		103, 0, 105, 1, 104, 'HIGH', 0 ], [ $first['floor'] ?? null, count($none), $next['lastId'] ?? null, count($started),
		$started[0]?->getVariable('incident')['incidentId'] ?? null, $started[0]?->getVariable('incident')['eventSeverityCat'] ?? null, count($more) ]);

	    //the notification trigger
	    $init = $T::initConfig();
	    $wf = $this->workflow('fsm notification', [ $n('t', 'trigger::fortisiem', $init + [ 'statuses' => [ 'new' ], 'variable' => 'inc' ]),
		$n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ inc.incidentId }}' ]), $e('e1', 't', 's') ]);
	    $this->check('fortisiem: notification: the workflow is valid; the user and password kept', [ true, 'qflows', $init['secret'] ], [ $wf->validates(), $wf->nodes['t']['config']['user'] ?? null, $wf->nodes['t']['config']['secret'] ?? null ]);
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $version = $om->create('WfVersion', [ 'aid' => $wf->aid, 'project' => $wf->project, 'wf' => $wf->_id, 'number' => 1, 'name' => (string)$wf->name, 'nodes' => $wf->nodes ]);
	    $version->save();
	    $wf->version = $version->_id;
	    $wf->status = \models\Workflow::PUBLISHED;
	    $wf->save();
	    $host = (string)parse_url($init['url'], PHP_URL_HOST);
	    $post = function($password, $xml) use ($init, $host) {
		$ch = curl_init($init['url']);
		curl_setopt_array($ch, [ CURLOPT_POST => true, CURLOPT_POSTFIELDS => $xml, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_USERPWD => 'qflows:' . $password,
		    CURLOPT_HTTPHEADER => [ 'Content-Type: text/xml' ], CURLOPT_RESOLVE => [ "{$host}:443:127.0.0.1" ], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0 ]);
		$answer = json_decode((string)curl_exec($ch), true);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return [ $status, $answer ];
	    };
	    [ $status ] = $post('wrong', $sample);
	    if ($status === 0) {
		echo "  skipped: the notification trigger's address (this installation's web server cannot be reached from here)\n";
	    } else {
		[ $ok ] = $post($init['secret'], $sample);
		[ , $ignored ] = $post($init['secret'], str_replace('status="New"', 'status="Clear"', $sample));
		$got = iterator_to_array($om->find('WfExecution', [ 'wf' => $wf->_id, 'trigger' => 'fortisiem' ]), false);
		$runs = array_merge($runs, $got);
		$this->check('fortisiem: notification: a wrong password refused; the incident starts one run with its fields; a Clear one ignored', [ 401, 200, 1, 114780, '198.51.100.7', 'ignored' ],
		    [ $status, $ok, count($got), $got[0]?->getVariable('inc')['incidentId'] ?? null, $got[0]?->getVariable('inc')['source']['srcIpAddr'] ?? null, $ignored['state'] ?? null ]);
	    }
	} finally {
	    $F::$testing = false;
	    foreach($runs as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf) {
		foreach($om->find('WfVersion', [ 'wf' => $wf->_id ]) as $v)
		    $v->delete();
		foreach($om->find('TriggerState', [ 'wf' => $wf->_id ]) as $t)
		    $t->delete();
	    }
	    foreach($creds as $c)
		$c->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
