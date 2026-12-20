<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: a fake FortiSIEM Supervisor (REST API as in the Integration API Guide 6.7.4) for the check suite (checks.php: fortisiem), run by PHP's built-in server:
    FSM_STATE=<a folder> php -S 127.0.0.1:<port> FortiSiemTestServer.php
	Basic super/admin:fsmpass; each request appended to <state>/requests.jsonl (method, path, query, body); state in <state>/state.json
	GET  config/Domain                                 XML: Super, ACME
	POST pub/incident                                  incidents 101 (HIGH 10, active), 102 (LOW 3, active), 103 (MEDIUM 7, cleared): filters status / incidentId, orderBy, start / size
	GET  pub/incident/triggeringEvents                 2 events
	POST incident/external                             comments, incidentStatus (2: cleared)
	POST pub/incident/update/<id>                      the external ticket (incidentExtTicketId required)
	POST query/eventQuery -> "77,<expire>"; GET query/progress/<id> 50 then 100; GET query/events/<id>/<b>/<e>   XML, 3 events, totalCount 3
	GET  cmdbDeviceInfo/devices, device?ip=, deviceInfo/monitoredDevices   XML; GET device/list   JSON
	watchlist/all, /<id>, /value, addTo, entry/delete, entry/active   { response, status }
*/

$state = getenv('FSM_STATE') ?: sys_get_temp_dir();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$headers = array_change_key_case(getallheaders(), CASE_LOWER);
$raw = (string)file_get_contents('php://input');
$body = json_decode($raw, true);
file_put_contents("{$state}/requests.jsonl", json_encode([ 'method' => $method, 'path' => $path, 'query' => $_GET, 'body' => $body ?? $raw ], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);

$json = function($d, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($d, JSON_UNESCAPED_SLASHES);
    exit;
};
$xml = function($x, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . $x;
    exit;
};
$text = function($t) {
    header('Content-Type: text/plain');
    echo $t;
    exit;
};
if (($headers['authorization'] ?? '') !== 'Basic ' . base64_encode('super/admin:fsmpass')) {
    http_response_code(401);
    echo '<html><body>Unauthorized</body></html>';
    exit;
}

$now = (int)floor(microtime(true) * 1000);
$s = is_file("{$state}/state.json") ? json_decode(file_get_contents("{$state}/state.json"), true) : [
    'incidents' => [
	[ 'incidentId' => 101, 'incidentTitle' => 'Brute force on web01', 'eventName' => 'Excessive Denied Connections', 'eventType' => 'PH_RULE_BRUTE_FORCE', 'eventSeverity' => 10,
	    'eventSeverityCat' => 'HIGH', 'incidentStatus' => 0, 'incidentFirstSeen' => $now - 600000, 'incidentLastSeen' => $now - 60000, 'incidentSrc' => 'srcIpAddr:198.51.100.7,',
	    'incidentTarget' => 'hostIpAddr:10.0.0.5, hostName:web01,', 'customer' => 'Super', 'count' => 12 ],
	[ 'incidentId' => 102, 'incidentTitle' => 'SNMP service down on sw02', 'eventName' => 'SNMP Service Unavailable', 'eventType' => 'PH_RULE_SNMP_DOWN', 'eventSeverity' => 3,
	    'eventSeverityCat' => 'LOW', 'incidentStatus' => 0, 'incidentFirstSeen' => $now - 300000, 'incidentLastSeen' => $now - 30000, 'incidentSrc' => '',
	    'incidentTarget' => 'hostIpAddr:10.0.0.9,', 'customer' => 'ACME', 'count' => 1 ],
	[ 'incidentId' => 103, 'incidentTitle' => 'Malware found on pc17', 'eventName' => 'Malware Found', 'eventType' => 'PH_RULE_MALWARE', 'eventSeverity' => 7,
	    'eventSeverityCat' => 'MEDIUM', 'incidentStatus' => 2, 'incidentFirstSeen' => $now - 900000, 'incidentLastSeen' => $now - 120000, 'incidentSrc' => '',
	    'incidentTarget' => 'hostName:pc17,', 'customer' => 'Super', 'count' => 1 ],
    ],
    'watchlists' => [ [ 'id' => 500, 'displayName' => 'Blocked IPs', 'valueType' => 'IP', 'topGroup' => true, 'entries' => [
	[ 'id' => 9001, 'entryValue' => '203.0.113.9', 'state' => 'Enabled', 'ageOut' => '1w' ] ] ] ],
    'progress' => 0,
];
$save = function() use (&$s, $state) {
    file_put_contents("{$state}/state.json", json_encode($s));
};

if ($path === '/phoenix/rest/config/Domain')
    $xml('<response><result><domains><domain><domainId>1</domainId><name>Super</name></domain><domain><domainId>2000</domainId><name>ACME</name>'
	. '<includeRange>10.0.0.0-10.0.255.255</includeRange></domain></domains></result></response>');

if ($path === '/phoenix/rest/pub/incident' && $method === 'POST') {
    $f = (array)($body['filters'] ?? []);
    if (empty($f['incidentId']) && (!isset($body['timeFrom']) || !isset($body['timeTo'])))
	$json([ 'message' => 'timeFrom and timeTo are required' ], 400);
    $list = array_values(array_filter($s['incidents'], function($i) use ($f, $body) {
	if (isset($f['incidentId']))
	    return in_array($i['incidentId'], $f['incidentId']);
	if (isset($f['status']) && !in_array($i['incidentStatus'], $f['status']))
	    return false;
	return $i['incidentLastSeen'] >= $body['timeFrom'] && $i['incidentLastSeen'] <= $body['timeTo'];
    }));
    $by = (string)($body['orderBy'] ?? 'incidentLastSeen');
    usort($list, fn($a, $b) => ($a[$by] <=> $b[$by]) * (!empty($body['descending']) ? -1 : 1));
    $json([ 'total' => count($list), 'start' => (int)($body['start'] ?? 0), 'size' => (int)($body['size'] ?? 500),
	'data' => array_slice($list, (int)($body['start'] ?? 0), (int)($body['size'] ?? 500)) ]);
}
if ($path === '/phoenix/rest/pub/incident/triggeringEvents')
    $json([ [ 'id' => 6482650188627892000, 'custId' => 1, 'eventType' => 'FortiGate-traffic-deny', 'receiveTime' => $now - 60000, 'rawMessage' => 'deny 198.51.100.7' ],
	[ 'id' => 6482650188627892001, 'custId' => 1, 'eventType' => 'FortiGate-traffic-deny', 'receiveTime' => $now - 59000, 'rawMessage' => 'deny 198.51.100.7' ] ]);
if ($path === '/phoenix/rest/incident/external' && $method === 'POST') {
    foreach($s['incidents'] as &$i)
	if ((string)$i['incidentId'] === (string)($body['incidentId'] ?? '')) {
	    if (isset($body['comments']))
		$i['incidentComments'] = $body['comments'];
	    if (isset($body['incidentStatus']))
		$i['incidentStatus'] = (int)$body['incidentStatus'];
	    $save();
	    http_response_code(200);
	    exit;
	}
    http_response_code(400);
    echo 'Incident not found';
    exit;
}
if (preg_match('~^/phoenix/rest/pub/incident/update/(\d+)$~', $path, $m) && $method === 'POST') {
    if (empty($body['incidentExtTicketId']))
	$json([ 'message' => 'incidentExtTicketId is required' ], 400);
    foreach($s['incidents'] as &$i)
	if ($i['incidentId'] === (int)$m[1]) {
	    $i = array_replace($i, $body);
	    $save();
	    $json([ 'result' => 'success' ]);
	}
    $json([ 'message' => 'no such incident' ], 404);
}

if ($path === '/phoenix/rest/query/eventQuery' && $method === 'POST') {
    if (!str_contains($raw, '<SingleEvtConstr>'))
	$xml('<response><result><error code="255"><description>bad query</description></error></result></response>');
    $s['progress'] = 0;
    $s['query'] = $raw;
    $save();
    $text('77,' . ($now + 600000));
}
if (preg_match('~^/phoenix/rest/query/progress/77,\d+$~', $path)) {
    $s['progress'] = min(100, $s['progress'] + 50);
    $save();
    $text((string)$s['progress']);
}
if (preg_match('~^/phoenix/rest/query/events/77,\d+/(\d+)/(\d+)$~', $path, $m)) {
    $all = [];
    foreach([ '198.51.100.7', '198.51.100.8', '198.51.100.9' ] as $n => $ip)
	$all[] = '<event><id>' . (900 + $n) . '</id><eventType>Win-Security-4625</eventType><receiveTime>' . ($now - $n * 1000) . '</receiveTime><custId>1</custId>'
	    . '<attributes><attribute name="srcIpAddr">' . $ip . '</attribute><attribute name="user">jdoe</attribute></attributes></event>';
    $xml('<queryResult><events>' . implode('', array_slice($all, (int)$m[1], (int)$m[2] - (int)$m[1])) . '</events><result totalCount="3"/></queryResult>');
}

if ($path === '/phoenix/rest/cmdbDeviceInfo/devices')
    $xml('<devices><device><name>web01</name><accessIp>10.0.0.5</accessIp><deviceType><vendor>Microsoft</vendor><model>Windows</model></deviceType></device>'
	. '<device><name>sw02</name><accessIp>10.0.0.9</accessIp><deviceType><vendor>Cisco</vendor><model>IOS</model></deviceType></device></devices>');
if ($path === '/phoenix/rest/cmdbDeviceInfo/device')
    ($_GET['ip'] ?? '') === '10.0.0.5' ? $xml('<device><name>web01</name><accessIp>10.0.0.5</accessIp><interfaces><interface><name>eth0</name></interface></interfaces></device>')
	: $xml('<response><result><error code="1"><description>device not found</description></error></result></response>', 404);
if ($path === '/phoenix/rest/device/list')
    $json(array_values(array_filter([ [ 'id' => 968352, 'orgId' => 1, 'orgName' => 'Super', 'hostName' => 'web01', 'accessIp' => '10.0.0.5', 'deviceType' => 'Microsoft Windows' ] ],
	fn($d) => ($_GET['accessIp'] ?? '') === $d['accessIp'] || (($_GET['name'] ?? '') !== '' && str_contains($d['hostName'], $_GET['name'])))));

if ($path === '/phoenix/rest/watchlist/all')
    $json([ 'response' => $s['watchlists'], 'status' => 'Success' ]);
if ($path === '/phoenix/rest/watchlist/value')
    $json([ 'response' => array_values(array_filter($s['watchlists'], fn($w) => in_array($_GET['entryValue'] ?? '', array_column($w['entries'], 'entryValue'), true))), 'status' => 'Success' ]);
if ($path === '/phoenix/rest/watchlist/addTo' && $method === 'POST') {
    foreach($s['watchlists'] as &$w)
	if ((string)$w['id'] === (string)($_GET['watchlistId'] ?? '')) {
	    $ids = [];
	    foreach((array)$body as $e) {
		if (empty($e['entryValue']))
		    $json([ 'response' => 'Error while adding entries to watch lists - WatchListEntry must have entryValue field', 'status' => 'Failed' ]);
		$e['id'] = 9100 + count($w['entries']);
		$e['state'] = 'Enabled';
		$w['entries'][] = $e;
		$ids[] = $e['id'];
	    }
	    $save();
	    $json([ 'response' => 'Successfully added to watch list - [' . implode(',', $ids) . ']', 'status' => 'Success' ]);
	}
    $json([ 'response' => 'No such watch list', 'status' => 'Failed' ]);
}
if ($path === '/phoenix/rest/watchlist/entry/delete' && $method === 'POST') {
    foreach($s['watchlists'] as &$w)
	$w['entries'] = array_values(array_filter($w['entries'], fn($e) => !in_array($e['id'], (array)$body)));
    $save();
    $json([ 'response' => 'Deleted entries - [' . implode(',', (array)$body) . ']', 'status' => 'Success' ]);
}
if ($path === '/phoenix/rest/watchlist/entry/active' && $method === 'POST') {
    foreach($s['watchlists'] as &$w)
	if ((string)$w['id'] === (string)($_GET['watchlistId'] ?? ''))
	    foreach($w['entries'] as &$e)
		if ($e['entryValue'] === ($_GET['value'] ?? null)) {
		    $e['state'] = ($_GET['state'] ?? '') === 'true' ? 'Enabled' : 'Disabled';
		    $save();
		    $json([ 'response' => $e, 'status' => 'Success' ]);
		}
    $json([ 'response' => "Can't update state of watch list entry - No such watch list entry exists", 'status' => 'Failed' ]);
}
if (preg_match('~^/phoenix/rest/watchlist/(\d+)$~', $path, $m)) {
    foreach($s['watchlists'] as $w)
	if ((string)$w['id'] === $m[1])
	    $json([ 'response' => [ $w ], 'status' => 'Success' ]);
    $json([ 'response' => "DyWatchList@{$m[1]} was not found", 'status' => 'Failed' ]);
}

http_response_code(404);
echo 'Not found';
