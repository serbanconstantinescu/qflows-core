<?php

/*
    CLD: 2026-12-26T15:00:00+02:00: CVE Intelligence - what public sources publish about vulnerabilities, as fields (util\Cve); no credential, read only. Operations:
	lookup      CVEs: description, CVSS, EPSS, exploited or not (CISA's catalog): { items, count, exploited, first, notFound, invalid, failed }
	search      the newest CVEs of a product or keyword: { items, count, total, truncated, failed }
	advisories  one CVE at Red Hat, Ubuntu, Microsoft: { cve, known, fixes, unfixed, notAffected, vendors, mitigation, answered, failed }
	packages    versions of packages in OSV: { items, count, vulnerable, vulnerabilities, invalid, failed }
    A source that does not answer is in `failed`, and what it would give is null (`exploited` null: not known), never false or "none"; when none answers it is the step's error
*/

namespace plugins\ThreatIntel\models\node;

use plugins\ThreatIntel\util\Cve;

class NodeAppCve extends \models\node\NodeAppOperations {
    public static $name = 'cve';
    public static $label = 'CVE Intelligence';
    public static $icon = 'bi-bug';
    public static $category = 'security';
    public static $defaultOperation = 'lookup';
    public static $defaultVariable = 'cve';

    const OPERATIONS = [
	'lookup' => 'Look up CVEs',
	'search' => 'Search CVEs',
	'advisories' => 'Vendor advisories and fixes',
	'packages' => 'Check packages',
    ];
    const WRITES = [];
    const LISTS = [ 'search' ];
    const DEFAULT_ITEMS = 20;
    const MAX_ITEMS = 200;
    const SEVERITIES = [ '' => 'Any', 'LOW' => 'Low', 'MEDIUM' => 'Medium', 'HIGH' => 'High', 'CRITICAL' => 'Critical' ];
    const MAX_CVES = 100;
    const MAX_PACKAGES = 100;
    //NVD's longest range
    const MAX_DAYS = 120;

    protected static function operationFields() {
	return [
	    self::field('cves', 'CVEs', [ 'lookup' ], [ 'required' => true, 'help' => 'One or more, separated by commas or new lines (or a list), e.g. CVE-2024-3094. At most ' . self::MAX_CVES,
		'ui' => [ 'expression' => 'text' ] ]),
	    self::field('keyword', 'Product or keyword', [ 'search' ], [ 'help' => 'Every word must be in the description, e.g. openssh. Empty: any, with Published in the last',
		'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('severity', 'Severity', [ 'search' ], [ 'type' => 'select', 'default' => '', 'choices' => self::SEVERITIES, 'ui' => [ 'width' => 3 ] ]),
	    self::field('days', 'Published in the last (days)', [ 'search' ], [ 'help' => 'From 1 to ' . self::MAX_DAYS . '; empty: any time', 'ui' => [ 'expression' => 'text', 'width' => 3 ] ]),
	    self::field('cve', 'CVE', [ 'advisories' ], [ 'required' => true, 'ui' => [ 'expression' => 'text', 'width' => 4 ] ]),
	    self::field('product', 'Only the products', [ 'advisories' ], [ 'help' => 'Parts of their names, separated by commas, e.g. Enterprise Linux 9, Ubuntu 22.04. Empty: all', 'ui' => [ 'expression' => 'text', 'width' => 8 ] ]),
	    self::field('vendors', 'Vendors', [ 'advisories' ], [ 'type' => 'select', 'multiple' => true, 'default' => [], 'choices' => Cve::VENDORS, 'help' => 'Empty: all' ]),
	    self::field('packages', 'Packages', [ 'packages' ], [ 'type' => 'textarea', 'required' => true,
		'help' => 'name@version, one on a line, or a list of { name, version, ecosystem }. At most ' . self::MAX_PACKAGES, 'ui' => [ 'rows' => 4, 'expression' => 'text' ] ]),
	    self::field('ecosystem', 'Ecosystem', [ 'packages' ], [ 'default' => 'npm', 'help' => 'As OSV names it: npm, PyPI, Packagist, Maven, NuGet, Go, RubyGems, crates.io, AlmaLinux:9, Debian:12, Ubuntu:22.04:LTS',
		'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	];
    }

    protected static function resultOf($operation) {
	$failed = [ 'type' => 'array', 'info' => 'the sources that did not answer', 'items' => [ 'type' => 'object', 'fields' => [ 'source' => [ 'type' => 'string' ], 'error' => [ 'type' => 'string' ] ] ] ];
	$cve = [ 'type' => 'object', 'info' => 'a CVE', 'fields' => [
	    'cve' => [ 'type' => 'string' ],
	    'found' => [ 'type' => 'boolean', 'info' => 'NVD has it; null when NVD did not answer' ],
	    'description' => [ 'type' => 'string' ],
	    'score' => [ 'type' => 'number', 'info' => 'CVSS, 0 to 10; null when not scored' ],
	    'severity' => [ 'type' => 'string', 'info' => 'LOW, MEDIUM, HIGH or CRITICAL' ],
	    'cvss' => [ 'type' => 'object', 'info' => '{ score, severity, vector, version }' ],
	    'epss' => [ 'type' => 'number', 'info' => 'the probability, 0 to 1, that it is exploited in the next 30 days' ],
	    'percentile' => [ 'type' => 'number', 'info' => 'the share of CVEs with a lower EPSS, 0 to 1' ],
	    'exploited' => [ 'type' => 'boolean', 'info' => 'in CISA\'s catalog of exploited vulnerabilities; null when it could not be read' ],
	    'kev' => [ 'type' => 'object', 'info' => '{ added, due, ransomware, action } when exploited' ],
	    'cwe' => [ 'type' => 'array' ],
	    'published' => [ 'type' => 'string' ],
	    'references' => [ 'type' => 'array', 'info' => 'the first 10 addresses' ],
	] ];
	if ($operation === 'lookup')
	    return [ 'type' => 'object', 'info' => '{ items, count, exploited, first, notFound, invalid, failed }', 'fields' => [
		'items' => [ 'type' => 'array', 'items' => $cve ],
		'count' => [ 'type' => 'number' ],
		'exploited' => [ 'type' => 'array', 'info' => 'the CVEs known to be exploited' ],
		'first' => $cve,
		'notFound' => [ 'type' => 'array', 'info' => 'the CVEs NVD does not have' ],
		'invalid' => [ 'type' => 'array', 'info' => 'the texts without a CVE' ],
		'failed' => $failed,
	    ] ];
	if ($operation === 'search')
	    return [ 'type' => 'object', 'info' => '{ items, count, total, truncated, failed }', 'fields' => [
		'items' => [ 'type' => 'array', 'info' => 'the newest first', 'items' => $cve ],
		'count' => [ 'type' => 'number' ],
		'total' => [ 'type' => 'number', 'info' => 'all the matching CVEs' ],
		'truncated' => [ 'type' => 'boolean', 'info' => 'more than At most' ],
		'failed' => $failed,
	    ] ];
	if ($operation === 'advisories')
	    return [ 'type' => 'object', 'info' => '{ cve, known, fixes, unfixed, notAffected, vendors, mitigation, answered, failed }', 'fields' => [
		'known' => [ 'type' => 'boolean', 'info' => 'a vendor has it; null when none has and one did not answer' ],
		'fixes' => [ 'type' => 'array', 'info' => 'the versions that fix it', 'items' => [ 'type' => 'object', 'fields' => [
		    'vendor' => [ 'type' => 'string', 'info' => 'redhat, ubuntu or microsoft' ],
		    'product' => [ 'type' => 'string' ],
		    'package' => [ 'type' => 'string' ],
		    'version' => [ 'type' => 'string', 'info' => 'the first version (Windows: the build) with the fix' ],
		    'advisory' => [ 'type' => 'string', 'info' => 'RHSA, USN or KB' ],
		    'date' => [ 'type' => 'string' ],
		    'url' => [ 'type' => 'string' ],
		] ] ],
		'unfixed' => [ 'type' => 'array', 'info' => 'affected, or not decided, without a fix: { vendor, product, package, state }' ],
		'notAffected' => [ 'type' => 'array', 'info' => '{ vendor, product, package, state }' ],
		'vendors' => [ 'type' => 'object', 'info' => 'by vendor that has it: { severity, title, statement, url }' ],
		'mitigation' => [ 'type' => 'string', 'info' => 'what to do until it is patched, when a vendor says; else null' ],
		'answered' => [ 'type' => 'array' ],
		'failed' => $failed,
	    ] ];
	return [ 'type' => 'object', 'info' => '{ items, count, vulnerable, vulnerabilities, invalid, failed }', 'fields' => [
	    'items' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'info' => 'a package', 'fields' => [
		'name' => [ 'type' => 'string' ],
		'version' => [ 'type' => 'string' ],
		'ecosystem' => [ 'type' => 'string' ],
		'vulnerable' => [ 'type' => 'boolean', 'info' => 'null when it could not be checked' ],
		'vulnerabilities' => [ 'type' => 'array', 'info' => '{ id, cves, severity, vector, summary, fixed, published, url }; fixed: the versions that fix it' ],
	    ] ] ],
	    'count' => [ 'type' => 'number', 'info' => 'the packages checked' ],
	    'vulnerable' => [ 'type' => 'number', 'info' => 'those with a known vulnerability' ],
	    'vulnerabilities' => [ 'type' => 'number', 'info' => 'all of them' ],
	    'invalid' => [ 'type' => 'array', 'info' => 'the texts without a name and a version' ],
	    'failed' => [ 'type' => 'array', 'info' => 'the packages not checked: { source, error }' ],
	] ];
    }

    //the CVE in a text, in capitals; null: none
    private static function cveIn($text) {
	return preg_match('/\bCVE-\d{4}-\d{4,}\b/i', (string)$text, $m) ? strtoupper($m[0]) : null;
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$this->client = new Cve($this->timeout);
	return $this->{'run' . ucfirst($operation)}($text, $value);
    }

    //EPSS and the exploited ones into the records $items, those that do not answer into $failed
    private function enrich(array $items, array &$failed) {
	$epss = $kev = null;
	try {
	    $epss = $this->client->epss(array_column($items, 'cve'));
	} catch (\RuntimeException $e) {
	    $failed[] = [ 'source' => 'epss', 'error' => $e->getMessage() ];
	}
	try {
	    $kev = $this->client->kev();
	} catch (\RuntimeException $e) {
	    $failed[] = [ 'source' => 'kev', 'error' => $e->getMessage() ];
	}
	return array_map(fn($i) => $i + [ 'epss' => $epss[$i['cve']][0] ?? null, 'percentile' => $epss[$i['cve']][1] ?? null, 'exploited' => $kev === null ? null : isset($kev[$i['cve']]), 'kev' => $kev[$i['cve']] ?? null ], $items);
    }

    private function runLookup($text, $value) {
	$ids = $invalid = [];
	foreach(self::texts($value('cves')) as $p) {
	    $p = is_array($p) ? ($p['cve'] ?? $p['id'] ?? '') : $p;
	    if ($id = self::cveIn($p))
		$ids[$id] = [ 'cve' => $id ];
	    else
		$invalid[] = mb_substr((string)$p, 0, 60);
	}
	if (!$ids)
	    throw new \RuntimeException($invalid ? 'CVEs: none valid (`' . implode('`, `', array_slice($invalid, 0, 5)) . '`)' : 'CVEs: none given');
	if (count($ids) > self::MAX_CVES)
	    throw new \RuntimeException('CVEs: more than ' . self::MAX_CVES);
	//EPSS and the catalog first: one request each; NVD, one for each CVE, takes the time that is left
	$failed = [];
	$items = $this->enrich(array_values($ids), $failed);
	$blank = [ 'found' => null, 'description' => null, 'score' => null, 'severity' => null, 'cvss' => null, 'cwe' => [], 'status' => null, 'published' => null, 'modified' => null, 'references' => [] ];
	$error = null;
	$missed = 0;
	foreach($items as &$i) {
	    if ($error === null)
		try {
		    $i = ($this->client->cve($i['cve'])[0] ?? [ 'found' => false ] + $blank) + $i;
		    continue;
		} catch (\RuntimeException $e) {
		    $error = $e->getMessage();
		}
	    $i += $blank;
	    $missed++;
	}
	unset($i);
	if ($error !== null)
	    $failed[] = [ 'source' => 'nvd', 'error' => $error . ($missed < count($items) ? " (for {$missed} of " . count($items) . ' CVEs)' : '') ];
	if (count($failed) === 3 && $missed === count($items))
	    throw new \RuntimeException('no source answered: ' . self::failedText($failed));
	$exploited = array_column(array_filter($items, fn($i) => $i['exploited'] === true), 'cve');
	return [ [ 'items' => $items, 'count' => count($items), 'exploited' => $exploited, 'first' => $items[0], 'notFound' => array_column(array_filter($items, fn($i) => $i['found'] === false), 'cve'),
	    'invalid' => $invalid, 'failed' => $failed ], \util\Format::plural(count($items), 'CVE', 'CVEs') . ($items[0]['exploited'] === null ? '' : ', ' . count($exploited) . ' exploited') . self::failures($failed) ];
    }

    private function runSearch($text, $value) {
	$keyword = $text('keyword');
	$days = $this->intOf($text, 'days', 'Published in the last', 1, self::MAX_DAYS, 0);
	if ($keyword === '' && !$days)
	    throw new \RuntimeException('Product or keyword: none given, nor Published in the last');
	$severity = (string)$this->cfg('severity', '');
	[ $items, $total ] = $this->client->search($keyword, isset(self::SEVERITIES[$severity]) ? $severity : '', $days, $this->maxItems());
	$failed = [];
	if ($items)
	    $items = $this->enrich($items, $failed);
	return [ [ 'items' => $items, 'count' => count($items), 'total' => $total, 'truncated' => $total > count($items), 'failed' => $failed ],
	    \util\Format::plural(count($items), 'CVE', 'CVEs') . ($total > count($items) ? " of {$total}" : '') . self::failures($failed) ];
    }

    private function runAdvisories($text, $value) {
	$id = self::cveIn($text('cve'));
	if ($id === null)
	    throw new \RuntimeException('CVE: ' . ($text('cve') === '' ? 'none given' : 'not one: `' . mb_substr($text('cve'), 0, 60) . '`'));
	$chosen = array_intersect(array_keys(Cve::VENDORS), (array)$this->cfg('vendors', [])) ?: array_keys(Cve::VENDORS);
	$only = array_map('mb_strtolower', self::texts($text('product')));
	$mine = fn($row) => !$only || array_filter($only, fn($o) => str_contains(mb_strtolower($row['product']), $o));
	$out = [ 'cve' => $id, 'known' => null, 'fixes' => [], 'unfixed' => [], 'notAffected' => [], 'vendors' => [], 'mitigation' => null, 'answered' => [], 'failed' => [] ];
	//Ubuntu may take half a minute for one it does not have: last
	foreach(array_intersect([ 'redhat', 'microsoft', 'ubuntu' ], $chosen) as $v) {
	    try {
		$d = $this->client->vendor($v, $id);
	    } catch (\RuntimeException $e) {
		$out['failed'][] = [ 'source' => $v, 'error' => $e->getMessage() ];
		continue;
	    }
	    $out['answered'][] = $v;
	    if ($d === null)
		continue;
	    foreach([ 'fixes', 'unfixed', 'notAffected' ] as $k)
		$out[$k] = array_merge($out[$k], array_values(array_filter($d[$k], $mine)));
	    $out['mitigation'] ??= $d['mitigation'];
	    $out['vendors'][$v] = [ 'severity' => $d['severity'], 'title' => $d['title'], 'statement' => $d['statement'], 'url' => $d['url'] ];
	}
	if (!$out['answered'])
	    throw new \RuntimeException('no vendor answered: ' . self::failedText($out['failed']));
	$out['known'] = $out['vendors'] ? true : ($out['failed'] ? null : false);
	return [ $out, "{$id}: " . ($out['vendors'] ? \util\Format::plural(count($out['fixes']), 'fix', 'fixes') . ', ' . count($out['unfixed']) . ' without one' : 'not known to those that answered') . self::failures($out['failed']) ];
    }

    private function runPackages($text, $value) {
	$default = $text('ecosystem');
	$list = $invalid = [];
	foreach(self::texts($value('packages')) as $p) {
	    if (is_array($p))
		[ $name, $version, $eco ] = [ $p['name'] ?? $p['package'] ?? '', $p['version'] ?? '', $p['ecosystem'] ?? $default ];
	    else {
		//the last @: a scoped name begins with one (@babel/core@7.1.0)
		$at = strrpos($p, '@');
		[ $name, $version, $eco ] = $at ? [ substr($p, 0, $at), substr($p, $at + 1), $default ] : [ $p, '', $default ];
	    }
	    [ $name, $version, $eco ] = array_map(fn($x) => trim(is_scalar($x) ? (string)$x : ''), [ $name, $version, $eco ]);
	    if ($name === '' || $version === '' || $eco === '')
		$invalid[] = mb_substr(is_array($p) ? (string)json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $p, 0, 80);
	    else
		$list["{$eco} {$name} {$version}"] = [ $eco, $name, $version ];
	}
	if (!$list)
	    throw new \RuntimeException($invalid ? 'Packages: none with a name and a version (`' . implode('`, `', array_slice($invalid, 0, 5)) . '`)' : 'Packages: none given');
	if (count($list) > self::MAX_PACKAGES)
	    throw new \RuntimeException('Packages: more than ' . self::MAX_PACKAGES);
	$items = $failed = [];
	foreach($list as [ $eco, $name, $version ]) {
	    $item = [ 'name' => $name, 'version' => $version, 'ecosystem' => $eco, 'vulnerable' => null, 'vulnerabilities' => [] ];
	    try {
		$item['vulnerabilities'] = $this->client->package($eco, $name, $version);
		$item['vulnerable'] = (bool)$item['vulnerabilities'];
	    } catch (\RuntimeException $e) {
		$failed[] = [ 'source' => "{$name}@{$version}", 'error' => $e->getMessage() ];
	    }
	    $items[] = $item;
	}
	if (count($failed) === count($items))
	    throw new \RuntimeException('no package checked: ' . self::failedText($failed));
	$bad = count(array_filter($items, fn($i) => $i['vulnerable'] === true));
	$all = array_sum(array_map(fn($i) => count($i['vulnerabilities']), $items));
	return [ [ 'items' => $items, 'count' => count($items) - count($failed), 'vulnerable' => $bad, 'vulnerabilities' => $all, 'invalid' => $invalid, 'failed' => $failed ],
	    "{$bad} of " . \util\Format::plural(count($items) - count($failed), 'package') . " vulnerable, {$all} vulnerabilities" . self::failures($failed) ];
    }

    private static function failedText(array $failed) {
	return implode('; ', array_map(fn($f) => "{$f['source']}: {$f['error']}", array_slice($failed, 0, 5)));
    }

    private static function failures(array $failed) {
	return $failed ? '; did not answer: ' . self::failedText($failed) : '';
    }
}
