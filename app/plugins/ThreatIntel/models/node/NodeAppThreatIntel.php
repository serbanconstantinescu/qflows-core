<?php

/*
    CLD: 2026-12-26T16:00:00+02:00: Threat Intelligence - what public services know about an IP address, a domain or a file's hash (util\ThreatIntel): each service the credential has a key
    for is asked, and one verdict given. Operation `lookup`. The result: { indicator, type, verdict (malicious | suspicious | clean | unknown), trusted, summary, sources { <service>: { verdict,
    summary, ... } }, answered [ services ], failed [ { source, error } ] }.
    `trusted`: AbuseIPDB's whitelist or GreyNoise know the address as a legitimate one (more than `clean`, which may only mean that no engine finds anything).
    `unknown`: none of those that answered knows it, which is not "clean". A service that fails (a refused key, over its limit) is in `failed` and the others count; all of them failing is
    the step's error. A private address or an internal name is not sent: an error. Only look-ups: no file or URL is submitted
*/

namespace plugins\ThreatIntel\models\node;

use plugins\ThreatIntel\util\ThreatIntel;

class NodeAppThreatIntel extends \models\node\NodeAppOperations {
    public static $name = 'threat-intel';
    public static $label = 'Threat Intelligence';
    public static $icon = 'bi-shield-exclamation';
    public static $category = 'security';
    public static $defaultOperation = 'lookup';
    public static $defaultVariable = 'reputation';
    public static $capability = 'threatintel';
    public static $credentialLabel = 'Threat Intelligence credential';

    const OPERATIONS = [ 'lookup' => 'Look up an indicator' ];
    const WRITES = [];
    const CREDENTIAL_OPS = [ 'lookup' ];
    const TYPES = [ '' => 'By its form', 'ip' => 'IP address', 'domain' => 'Domain', 'hash' => 'File hash' ];

    protected static function operationFields() {
	return [
	    self::field('indicator', 'Indicator', [ 'lookup' ], [ 'required' => true, 'help' => 'An IP address, a domain or a hash (MD5, SHA-1, SHA-256); of a URL or an email address only the domain is sent',
		'ui' => [ 'expression' => 'text', 'width' => 8 ] ]),
	    self::field('type', 'Type', [ 'lookup' ], [ 'type' => 'select', 'default' => '', 'choices' => self::TYPES, 'ui' => [ 'width' => 4 ] ]),
	    self::field('sources', 'Services', [ 'lookup' ], [ 'type' => 'select', 'multiple' => true, 'default' => [], 'choices' => array_map(fn($s) => $s[0], ThreatIntel::SOURCES),
		'help' => 'Empty: every one the credential has a key for' ]),
	];
    }

    protected static function resultOf($operation) {
	return [ 'type' => 'object', 'info' => '{ indicator, type, verdict, trusted, summary, sources, answered, failed }', 'fields' => [
	    'indicator' => [ 'type' => 'string', 'info' => 'as it was asked' ],
	    'type' => [ 'type' => 'string', 'info' => 'ip, domain or hash' ],
	    'verdict' => [ 'type' => 'string', 'info' => 'malicious, suspicious, clean or unknown (no service knows it)' ],
	    'trusted' => [ 'type' => 'boolean', 'info' => 'known as a legitimate address (AbuseIPDB\'s whitelist, GreyNoise\'s business services): do not block it' ],
	    'summary' => [ 'type' => 'string', 'info' => 'what each service says, in one line' ],
	    'sources' => [ 'type' => 'object', 'info' => 'by service (abuseipdb, greynoise, virustotal, threatfox, urlhaus, malwarebazaar): { verdict, summary, ... }' ],
	    'answered' => [ 'type' => 'array', 'info' => 'the services that answered' ],
	    'failed' => [ 'type' => 'array', 'info' => 'the services that did not', 'items' => [ 'type' => 'object', 'fields' => [ 'source' => [ 'type' => 'string' ], 'error' => [ 'type' => 'string' ] ] ] ],
	] ];
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	[ $type, $indicator ] = ThreatIntel::indicator($text('indicator'), (string)$this->cfg('type', ''));
	$sources = $this->client->sources($type, array_values(array_filter(array_map('strval', (array)$this->cfg('sources', [])))));
	if (!$sources)
	    throw new \RuntimeException('no service to ask about ' . [ 'ip' => 'an IP address', 'domain' => 'a domain', 'hash' => 'a hash' ][$type] . ': the credential has no key for one');
	$answers = [];
	$failed = [];
	foreach($sources as $s) {
	    try {
		$answers[$s] = $this->client->ask($s, $type, $indicator);
	    } catch (\RuntimeException $e) {
		$failed[] = [ 'source' => $s, 'error' => $e->getMessage() ];
	    }
	}
	$name = fn($s) => ThreatIntel::SOURCES[$s][0];
	$errors = implode('; ', array_map(fn($f) => $name($f['source']) . ': ' . $f['error'], $failed));
	if (!$answers)
	    throw new \RuntimeException("no service answered: {$errors}");
	$verdict = ThreatIntel::verdict($answers);
	$summary = implode('; ', array_map(fn($s, $a) => $name($s) . ": {$a['summary']}", array_keys($answers), $answers)) . ($failed ? '; did not answer: ' . implode(', ', array_map(fn($f) => $name($f['source']), $failed)) : '');
	return [ [ 'indicator' => $indicator, 'type' => $type, 'verdict' => $verdict, 'trusted' => (bool)array_filter(array_column($answers, 'trusted')), 'summary' => $summary, 'sources' => $answers, 'answered' => array_keys($answers), 'failed' => $failed ],
	    "{$indicator}: {$verdict} (" . count($answers) . ' of ' . count($sources) . ' services answered' . ($failed ? "; {$errors}" : '') . ')' ];
    }
}
