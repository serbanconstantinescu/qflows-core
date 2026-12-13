<?php

/*
    the SAP plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method of the check command (->check(),
    ->fail(), ->account, ->project, ->runFlow(), ->startServer()), so the core is checked without this plugin.
      sapcpi    SAP Cloud Integration against the fake tenant tests/CpiTestServer.php: the service key, the token (expiry, refreshed once on a 401), Call an iFlow (JSON, XML, a
                file, a failure with its message id, a CSRF-protected iFlow), the Monitoring step (OData v2 lists with __next, a message with its error, attachments, artifacts,
                packages, Call the API), the Manage step (deploy with a CSRF token, refused without, undeploy), 429, the failed message trigger (the first check notes, a new
                message once, the look-back, the runs per check), the AI family's read and write marking, and that no secret is logged or given in results
*/

return [
    'sapcpi' => function() {
	$om = \V::app()->om;
	$R = \plugins\SAP\util\Rest::class;
	$C = \plugins\SAP\util\Cpi::class;
	$K = \plugins\SAP\models\credential\CredentialSapCpiApi::class;
	$N = \plugins\SAP\models\node\NodeAppSapCpi::class;
	$T = \plugins\SAP\models\node\NodeTriggerSapCpiFailed::class;
	$n = fn($id, $fq, $config = []) => [ 'wfid' => $id, 'isNode' => true, 'parentId' => null, 'fqname' => $fq, 'title' => $id, 'geometry' => [ 'x' => 0, 'y' => 0, 'w' => 120, 'h' => 120 ], 'config' => $config ];
	$e = fn($id, $from, $to, $port = 0) => [ 'wfid' => $id, 'isEdge' => true, 'fromNode' => $from, 'fromPort' => $port, 'toNode' => $to, 'toPort' => 0, 'branch' => null ];
	$clientId = 'sb-check!b1|it!b2';
	$secret = 's3cret$check-' . bin2hex(random_bytes(4));
	$keyPem = null;

	// ---------------------------------------------------------------------------------- without the server
	[ $certPem, $keyPem ] = \util\Certificate::selfSigned('cpi-check.example');
	[ , $otherKey ] = \util\Certificate::selfSigned('other.example');
	$wrapped = json_encode([ 'oauth' => [ 'clientid' => $clientId, 'clientsecret' => 'x', 'url' => 'https://t1.it-cpi018.cfapps.eu10-003.hana.ondemand.com',
	    'tokenurl' => 'https://t1.authentication.eu10.hana.ondemand.com/oauth/token', 'createdate' => '2026-11-01' ] ]);
	$certKey = json_encode([ 'oauth' => [ 'clientid' => $clientId, 'certificate' => str_replace("\n", '\n', $certPem), 'key' => str_replace("\n", '\n', $keyPem),
	    'url' => 'https://t1-rt.cfapps.eu10-003.hana.ondemand.com', 'tokenurl' => 'https://t1.authentication.cert.eu10.hana.ondemand.com/oauth/token' ] ]);
	$p1 = $K::parseServiceKey($wrapped);
	$p2 = $K::parseServiceKey($certKey);
	$this->check('sapcpi: a service key { oauth: ... }: OAuth fields; a certificate key: the certificate and key (\n made line breaks); not JSON, no url: said so', [
	    [ 'oauth', $clientId, 'https://t1.authentication.eu10.hana.ondemand.com/oauth/token' ], [ 'certificate', true, true ], 'not JSON: paste the whole service key, { ... }', 'the service key has no url' ], [
	    [ $p1['authMode'] ?? null, $p1['clientId'] ?? null, $p1['tokenUrl'] ?? null ], [ $p2['authMode'] ?? null, str_contains($p2['certificate'] ?? '', "\nMII"), str_starts_with($p2['privateKey'] ?? '', '-----BEGIN') ],
	    $K::parseServiceKey('{oops'), $K::parseServiceKey('{"oauth":{"clientid":"x"}}') ]);
	$this->check('sapcpi: addresses: the root of a pasted url, OData keys and literals, datetime, dates of OData v2 as ISO 8601', [
	    'https://t1.it-cpi018.cfapps.eu10-003.hana.ondemand.com', "'O%27%27Brien%20flow'", "'O''Brien'", "datetime'2026-11-01T08:00:00'", '2023-11-14T22:13:20.123Z', 1700000000, 'plain' ], [
	    $C::root('https://t1.it-cpi018.cfapps.eu10-003.hana.ondemand.com/api/v1/MessageProcessingLogs'), $C::key("O'Brien flow"), $C::literal("O'Brien"),
	    $C::datetime(strtotime('2026-11-01T08:00:00Z')), $C::iso('/Date(1700000000123)/'), $C::unix('/Date(1700000000000+0000)/'), $C::iso('plain') ]);
	$this->check('sapcpi: the log filter: statuses or-ed, iFlows, LogEnd from / to, correlation id', "(Status eq 'FAILED' or Status eq 'RETRY') and (IntegrationFlowName eq 'Orders') and LogEnd ge datetime'2026-11-01T00:00:00' and CorrelationId eq 'c1'",
	    $N::logFilter([ 'FAILED', 'RETRY' ], [ 'Orders' ], strtotime('2026-11-01T00:00:00Z'), 0, 'c1'));
	$this->check('sapcpi: SAP\'s errors: OData JSON with its code, XML, a bare 401 with a hint; the message id of an answer: its header, else the one its text names', [
	    'SAP Cloud Integration: Artifact X not found (Not Found)', 'SAP Cloud Integration: Bad thing (E1)', true, 'AGh', 'AGabcdefghijklmnopqrstuv' ], [
	    $C::errorText([ 'status' => 404, 'data' => [ 'error' => [ 'code' => 'Not Found', 'message' => [ 'lang' => 'en', 'value' => 'Artifact X not found' ] ] ], 'body' => '', 'mime' => 'application/json' ]),
	    $C::errorText([ 'status' => 400, 'data' => null, 'body' => '<error><code>E1</code><message xml:lang="en">Bad thing</message></error>', 'mime' => 'application/xml' ]),
	    str_contains($C::errorText([ 'status' => 401, 'data' => null, 'body' => '<html>Unauthorized</html>', 'mime' => 'text/html' ]), 'HTTP 401 (not signed in'),
	    $C::messageId([ 'headers' => [ 'sap_messageprocessinglogid' => 'AGh' ], 'body' => '' ]),
	    $C::messageId([ 'headers' => [], 'body' => "Internal Server Error\nThe MPL ID for the failed message is : AGabcdefghijklmnopqrstuv" ]) ]);

	//the AI family: Monitoring reads, Manage writes, Call an iFlow not offered
	$A = \util\agent\Tools::class;
	$ops = $A::operations('sapcpi');
	$this->check('sapcpi: the AI family SAP Cloud Integration: Monitoring tools read (ticked), Manage tools write (approval by default), no Call an iFlow; the API credential', [
	    true, [ 'cpi_monitor_logs' => false, 'cpi_monitor_api' => false, 'cpi_manage_deploy' => true, 'cpi_manage_undeploy' => true, 'cpi_manage_api' => true ], false, [ 'sapcpi_api' ], true ], [
	    isset($A::families()['sapcpi']), array_map(fn($k) => $ops[$k]['writes'] ?? null, [ 'cpi_monitor_logs' => 'cpi_monitor_logs', 'cpi_monitor_api' => 'cpi_monitor_api',
	    'cpi_manage_deploy' => 'cpi_manage_deploy', 'cpi_manage_undeploy' => 'cpi_manage_undeploy', 'cpi_manage_api' => 'cpi_manage_api' ]),
	    (bool)array_filter(array_keys($ops), fn($k) => str_contains($k, 'iflow')), $A::capabilities('sapcpi'),
	    !array_diff([ 'cpi_monitor_logs', 'cpi_monitor_log', 'cpi_monitor_artifacts' ], $A::readTools('sapcpi')) && !in_array('cpi_manage_deploy', $A::readTools('sapcpi'), true) ]);

	// ---------------------------------------------------------------------------------- the fake tenant
	$dir = sys_get_temp_dir() . '/qflows-check-cpi-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('sapcpi', '../../plugins/SAP/tests/CpiTestServer.php', $dir, [ 'CPI_STATE' => $dir, 'CPI_CLIENT' => $clientId, 'CPI_SECRET' => $secret, 'CPI_PAGE' => '2' ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$base = "http://127.0.0.1:{$port}";
	$put = fn($name, $data) => file_put_contents("{$dir}/{$name}", json_encode($data, JSON_UNESCAPED_SLASHES));
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$thrown = function(\Closure $f) {
	    try {
		$f();
		return 'no error';
	    } catch (\Throwable $e) {
		return $e->getMessage();
	    }
	};
	$od = fn($unix) => '/Date(' . ($unix * 1000) . ')/';
	$mpl = fn($guid, $flow, $status, $end, $error = null, $att = []) => [ 'MessageGuid' => $guid, 'CorrelationId' => "corr-{$guid}", 'ApplicationMessageId' => "app-{$guid}",
	    'ApplicationMessageType' => 'Order', 'LogStart' => $od($end - 2), 'LogEnd' => $od($end), 'Sender' => 'S4', 'Receiver' => 'Salesforce', 'IntegrationFlowName' => $flow,
	    'Status' => $status, 'AlternateWebLink' => "https://t1.example/itspaces/shell/monitoring/Messages/{$guid}", 'LogLevel' => 'INFO', 'CustomStatus' => $status,
	    'TransactionId' => 't1', 'IntegrationArtifact' => [ 'Id' => $flow . 'Id', 'Name' => $flow, 'Type' => 'INTEGRATION_FLOW' ] ] + ($error !== null ? [ '_error' => $error ] : []) + ($att ? [ '_attachments' => $att ] : []);
	$creds = [];
	$wfs = [];
	$started = [];
	$files = [];
	$R::$testing = true;
	$R::forget();
	try {
	    $make = function($class, array $fields) use ($om, &$creds) {
		$c = $om->create($class, [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: CPI ' . uniqid() ] + $fields);
		if (!$c->validates() || !$c->save()) {
		    $this->fail("sapcpi: the credential {$class} was not saved: " . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		return $c;
	    };
	    //saved from a pasted key (https), then pointed at the fake tenant (http, the suite only)
	    $key = fn($url) => json_encode([ 'oauth' => [ 'clientid' => $clientId, 'clientsecret' => $secret, 'url' => $url, 'tokenurl' => 'https://127.0.0.1/oauth/token' ] ]);
	    $local = function($c) use ($om, $base) {
		$c->url = $base;
		if ($c->authMode === 'oauth')
		    $c->tokenUrl = "{$base}/oauth/token";
		$c->save([ 'validate' => false ]);
		return $om->findById(get_class($c) === \plugins\SAP\models\credential\CredentialSapCpiApi::class ? 'CredentialSapCpiApi' : 'CredentialSapCpiRuntime', (string)$c->_id);
	    };
	    $rt = $make('CredentialSapCpiRuntime', [ 'serviceKey' => $key('https://127.0.0.1'), 'testPath' => 'echo' ]);
	    $api = $make('CredentialSapCpiApi', [ 'serviceKey' => $key('https://127.0.0.1') ]);
	    $basic = $make('CredentialSapCpiRuntime', [ 'authMode' => 'basic', 'url' => 'https://127.0.0.1', 'clientId' => $clientId, 'clientSecret' => $secret, 'testPath' => 'echo' ]);
	    $wrongSecret = $make('CredentialSapCpiApi', [ 'authMode' => 'oauth', 'url' => 'https://127.0.0.1', 'tokenUrl' => 'https://127.0.0.1/oauth/token', 'clientId' => $clientId, 'clientSecret' => 'nope' ]);
	    if (!$rt || !$api || !$basic || !$wrongSecret)
		return;
	    $raw = \V::app()->mongo->selectDatabase(MONGO_DB)->selectCollection('credentials')->findOne([ '_id' => $rt->_id ]);
	    $rawJson = json_encode($raw);
	    $badPair = $om->create('CredentialSapCpiApi', [ 'name' => 'x', 'authMode' => 'certificate', 'url' => 'https://t1.example', 'certificate' => $certPem, 'privateKey' => $otherKey ]);
	    $badPair->validates();
	    $noUrl = $om->create('CredentialSapCpiApi', [ 'name' => 'x', 'authMode' => 'oauth', 'url' => 'http://t1.example', 'tokenUrl' => 'x' ]);
	    $noUrl->validates();
	    $this->check('sapcpi: the credential: a pasted key fills the fields and is not kept; the secret stored encrypted; a certificate with another key, http, a missing token URL / id: refused', [
		[ 'oauth', $clientId, '' ], false, true, [ 'url', 'tokenUrl', 'clientId', 'clientSecret' ] ], [
		[ $rt->authMode, $rt->clientId, (string)$rt->serviceKey ], str_contains($rawJson, $secret), isset($badPair->errors()['privateKey']),
		array_values(array_intersect([ 'url', 'tokenUrl', 'clientId', 'clientSecret' ], array_keys((array)$noUrl->errors()))) ]);
	    $rt = $local($rt);
	    $api = $local($api);
	    $basic = $local($basic);
	    $wrongSecret = $local($wrongSecret);

	    $requests();
	    $test = $rt->test();
	    $sent = $requests();
	    $this->check('sapcpi: Test (iFlows): a token and when it expires, then the test iFlow (GET, Bearer); the token request: client credentials in Basic', [
		true, true, 'Basic ' . base64_encode("{$clientId}:{$secret}"), [ 'POST', '/oauth/token' ], [ 'GET', '/http/echo' ], true ], [
		str_starts_with($test, 'signed in with a token, valid for 60 minutes'), str_contains($test, 'the iFlow echo answered HTTP 200 (message AGecho0000000000000000000001)'),
		$sent[0]['authorization'] ?? null, [ $sent[0]['method'] ?? null, $sent[0]['path'] ?? null ], [ $sent[1]['method'] ?? null, $sent[1]['path'] ?? null ],
		str_starts_with((string)($sent[1]['authorization'] ?? ''), 'Bearer tok-') ]);
	    $put('artifacts.json', [ [ 'Id' => 'OrdersId', 'Version' => '1.0.3', 'Name' => 'Orders', 'Type' => 'INTEGRATION_FLOW', 'DeployedBy' => 'sb-check', 'DeployedOn' => $od(1793500000), 'Status' => 'STARTED' ],
		[ 'Id' => 'InvoicesId', 'Version' => '2.1.0', 'Name' => 'Invoices', 'Type' => 'INTEGRATION_FLOW', 'DeployedBy' => 'sb-check', 'DeployedOn' => $od(1793400000), 'Status' => 'ERROR',
		'_error' => '{"message":"Unresolved property: receiverHost"}' ],
		[ 'Id' => 'MapId', 'Version' => '1.0.0', 'Name' => 'Map', 'Type' => 'VALUE_MAPPING', 'DeployedBy' => 'sb-check', 'DeployedOn' => $od(1793300000), 'Status' => 'STARTED' ] ]);
	    $testApi = $api->test();
	    $basicTest = $basic->test();
	    $this->check('sapcpi: Test (API): the deployed artifacts (three, over two pages); Basic: signed in; a wrong secret: the token URL\'s refusal (no secret in it)', [
		true, true, 'signed in with Basic sign-in; the iFlow echo answered HTTP 200 (message AGecho0000000000000000000001)', true, false ], [
		str_contains($testApi, 'connected to 127.0.0.1 with a token'), str_contains($testApi, '3 deployed artifacts (e.g. Orders, started)'), $basicTest,
		str_contains($thrown(fn() => $wrongSecret->test()), 'the token URL refused the client id and secret (HTTP 401: Bad credentials)'), str_contains($thrown(fn() => $wrongSecret->test()), 'nope') ]);

	    // ------------------------------------------------------------------------------ Call an iFlow
	    $step = function($fq, array $cfg, array $vars = [], $c = null) use ($n, $e, $requests, $api) {
		$requests();
		$exe = $this->runFlow("cpi {$fq}", [ $n('m', 'trigger::manual'), $n('c', $fq, $cfg + [ 'credential' => (string)($c ?? $api)->_id, 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 'c'), $e('e2', 'c', 'err', 1) ], $vars);
		return [ $exe, $requests() ];
	    };
	    [ $x, $sent ] = $step('app::sapcpi-iflow', [ 'path' => 'echo', 'method' => 'POST', 'bodyType' => 'json', 'body' => '{{ order }}', 'query' => '{"mode": "test"}',
		'headers' => "X-Order: {{ order.id }}", 'variable' => 'r' ], [ 'order' => [ 'id' => 'O-7', 'qty' => 2 ] ], $rt);
	    $r = $x?->getVariable('r');
	    $this->check('sapcpi: Call an iFlow: POST JSON to /http/echo with a query and a header: the status, the answer parsed, the message processing log id; the token reused', [
		[ 200, true, 'POST', [ 'mode' => 'test' ], 'application/json', '{"id":"O-7","qty":2}', 'O-7', 'AGecho0000000000000000000001' ], [ '/http/echo' ] ], [
		[ $r['status'] ?? null, $r['ok'] ?? null, $r['body']['method'] ?? null, $r['body']['query'] ?? null, $r['body']['contentType'] ?? null, $r['body']['body'] ?? null,
		$r['body']['xOrder'] ?? null, $r['messageId'] ?? null ], array_column($sent, 'path') ]);
	    [ $xml, ] = $step('app::sapcpi-iflow', [ 'path' => 'xml', 'method' => 'GET', 'bodyType' => 'none', 'variable' => 'r' ], [], $rt);
	    [ $pdf, ] = $step('app::sapcpi-iflow', [ 'path' => 'pdf', 'method' => 'GET', 'bodyType' => 'none', 'variable' => 'r' ], [], $rt);
	    if ($fid = $pdf?->getVariable('r')['file']['id'] ?? null)
		$files[] = $fid;
	    $this->check('sapcpi: Call an iFlow: an XML answer as data (attributes, repeated elements); a PDF saved to the project\'s Files', [
		[ '7', [ 'A', 'B' ], 'EUR', '12.5' ], [ null, 'application/pdf', true ] ], [
		[ $xml?->getVariable('r')['body']['order']['@id'] ?? null, $xml?->getVariable('r')['body']['order']['item'] ?? null, $xml?->getVariable('r')['body']['order']['total']['@currency'] ?? null,
		$xml?->getVariable('r')['body']['order']['total']['#text'] ?? null ], [ array_key_exists('body', (array)$pdf?->getVariable('r')) ? $pdf->getVariable('r')['body'] : 'x', $pdf?->getVariable('r')['file']['contentType'] ?? null,
		str_starts_with((string)($pdf?->getVariable('r')['file']['filename'] ?? ''), 'iflow-pdf-') ] ]);
	    [ $fail, ] = $step('app::sapcpi-iflow', [ 'path' => 'fail', 'bodyType' => 'text', 'body' => 'x', 'variable' => 'r' ], [], $rt);
	    [ $anyway, ] = $step('app::sapcpi-iflow', [ 'path' => 'fail', 'bodyType' => 'text', 'body' => 'x', 'anyStatus' => true, 'variable' => 'r' ], [], $rt);
	    [ $csrf, $sentCsrf ] = $step('app::sapcpi-iflow', [ 'path' => 'csrf', 'bodyType' => 'json', 'body' => '{"a":1}', 'variable' => 'r' ], [], $rt);
	    [ $hdr, ] = $step('app::sapcpi-iflow', [ 'path' => 'echo', 'headers' => 'Authorization: x', 'bodyType' => 'none' ], [], $rt);
	    $this->check('sapcpi: Call an iFlow: a 500: the error output with Cloud Integration\'s text and the message id; "any status": success with 500; a CSRF-protected iFlow: '
		. 'fetched, then sent with its cookie; an Authorization header of the step: refused', [
		'error', true, [ 500, false, 'AGfail0000000000000000000002' ], [ 'end', true ], [ [ 'POST', null ], [ 'GET', 'Fetch' ], [ 'POST', true ] ], 'error' ], [
		$fail?->getVariable('route'), str_contains((string)$this->logLine($fail, 'SAP CPI Call an iFlow call: '), 'HTTP 500') && str_contains((string)$this->logLine($fail, 'SAP CPI Call an iFlow call: '), '(message AGfail0000000000000000000002)'),
		[ $anyway?->getVariable('r')['status'] ?? null, $anyway?->getVariable('r')['ok'] ?? null, $anyway?->getVariable('r')['messageId'] ?? null ],
		[ $csrf?->state, ($csrf?->getVariable('r')['body']['ok'] ?? null) ], array_map(fn($q) => [ $q['method'], $q['method'] === 'GET' ? $q['csrf'] : (($q['csrf'] ?? null) !== null && str_contains((string)$q['cookie'], 'JSESSIONID') ? true : null) ],
		array_values(array_filter($sentCsrf, fn($q) => $q['path'] === '/http/csrf'))), $hdr?->getVariable('route') ]);

	    //a 401 with the cached token: a new one, once
	    $put('control.json', [ 'revoke' => true ]);
	    [ $again, $sentAgain ] = $step('app::sapcpi-iflow', [ 'path' => 'echo', 'bodyType' => 'none', 'variable' => 'r' ], [], $rt);
	    $this->check('sapcpi: a 401 with the kept token: a new token, the call made again, once', [ 'end', [ '/http/echo', '/oauth/token', '/http/echo' ] ], [ $again?->state, array_column($sentAgain, 'path') ]);

	    // ------------------------------------------------------------------------------ Monitoring
	    $now = time();
	    $put('mpls.json', [ $mpl('AGm1', 'Orders', 'FAILED', $now - 600, 'java.net.ConnectException: Connection refused (Connection refused)', [
		[ 'Id' => 'att1', 'Name' => 'payload.xml', 'ContentType' => 'application/xml', 'PayloadSize' => 19, 'TimeStamp' => $od($now - 600), '_content' => '<order id="9"/>' ] ]),
		$mpl('AGm2', 'Orders', 'COMPLETED', $now - 500), $mpl('AGm3', 'Invoices', 'FAILED', $now - 400, 'HTTP 503 from receiver'), $mpl('AGm4', 'Orders', 'FAILED', $now - 300, str_repeat('E', 5000)),
		$mpl('AGm5', 'Orders', 'RETRY', $now - 200) ]);
	    [ $logs, $sentLogs ] = $step('app::sapcpi-monitor', [ 'operation' => 'logs', 'status' => 'FAILED', 'variable' => 'l' ]);
	    [ $orders, ] = $step('app::sapcpi-monitor', [ 'operation' => 'logs', 'status' => 'any', 'iflows' => 'Orders', 'from' => '-9 minutes', 'maxItems' => 2, 'variable' => 'l' ]);
	    $l = $logs?->getVariable('l');
	    $this->check('sapcpi: Monitoring: failed messages, newest first, over two pages (d.__next), the total from $inlinecount; JSON asked for; of an iFlow from a time, '
		. 'At most 2: truncated', [ [ 'AGm4', 'AGm3', 'AGm1' ], 3, 3, false, [ 'Orders', 'FAILED', true ], [ true, true ], [ [ 'AGm5', 'AGm4' ], true, 3 ] ], [
		array_column($l['items'] ?? [], 'messageGuid'), $l['count'] ?? null, $l['total'] ?? null, $l['truncated'] ?? null,
		[ $l['items'][0]['iflow'] ?? null, $l['items'][0]['status'] ?? null, str_ends_with((string)($l['items'][0]['logEnd'] ?? ''), 'Z') ],
		[ count(array_filter($sentLogs, fn($q) => $q['path'] === '/api/v1/MessageProcessingLogs')) === 2, str_contains((string)($sentLogs[0]['query'] ?? ''), '$format=json') ],
		[ array_column($orders?->getVariable('l')['items'] ?? [], 'messageGuid'), $orders?->getVariable('l')['truncated'] ?? null, $orders?->getVariable('l')['total'] ?? null ] ]);
	    [ $one, ] = $step('app::sapcpi-monitor', [ 'operation' => 'log', 'messageGuid' => '{{ m }}', 'variable' => 'm' ], [ 'm' => 'AGm1' ]);
	    [ $long, ] = $step('app::sapcpi-monitor', [ 'operation' => 'log', 'messageGuid' => 'AGm4', 'variable' => 'm' ]);
	    [ $ghost, ] = $step('app::sapcpi-monitor', [ 'operation' => 'log', 'messageGuid' => 'AGnope', 'variable' => 'm' ]);
	    [ $atts, ] = $step('app::sapcpi-monitor', [ 'operation' => 'attachments', 'messageGuid' => 'AGm1', 'saveContent' => true, 'variable' => 'a' ]);
	    foreach($atts?->getVariable('a')['items'] ?? [] as $a)
		if (!empty($a['file']['id']))
		    $files[] = $a['file']['id'];
	    $saved = !empty($files) ? $om->findOne('File', [ '_id' => end($files) ]) : null;
	    $this->check('sapcpi: Monitoring: one message with its error text (cut); an unknown one: the error output with SAP\'s message; its attachments, saved to Files', [
		[ 'AGm1', 'java.net.ConnectException: Connection refused (Connection refused)', 'corr-AGm1' ], 4001, 'error', true, [ 'payload.xml', 'application/xml', 19 ], '<order id="9"/>' ], [
		[ $one?->getVariable('m')['messageGuid'] ?? null, $one?->getVariable('m')['errorText'] ?? null, $one?->getVariable('m')['correlationId'] ?? null ],
		mb_strlen((string)($long?->getVariable('m')['errorText'] ?? '')), $ghost?->getVariable('route'),
		str_contains((string)$this->logLine($ghost, 'SAP CPI Monitoring log: '), "SAP Cloud Integration: Message processing log with ID 'AGnope' does not exist (Not Found)"),
		[ $atts?->getVariable('a')['items'][0]['name'] ?? null, $atts?->getVariable('a')['items'][0]['contentType'] ?? null, $atts?->getVariable('a')['items'][0]['size'] ?? null ],
		$saved ? (string)$saved->getContents() : null ]);
	    [ $arts, ] = $step('app::sapcpi-monitor', [ 'operation' => 'artifacts', 'runtimeStatus' => 'ERROR', 'variable' => 'a' ]);
	    [ $art, ] = $step('app::sapcpi-monitor', [ 'operation' => 'artifact', 'artifactId' => 'InvoicesId', 'variable' => 'a' ]);
	    $put('packages.json', [ [ 'Id' => 'Sales', 'Name' => 'Sales flows', 'Version' => '1.2.0', 'ShortText' => 'S4 to CRM', 'Vendor' => 'Acme', 'Mode' => 'EDIT_ALLOWED',
		'_artifacts' => [ [ 'Id' => 'OrdersId', 'Version' => '1.0.4', 'PackageId' => 'Sales', 'Name' => 'Orders', 'Description' => 'Orders to CRM' ] ] ] ]);
	    [ $pk, ] = $step('app::sapcpi-monitor', [ 'operation' => 'packages', 'variable' => 'p' ]);
	    [ $pa, ] = $step('app::sapcpi-monitor', [ 'operation' => 'packageArtifacts', 'packageId' => 'Sales', 'variable' => 'p' ]);
	    [ $get, ] = $step('app::sapcpi-monitor', [ 'operation' => 'api', 'apiPath' => "IntegrationRuntimeArtifacts('OrdersId')", 'variable' => 'g' ]);
	    $this->check('sapcpi: Monitoring: deployed artifacts in error; one with its error; packages and their integration flows; Call the API (a GET, decoded)', [
		[ [ 'InvoicesId', 'ERROR' ] ], [ '2.1.0', '{"message":"Unresolved property: receiverHost"}' ], [ 'Sales', 'S4 to CRM' ], [ [ 'OrdersId', '1.0.4' ] ], 'Orders' ], [
		array_map(fn($a) => [ $a['id'], $a['status'] ], $arts?->getVariable('a')['items'] ?? []), [ $art?->getVariable('a')['version'] ?? null, $art?->getVariable('a')['errorText'] ?? null ],
		[ $pk?->getVariable('p')['items'][0]['id'] ?? null, $pk?->getVariable('p')['items'][0]['shortText'] ?? null ],
		array_map(fn($a) => [ $a['id'], $a['version'] ], $pa?->getVariable('p')['items'] ?? []), $get?->getVariable('g')['Name'] ?? null ]);

	    // ------------------------------------------------------------------------------ Manage
	    [ $dep, $sentDep ] = $step('app::sapcpi-manage', [ 'operation' => 'deploy', 'artifactId' => 'OrdersId', 'version' => 'active', 'variable' => 'd' ]);
	    $post = array_values(array_filter($sentDep, fn($q) => $q['method'] === 'POST'))[0] ?? [];
	    $fetch = array_values(array_filter($sentDep, fn($q) => $q['path'] === '/api/v1/' && $q['csrf'] === 'Fetch'));
	    $this->check('sapcpi: Manage deploy: the CSRF token fetched (GET /api/v1/ with X-CSRF-Token: Fetch), the POST with it and its cookie; the task waited for until SUCCESS', [
		1, [ '/api/v1/DeployIntegrationDesigntimeArtifact', "Id='OrdersId'&Version='active'", true, true ], [ 'OrdersId', 'active', 'task-1', 'SUCCESS' ] ], [
		count($fetch), [ $post['path'] ?? null, $post['query'] ?? null, str_starts_with((string)($post['csrf'] ?? ''), 'csrf-'), str_contains((string)($post['cookie'] ?? ''), 'JSESSIONID=') ],
		[ $dep?->getVariable('d')['id'] ?? null, $dep?->getVariable('d')['version'] ?? null, $dep?->getVariable('d')['taskId'] ?? null, $dep?->getVariable('d')['status'] ?? null ] ]);
	    //without a token: refused (a request of its own); a token gone stale: fetched again once
	    $tok = $api->client($this->account->_id)->token()[0];
	    $bare = \util\Http::request('POST', "{$base}/api/v1/DeployIntegrationDesigntimeArtifact?Id='OrdersId'&Version='active'", [ 'headers' => [ 'Authorization' => "Bearer {$tok}" ] ]);
	    $cl = $api->client($this->account->_id);
	    $cl->odata('GET', 'IntegrationRuntimeArtifacts', [], null);
	    $cl->odata('POST', 'DeployIntegrationDesigntimeArtifact', [ 'Id' => "'OrdersId'", 'Version' => "'active'" ], null, [], true);
	    $put('csrf.json', [ 'token' => 'rotated', 'cookie' => 'JSESSIONID=rotated' ]);
	    $requests();
	    $stale = $cl->odata('POST', 'DeployIntegrationDesigntimeArtifact', [ 'Id' => "'OrdersId'", 'Version' => "'active'" ], null, [], true);
	    $sentStale = $requests();
	    [ $unknown, ] = $step('app::sapcpi-manage', [ 'operation' => 'deploy', 'artifactId' => 'Nope', 'wait' => false, 'variable' => 'd' ]);
	    [ $und, ] = $step('app::sapcpi-manage', [ 'operation' => 'undeploy', 'artifactId' => 'MapId', 'variable' => 'u' ]);
	    $left = json_decode((string)file_get_contents("{$dir}/artifacts.json"), true);
	    $this->check('sapcpi: a write without a CSRF token: 403 x-csrf-token: Required; a stale token: fetched again once and the write made; an unknown artifact: SAP\'s message; undeploy', [
		[ 403, 'Required' ], [ 202, [ 'POST', 'GET', 'POST' ] ], true, [ true, [ 'OrdersId', 'InvoicesId' ] ] ], [
		[ $bare['status'], $bare['headers']['x-csrf-token'] ?? null ], [ $stale['status'], array_column($sentStale, 'method') ],
		str_contains((string)$this->logLine($unknown, 'SAP CPI Manage deploy: '), 'SAP Cloud Integration: Integration design time artifact not found (Id Nope) (Not Found)'),
		[ $und?->getVariable('u')['undeployed'] ?? null, array_column($left, 'Id') ] ]);

	    //429: waited for once
	    $put('control.json', [ 'busy' => 1 ]);
	    $requests();
	    $t0 = microtime(true);
	    [ $busy, ] = $step('app::sapcpi-monitor', [ 'operation' => 'artifacts', 'variable' => 'a' ]);
	    $this->check('sapcpi: a 429: Retry-After waited for, once, then the list (two left after the undeploy)', [ 2, true ], [ $busy?->getVariable('a')['count'] ?? null, microtime(true) - $t0 >= 1 ]);
	    [ $refused, ] = $step('app::sapcpi-monitor', [ 'operation' => 'logs' ], [], $wrongSecret);
	    $this->check('sapcpi: Monitoring with a wrong secret: the error output', 'error', $refused?->getVariable('route'));

	    // ------------------------------------------------------------------------------ the failed message trigger
	    $wf = $this->workflow('cpi failed', [ $n('t', 'trigger::sapcpi-failed', [ 'credential' => (string)$api->_id, 'iflows' => '', 'retry' => false, 'escalated' => false, 'lookBack' => 2,
		'runs' => 'each', 'variable' => 'cpi', 'mode' => 'interval', 'every' => 5, 'every_unit' => 'minutes' ]), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ cpi.messageGuid }}' ]),
		$e('e1', 't', 's') ]);
	    $this->check('sapcpi: the failed message trigger\'s workflow is valid', true, $wf->validates());
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $node = $wf->nodes['t'];
	    $t = 1793500000;
	    $put('mpls.json', [ $mpl('AGt1', 'Orders', 'FAILED', $t - 30, 'old failure') ]);
	    [ $d0, $r0 ] = $T::check($wf, $node, [], $t);
	    $put('mpls.json', [ $mpl('AGt1', 'Orders', 'FAILED', $t - 30, 'old failure'), $mpl('AGt2', 'Orders', 'FAILED', $t + 100, 'Receiver down'), $mpl('AGt3', 'Orders', 'COMPLETED', $t + 110),
		$mpl('AGt4', 'Invoices', 'RETRY', $t + 120) ]);
	    [ $d1, $r1 ] = $T::check($wf, $node, $d0, $t + 300);
	    [ $d2, $r2 ] = $T::check($wf, $node, $d1, $t + 600);
	    //a log written late: ended before the last check, within the look-back
	    $put('mpls.json', [ $mpl('AGt2', 'Orders', 'FAILED', $t + 100, 'Receiver down'), $mpl('AGt5', 'Orders', 'FAILED', $t + 550, 'late one'), $mpl('AGt6', 'Orders', 'FAILED', $t + 880, 'new one') ]);
	    [ $d3, $r3 ] = $T::check($wf, $node, $d2, $t + 900);
	    $show = fn($runs) => array_map(fn($x) => [ $x->getVariable('cpi')['messageGuid'] ?? null, $x->getVariable('cpi')['errorText'] ?? null ], $runs);
	    $started = array_merge($started, $r0, $r1, $r2, $r3);
	    $this->check('sapcpi: failed message trigger: the first check notes the failed messages there; a new failure starts a run with its error, once; Completed and Retry (not chosen) '
		. 'do not; a log written late (within the look-back) still starts its run', [ [], [ [ 'AGt2', 'Receiver down' ] ], [], [ [ 'AGt5', 'late one' ], [ 'AGt6', 'new one' ] ] ],
		[ $show($r0), $show($r1), $show($r2), $show($r3) ]);
	    $this->check('sapcpi: failed message trigger: the runs queued, at the trigger; the state keeps only the ids that can come back', [ 'new', 'sapcpi', [ 'AGt6' ] ],
		[ $r1[0]?->state, $r1[0]?->trigger, array_keys((array)$d3['seen']) ]);
	    $T::$maxRuns = 2;
	    $put('mpls.json', [ $mpl('AGu1', 'Orders', 'FAILED', $t + 1000), $mpl('AGu2', 'Orders', 'FAILED', $t + 1010), $mpl('AGu3', 'Orders', 'FAILED', $t + 1020) ]);
	    [ $d4, $r4 ] = $T::check($wf, $node, $d3, $t + 1200);
	    [ $d5, $r5 ] = $T::check($wf, $node, $d4, $t + 1500);
	    $T::$maxRuns = $T::MAX_RUNS;
	    $started = array_merge($started, $r4, $r5);
	    $this->check('sapcpi: failed message trigger: at most the runs per check; the rest on the next check', [ [ 'AGu1', 'AGu2' ], [ 'AGu3' ] ],
		[ array_column($show($r4), 0), array_column($show($r5), 0) ]);
	    $batchNode = [ 'config' => [ 'runs' => 'batch', 'retry' => true ] + $node['config'] ] + $node;
	    $put('mpls.json', [ $mpl('AGv1', 'Orders', 'FAILED', $t + 1700), $mpl('AGv2', 'Invoices', 'RETRY', $t + 1710) ]);
	    [ , $r6 ] = $T::check($wf, $batchNode, $d5, $t + 1800);
	    $started = array_merge($started, $r6);
	    $now = $T::startNow($wf, $node);
	    $started = array_merge($started, $now['executions'] ?? []);
	    $this->check('sapcpi: failed message trigger: one run per check (Retry chosen too); Run in the designer: the newest failed message', [ [ 1, [ 'AGv1', 'AGv2' ] ], 'AGv1' ], [
		[ count($r6), array_column($r6[0]?->getVariable('cpi')['messages'] ?? [], 'messageGuid') ], ($now['executions'][0] ?? null)?->getVariable('cpi')['messageGuid'] ?? null ]);

	    //no secret logged or given: the logs and variables of every run of the suite, the errors
	    $texts = '';
	    foreach(array_merge($started, iterator_to_array($om->find('WfExecution', [ 'wf' => [ '$in' => $this->created ] ]), false)) as $x)
		$texts .= json_encode($x->messages()) . json_encode($x->vars ?? null) . json_encode($x->input ?? null);
	    $texts .= $thrown(fn() => $wrongSecret->test()) . $testApi . $test . $basicTest;
	    $this->check('sapcpi: no secret in the runs\' logs, variables or errors (client secret, token, private key)', [ false, false, false ], [
		str_contains($texts, $secret), (bool)preg_match('/tok-\d+-[0-9a-f]{8}/', $texts), str_contains($texts, trim(explode("\n", trim($keyPem))[1] ?? 'none')) ]);
	} finally {
	    $R::$testing = false;
	    $R::forget();
	    $T::$maxRuns = $T::MAX_RUNS;
	    foreach($started as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf)
		\models\TriggerState::beforeWorkflowDelete($wf);
	    foreach($files as $fid) {
		try {
		    \models\File::_bucket()->delete(new \MongoDB\BSON\ObjectId((string)$fid));
		} catch (\Throwable $ex) {
		}
	    }
	    foreach($creds as $c)
		$c->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") ?: [] as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
