<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the Okta plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method
    of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->startServer()), against the fake server in tests/, so the core is checked without this
    plugin
*/

return [
    //CLD: 2026-11-26T02:00:00+02:00: Okta against a fake org (tests/OktaTestServer.php; plugins\Okta\util\Okta::$testing: its address): the credential (an API token, an OAuth service app's
    //private key JWT, a wrong token, the form), a 429 waited for, pages through two Link headers, Users (search, an expression, create staged, a duplicate login said, update,
    //suspend, a reset link given back, expire, sign out, groups, delete: deactivated first, offboard: Okta groups left, app and built-in ones kept, apps removed, deactivated),
    //Groups (by name, create, add, members, remove, an app group not deleted), Access (apps, assign by label, remove, factors reset), the API step, the AI tools, the event
    //trigger (the System Log polled: types and outcome, each event once; the hook's verification, its Authorization header, events once)
    'okta' => function() {
	$TO = \plugins\Okta\models\node\NodeTriggerOkta::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$thrown = function(\Closure $f) {
	    try {
		$f();
		return 'no error';
	    } catch (\Throwable $x) {
		return $x->getMessage();
	    }
	};
	$dir = sys_get_temp_dir() . '/qflows-check-okta-' . uniqid();
	@mkdir($dir, 0700, true);
	$pk = openssl_pkey_new([ 'private_key_bits' => 2048 ]);
	openssl_pkey_export($pk, $keyPem);
	file_put_contents("{$dir}/app.pub", openssl_pkey_get_details($pk)['key']);
	$server = $this->startServer('okta', '../../plugins/Okta/tests/OktaTestServer.php', $dir, [ 'OKTA_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	\plugins\Okta\util\Okta::$testing = "http://127.0.0.1:{$port}";
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$db = fn() => json_decode((string)@file_get_contents("{$dir}/db.json"), true);
	$DAN = '00udan0000000002';
	$creds = [];
	$wfs = [];
	$started = [];
	try {
	    $make = function(array $over) use ($om, &$creds) {
		$c = $om->create('CredentialOkta', $over + [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Okta ' . uniqid(), 'orgUrl' => 'https://acme.okta.com' ]);
		if (!$c->validates() || !$c->save()) {
		    $this->fail('okta: the credential was not saved: ' . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		return $om->findById('CredentialOkta', (string)$c->_id);
	    };
	    $tok = $make([ 'auth' => 'token', 'apiToken' => 'ssws-check' ]);
	    $app = $make([ 'auth' => 'oauth', 'clientId' => 'client-check', 'privateKey' => $keyPem ]);
	    $wrong = $make([ 'auth' => 'token', 'apiToken' => 'nope' ]);
	    if (!$tok || !$app || !$wrong)
		return;
	    $bad = $om->create('CredentialOkta', [ 'name' => 'x', 'orgUrl' => 'https://acme-admin.okta.com', 'auth' => 'oauth', 'clientId' => 'c', 'privateKey' => 'not a key' ]);
	    $bad->validates();
	    file_put_contents("{$dir}/throttle.json", '1');
	    $this->check('okta: the form (not the -admin address, a private key); Test: the org and the token\'s admin (after a 429\'s wait), the OAuth app (its signed assertion); a wrong token said', [
		[ 'orgUrl', 'privateKey' ], 'connected to Acme as ana@acme.com', 'connected to Acme', 'HTTP status 401 (E0000011): Invalid token provided' ], [
		array_values(array_intersect([ 'orgUrl', 'privateKey' ], array_keys((array)$bad->errors()))), $tok->test(), $app->test(), $thrown(fn() => $wrong->test()) ]);

	    $step = function($fq, $cfg, $vars = [], $cred = null) use ($n, $e, $tok, $requests) {
		$requests();
		$exe = $this->runFlow("okta {$fq}", [ $n('m', 'trigger::manual'), $n('s', $fq, $cfg + [ 'credential' => (string)($cred ?? $tok)->_id, 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 's'), $e('e2', 's', 'err', 1) ], $vars);
		return [ $exe, $requests() ];
	    };

	    //the event trigger's first check, before the changes below
	    $save = fn($x) => $x->save();
	    $wf = $this->workflow('okta events', [ $n('t', 'trigger::okta', $TO::initConfig() + [ 'credential' => (string)$tok->_id, 'receive' => 'poll',
		'types' => "user.lifecycle.create\ngroup.user_membership.remove, user.lifecycle.deactivate", 'mode' => 'interval', 'every' => 5, 'every_unit' => 'minutes' ]),
		$n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ event.type }}' ]), $e('e1', 't', 's') ]);
	    $badTypes = $this->errorsOf('okta bad types', [ $n('t', 'trigger::okta', $TO::initConfig() + [ 'credential' => (string)$tok->_id, 'types' => 'User Created' ]) ]);
	    $this->check('okta: event: the workflow is valid; types that are not Okta\'s refused', [ true, true ], [ $wf->validates(), str_contains(json_encode($badTypes), 'Event types') ]);
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $node = $wf->nodes['t'];
	    [ $s0, $none ] = $TO::check($wf, $node, [], $save);
	    sleep(1);

	    //Users
	    $US = 'app::okta-users';
	    [ $u1, ] = $step($US, [ 'operation' => 'list', 'q' => 'dan', 'variable' => 'x' ], [], $app);
	    [ $u2, ] = $step($US, [ 'operation' => 'list', 'search' => 'profile.department eq "IT"', 'status' => 'ACTIVE', 'maxItems' => 1, 'variable' => 'x' ]);
	    [ $u3, $sentC ] = $step($US, [ 'operation' => 'create', 'firstName' => 'Eva', 'lastName' => 'Marin', 'email' => 'eva@acme.com', 'department' => 'HR', 'activate' => false, 'variable' => 'x' ]);
	    $eva = (string)($u3?->getVariable('x')['id'] ?? '');
	    [ $u4, ] = $step($US, [ 'operation' => 'create', 'firstName' => 'Eva', 'lastName' => 'M', 'email' => 'eva@acme.com', 'variable' => 'x' ]);
	    [ $u5, ] = $step($US, [ 'operation' => 'update', 'user' => 'eva@acme.com', 'title' => 'Recruiter', 'variable' => 'x' ]);
	    [ $u6, ] = $step($US, [ 'operation' => 'activate', 'user' => $eva, 'variable' => 'x' ]);
	    [ $u7, ] = $step($US, [ 'operation' => 'suspend', 'user' => $eva, 'variable' => 'x' ]);
	    [ $u8, ] = $step($US, [ 'operation' => 'resetPassword', 'user' => 'dan@acme.com', 'sendEmail' => false, 'variable' => 'x' ]);
	    [ $u9, ] = $step($US, [ 'operation' => 'clearSessions', 'user' => 'dan@acme.com', 'variable' => 'x' ]);
	    [ $u10, ] = $step($US, [ 'operation' => 'groups', 'user' => 'dan@acme.com', 'variable' => 'x' ]);
	    [ $u11, ] = $step($US, [ 'operation' => 'delete', 'user' => $eva, 'variable' => 'x' ]);
	    [ $u12, ] = $step($US, [ 'operation' => 'delete', 'user' => 'old@acme.com', 'variable' => 'x' ]);
	    $this->check('okta: Users list (a search, through the OAuth app; an expression with a status, At most 1 of more), create staged (the login: the email), the same login again: Okta\'s cause said, '
		. 'update (the others kept), activate, suspend, a reset link given back, sign out (the OAuth tokens too), groups, delete: not deactivated refused, a deactivated one deleted', [
		[ 'dan@acme.com' ], [ 1, false ], [ 'STAGED', 'eva@acme.com', 'false' ], 'error', [ 'Recruiter', 'HR' ], 'ACTIVE', 'SUSPENDED', 'https://acme.okta.com/reset_password/abc', [ $DAN, 'true' ],
		[ 'Sales', 'AD Staff', 'Everyone' ], 'error', true ], [
		array_column($u1?->getVariable('x')['items'] ?? [], 'login'), [ $u2?->getVariable('x')['count'] ?? null, $u2?->getVariable('x')['truncated'] ?? null ],
		[ $u3?->getVariable('x')['status'] ?? null, $u3?->getVariable('x')['login'] ?? null, $sentC[0]['query']['activate'] ?? null ], $u4?->getVariable('route'),
		[ $u5?->getVariable('x')['title'] ?? null, $u5?->getVariable('x')['department'] ?? null ], $u6?->getVariable('x')['status'] ?? null, $u7?->getVariable('x')['status'] ?? null,
		$u8?->getVariable('x')['resetUrl'] ?? null, $db()['sessionsCleared'][0] ?? null, array_column($u10?->getVariable('x')['items'] ?? [], 'name'), $u11?->getVariable('route'), $u12?->getVariable('x')['deleted'] ?? null ]);

	    //Groups, Access
	    $G = 'app::okta-groups';
	    [ $g1, ] = $step($G, [ 'operation' => 'create', 'name' => 'Incident 4711', 'description' => 'War room', 'variable' => 'x' ]);
	    [ $g2, ] = $step($G, [ 'operation' => 'addMembers', 'group' => 'Incident 4711', 'users' => '{{ who }}', 'variable' => 'x' ], [ 'who' => [ 'ana@acme.com', $DAN ] ]);
	    [ $g3, ] = $step($G, [ 'operation' => 'members', 'group' => 'Incident 4711', 'variable' => 'x' ]);
	    [ $g4, ] = $step($G, [ 'operation' => 'removeMember', 'group' => 'Incident 4711', 'user' => 'ana@acme.com', 'variable' => 'x' ]);
	    [ $g5, ] = $step($G, [ 'operation' => 'delete', 'group' => 'AD Staff', 'variable' => 'x' ]);
	    [ $g6, ] = $step($G, [ 'operation' => 'list', 'search' => 'type eq "OKTA_GROUP"', 'variable' => 'x' ]);
	    $A = 'app::okta-access';
	    [ $a1, ] = $step($A, [ 'operation' => 'apps', 'user' => 'dan@acme.com', 'variable' => 'x' ]);
	    [ $a2, ] = $step($A, [ 'operation' => 'assignApp', 'user' => 'ana@acme.com', 'app' => 'payroll', 'appProfile' => '{"role": "viewer"}', 'variable' => 'x' ]);
	    [ $a3, ] = $step($A, [ 'operation' => 'removeApp', 'user' => 'ana@acme.com', 'app' => 'Payroll', 'variable' => 'x' ]);
	    [ $a4, ] = $step($A, [ 'operation' => 'factors', 'user' => 'dan@acme.com', 'variable' => 'x' ]);
	    [ $a5, ] = $step($A, [ 'operation' => 'resetFactor', 'user' => 'dan@acme.com', 'factor' => 'sms', 'variable' => 'x' ]);
	    $afterOne = array_column($db()['factors'][$DAN] ?? [], 'id');
	    [ $a6, ] = $step($A, [ 'operation' => 'resetFactors', 'user' => 'dan@acme.com', 'variable' => 'x' ]);
	    $this->check('okta: Groups create, add people (logins and IDs), the members, remove one, an app group not deleted, the Okta groups; Access: a person\'s apps, assign by label (any case; app '
		. 'attributes), remove, the factors, reset one by type, reset all', [
		[ 'Incident 4711', 2, [ 'Ana Pop', 'Dan Ionescu' ], 'error', [ 'Sales', 'Incident 4711' ] ], [ [ 'Payroll' ], 'PROVISIONED', true, [ 'push', 'sms' ], [ 'opf1abcdefghijklm' ], [ 1, [] ] ] ], [
		[ $g1?->getVariable('x')['name'] ?? null, count($g2?->getVariable('x')['added'] ?? []), array_column($g3?->getVariable('x')['items'] ?? [], 'displayName'), $g5?->getVariable('route'),
		    array_column($g6?->getVariable('x')['items'] ?? [], 'name') ],
		[ array_column($a1?->getVariable('x')['items'] ?? [], 'label'), $a2?->getVariable('x')['status'] ?? null, $a3?->getVariable('x')['removed'] ?? null, array_column($a4?->getVariable('x')['items'] ?? [], 'type'),
		    $afterOne, [ $a6?->getVariable('x')['reset'] ?? null, $db()['factors'][$DAN] ?? null ] ] ]);

	    //offboard, the API step, the tools
	    [ $o1, ] = $step($US, [ 'operation' => 'offboard', 'user' => 'dan@acme.com', 'removeApps' => true, 'variable' => 'x' ]);
	    [ $api, ] = $step('app::okta-api', [ 'operation' => 'request', 'method' => 'GET', 'path' => '/users', 'query' => '{"limit": 1}', 'variable' => 'z' ]);
	    $ops = \util\agent\Tools::operations('okta');
	    $o = $o1?->getVariable('x') ?? [];
	    $this->check('okta: Users offboard: the Okta groups left (the app group and Everyone kept), the app removed, signed out, deactivated; API: the next page said; as AI tools', [
		[ [ 'Sales', 'Incident 4711' ], [ 'AD Staff', 'Everyone' ], [ 'Payroll' ], true, 'DEPROVISIONED', [], 'DEPROVISIONED' ], [ 1, true ], [ true, false, true, false ] ], [
		[ $o['groupsRemoved'] ?? null, $o['groupsKept'] ?? null, $o['appsRemoved'] ?? null, $o['sessionsCleared'] ?? null, $o['locked'] ?? null, $o['errors'] ?? null, $db()['users'][$DAN]['status'] ?? null ],
		[ count($api?->getVariable('z')['data'] ?? []), str_contains((string)($api?->getVariable('z')['next'] ?? ''), 'after=1') ],
		[ $ops['okta_users_offboard']['writes'] ?? null, $ops['okta_users_get']['writes'] ?? null, $ops['okta_access_reset_factors']['writes'] ?? null, $ops['okta_groups_members']['writes'] ?? null ] ]);

	    //the event trigger: the log since its first check
	    [ $s1, $events ] = $TO::check($wf, $node, $s0, $save);
	    [ , $again ] = $TO::check($wf, $node, $s1, $save);
	    $started = array_merge($started, $events, $again);
	    $types = array_map(fn($x) => [ $x->getVariable('event')['type'] ?? null, $x->getVariable('event')['target']['login'] ?? null ], $events);
	    $this->check('okta: event: polling: the first check only notes the time; then the events of the types chosen, oldest first (a person created, removed from groups, deactivated; not suspended, '
		. 'not a profile update), with the actor and the place; checked again: none', [
		[ [], [ 'user.lifecycle.create', 'eva@acme.com' ], true, true, false, [ 'admin@acme.com', 'Bucharest' ] ], [] ], [
		[ $none, $types[0] ?? null, in_array([ 'group.user_membership.remove', 'dan@acme.com' ], $types, true), in_array([ 'user.lifecycle.deactivate', 'dan@acme.com' ], $types, true),
		    (bool)array_filter($types, fn($t) => $t[0] === 'user.lifecycle.suspend'), [ $events[0]?->getVariable('event')['actor']['login'] ?? null, $events[0]?->getVariable('event')['client']['city'] ?? null ] ], $again ]);

	    //the hook's address
	    $init = $TO::initConfig();
	    $hw = $this->workflow('okta hook', [ $n('t', 'trigger::okta', $init + [ 'receive' => 'hook', 'types' => 'user.session.start', 'outcome' => 'FAILURE' ]),
		$n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ event.target.login }}' ]), $e('e1', 't', 's') ]);
	    $hw->save();
	    $this->created[] = $hw->_id;
	    $wfs[] = $hw;
	    $version = $om->create('WfVersion', [ 'aid' => $hw->aid, 'project' => $hw->project, 'wf' => $hw->_id, 'number' => 1, 'name' => (string)$hw->name, 'nodes' => $hw->nodes ]);
	    $version->save();
	    $hw->version = $version->_id;
	    $hw->status = \models\Workflow::PUBLISHED;
	    $hw->save();
	    $host = (string)parse_url($init['url'], PHP_URL_HOST);
	    $call = function($method, $body, $secret, array $headers = []) use ($init, $host) {
		$ch = curl_init($init['url']);
		curl_setopt_array($ch, [ CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
		    CURLOPT_HTTPHEADER => array_merge([ 'Content-Type: application/json', "Authorization: {$secret}" ], $headers), CURLOPT_RESOLVE => [ "{$host}:443:127.0.0.1" ],
		    CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0 ]);
		$answer = json_decode((string)curl_exec($ch), true);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return [ $status, $answer ];
	    };
	    [ $status, $verified ] = $call('GET', '', $init['secret'], [ 'x-okta-verification-challenge: chal-123' ]);
	    if ($status === 0) {
		echo "  skipped: the event hook's address (this installation's web server cannot be reached from here)\n";
	    } else {
		$ev = fn($uuid, $type, $result) => [ 'uuid' => $uuid, 'eventType' => $type, 'outcome' => [ 'result' => $result ], 'published' => gmdate('Y-m-d\TH:i:s.000\Z'),
		    'target' => [ [ 'id' => $DAN, 'type' => 'User', 'alternateId' => 'dan@acme.com', 'displayName' => 'Dan' ] ] ];
		$events = json_encode([ 'eventType' => 'com.okta.event_hook', 'data' => [ 'events' => [ $ev('h-1', 'user.session.start', 'FAILURE'), $ev('h-2', 'user.session.start', 'SUCCESS'), $ev('h-3', 'user.account.lock', 'FAILURE') ] ] ]);
		[ $wrongAuth ] = $call('POST', $events, 'wrong');
		[ $okStatus, $accepted ] = $call('POST', $events, $init['secret']);
		[ , $retry ] = $call('POST', $events, $init['secret']);
		$runs = iterator_to_array($om->find('WfExecution', [ 'wf' => $hw->_id, 'trigger' => 'okta' ]), false);
		$started = array_merge($started, $runs);
		$this->check('okta: event: the hook: its verification answered; a wrong Authorization refused; events: one run for the failed sign-in (not a success, not another type); Okta\'s retry: nothing again', [
		    [ 200, 'chal-123' ], 401, [ 200, 'accepted', 1 ], 'ignored', [ 'dan@acme.com' ] ], [
		    [ $status, $verified['verification'] ?? null ], $wrongAuth, [ $okStatus, $accepted['state'] ?? null, count($accepted['executions'] ?? []) ], $retry['state'] ?? null,
		    array_map(fn($x) => $x->getVariable('event')['target']['login'] ?? null, $runs) ]);
	    }
	} finally {
	    \plugins\Okta\util\Okta::$testing = null;
	    foreach($started as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf) {
		\models\TriggerState::beforeWorkflowDelete($wf);
		foreach($om->find('WfVersion', [ 'wf' => $wf->_id ]) as $v)
		    $v->delete();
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
