<?php

/*
    CLD: 2026-12-26T15:00:00+02:00: the check suite's CVE sources (plugins\ThreatIntel\util\Cve::$testing), each under /<source>/, their answers cut from the real ones;
    the requests in <state>/requests.jsonl; <state>/down-<source>: that one answers 500; <state>/busy: NVD answers 429 once
*/

$state = getenv('CVE_STATE') ?: sys_get_temp_dir();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
[ , $source ] = explode('/', $path);
$body = json_decode((string)file_get_contents('php://input'), true);
//PHP makes $filter a plain key
file_put_contents("{$state}/requests.jsonl", json_encode([ 'source' => $source, 'path' => $path, 'query' => $_GET, 'body' => $body ]) . "\n", FILE_APPEND);
$answer = function($data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
};
if (is_file("{$state}/down-{$source}"))
    $answer([ 'message' => 'down' ], 500);
$id = strtoupper(preg_match('/CVE-\d+-\d+/i', urldecode($_SERVER['REQUEST_URI']), $m) ? $m[0] : '');
$known = $id === 'CVE-2024-6387';
switch($source) {
    case 'nvd':
	if (is_file("{$state}/busy")) {
	    unlink("{$state}/busy");
	    $answer([], 429);
	}
	$cve = fn($i, $score) => [ 'cve' => [ 'id' => $i, 'published' => '2024-07-01T13:15:06.467', 'lastModified' => '2026-01-01T00:00:00.000', 'vulnStatus' => 'Analyzed',
	    'descriptions' => [ [ 'lang' => 'es', 'value' => 'no' ], [ 'lang' => 'en', 'value' => "A race\r\ncondition" ] ], 'weaknesses' => [ [ 'description' => [ [ 'lang' => 'en', 'value' => 'CWE-364' ] ] ] ],
	    'metrics' => [ 'cvssMetricV31' => [ [ 'type' => 'Secondary', 'cvssData' => [ 'version' => '3.1', 'baseScore' => 1.0, 'baseSeverity' => 'LOW', 'vectorString' => 'x' ] ],
		[ 'type' => 'Primary', 'cvssData' => [ 'version' => '3.1', 'baseScore' => $score, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:N' ] ] ] ],
	    'references' => [ [ 'url' => 'https://example.com/a' ], [ 'url' => 'https://example.com/a' ] ] ] ];
	if (isset($_GET['cveId']))
	    $answer($_GET['cveId'] === 'CVE-2099-99999' ? [ 'totalResults' => 0, 'vulnerabilities' => [] ] : [ 'totalResults' => 1, 'vulnerabilities' => [ $cve($_GET['cveId'], 8.1) ] ]);
	//5 of them, the oldest first
	$all = array_map(fn($i) => $cve("CVE-2024-100{$i}", 7.5), range(1, 5));
	$answer([ 'totalResults' => 5, 'vulnerabilities' => array_slice($all, (int)($_GET['startIndex'] ?? 0), (int)$_GET['resultsPerPage']) ]);
    case 'epss':
	$answer([ 'status' => 'OK', 'data' => array_values(array_map(fn($c) => [ 'cve' => $c, 'epss' => '0.900000000', 'percentile' => '0.990000000', 'date' => '2026-12-25' ], array_filter(explode(',', $_GET['cve']), fn($c) => $c !== 'CVE-2099-99999'))) ]);
    case 'kev':
    case 'kevcopy':
	$answer([ 'vulnerabilities' => [ [ 'cveID' => 'CVE-2024-6387', 'dateAdded' => '2024-07-02', 'dueDate' => '2024-07-23', 'knownRansomwareCampaignUse' => 'Known', 'requiredAction' => 'Update' ] ] ]);
    case 'redhat':
	if (!$known)
	    $answer('{"message":"Not Found"}', 404);
	$r = [ 'product_name' => 'Red Hat Enterprise Linux 9', 'release_date' => '2024-07-03T00:00:00Z', 'advisory' => 'RHSA-2024:4312', 'package' => 'openssh-0:8.7p1-38.el9_4.1' ];
	$answer([ 'threat_severity' => 'Important', 'bugzilla' => [ 'description' => 'regreSSHion' ], 'statement' => 's', 'mitigation' => [ 'value' => 'LoginGraceTime 0' ],
	    'affected_release' => [ $r + [ 'cpe' => 'a' ], $r + [ 'cpe' => 'o' ], [ 'product_name' => 'OpenShift 4', 'package' => 'openshift4/x:v4.1', 'advisory' => 'RHSA-1' ] ],
	    'package_state' => [ [ 'product_name' => 'Red Hat Enterprise Linux 8', 'fix_state' => 'Not affected', 'package_name' => 'openssh' ], [ 'product_name' => 'Red Hat Enterprise Linux 7', 'fix_state' => 'Will not fix', 'package_name' => 'openssh' ] ] ]);
    case 'ubuntu':
	if (!$known)
	    $answer([ 'message' => 'does not exist' ], 404);
	$answer([ 'priority' => 'high', 'mitigation' => 'other', 'notices' => [ [ 'id' => 'USN-2', 'title' => 'T2', 'published' => '2024-08-01T00:00:00', 'release_packages' => [ 'noble' => [] ] ],
	    [ 'id' => 'USN-1', 'title' => 'T1', 'published' => '2024-07-01T00:00:00', 'release_packages' => [ 'jammy' => [] ] ] ], 'packages' => [ [ 'name' => 'openssh', 'statuses' => [
	    [ 'release_codename' => 'jammy', 'status' => 'released', 'pocket' => 'security', 'description' => '1:8.9p1-3ubuntu0.10' ], [ 'release_codename' => 'focal', 'status' => 'needed', 'pocket' => 'esm-infra', 'description' => '' ],
	    [ 'release_codename' => 'trusty', 'status' => 'DNE', 'pocket' => 'security', 'description' => '' ], [ 'release_codename' => 'bionic', 'status' => 'not-affected', 'pocket' => 'security', 'description' => 'old' ] ] ] ] ]);
    case 'microsoft':
	if ($id !== 'CVE-2024-38063')
	    $answer([ '@odata.count' => 0, 'value' => [] ]);
	if (str_ends_with($path, 'vulnerability'))
	    $answer([ 'value' => [ [ 'severity' => 'Critical', 'cveTitle' => 'TCP/IP' ] ] ]);
	//two pages
	$rows = [ [ 'product' => 'Windows Server 2022', 'releaseDate' => '2024-08-13T07:00:00Z', 'kbArticles' => [ [ 'articleName' => '5041160', 'fixedBuildNumber' => '10.0.20348.2655', 'articleUrl' => 'https://support.microsoft.com/help/5041160' ] ] ],
	    [ 'product' => 'Windows 10', 'kbArticles' => [] ] ];
	$answer([ '@odata.count' => 2, 'value' => array_slice($rows, (int)($_GET['$skip'] ?? 0), 1) ]);
    case 'osv':
	if (($body['package']['ecosystem'] ?? '') === 'nonsense')
	    $answer([ 'code' => 3, 'message' => 'invalid ecosystem' ], 400);
	if (($body['package']['name'] ?? '') !== '@a/b' || $body['version'] !== '1.0.0')
	    $answer(new stdClass());
	$v = fn($i, $more = []) => $more + [ 'id' => "GHSA-{$i}", 'summary' => 'bad', 'aliases' => [ "CVE-2024-000{$i}", 'X-1' ], 'database_specific' => [ 'severity' => 'HIGH' ], 'severity' => [ [ 'type' => 'CVSS_V3', 'score' => 'CVSS:3.1/x' ] ],
	    'affected' => [ [ 'package' => [ 'name' => '@a/b', 'ecosystem' => 'npm' ], 'ranges' => [ [ 'type' => 'SEMVER', 'events' => [ [ 'introduced' => '0' ], [ 'fixed' => '1.0.1' ] ] ], [ 'type' => 'GIT', 'events' => [ [ 'fixed' => 'abc' ] ] ] ] ],
		[ 'package' => [ 'name' => 'other', 'ecosystem' => 'npm' ], 'ranges' => [ [ 'type' => 'SEMVER', 'events' => [ [ 'fixed' => '9.9' ] ] ] ] ] ] ];
	$answer(isset($body['page_token']) ? [ 'vulns' => [ $v(2), $v(3, [ 'withdrawn' => '2025-01-01T00:00:00Z' ]) ] ] : [ 'vulns' => [ $v(1) ], 'next_page_token' => 'p2' ]);
}
$answer([ 'message' => 'no such path' ], 404);
