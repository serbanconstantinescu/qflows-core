<?php

/*
    CLD: 2026-12-26T16:00:00+02:00: the keys of the threat intelligence services, for the Threat Intelligence step (plugins\ThreatIntel\util\ThreatIntel): AbuseIPDB, GreyNoise, VirusTotal,
    abuse.ch (ThreatFox, URLhaus, MalwareBazaar), encrypted; at least one, the services without a key are not asked. Test: each key with a look-up of its service.
    Provides `threatintel`
*/

namespace plugins\ThreatIntel\models\credential;

use plugins\ThreatIntel\util\ThreatIntel;

class CredentialThreatIntel extends \models\Credential {
    public static $label = 'Threat Intelligence';
    public static $icon = 'bi-shield-exclamation';
    public static $group = 'Security';
    public static $provides = [ 'threatintel' ];
    public static $testable = true;

    const KEYS = [ 'abuseipdbKey', 'greynoiseKey', 'virustotalKey', 'abusechKey' ];
    //what Test looks up: known to each service or not, the key is what counts
    const TEST = [ 'abuseipdb' => [ 'ip', '1.1.1.1' ], 'greynoise' => [ 'ip', '1.1.1.1' ], 'virustotal' => [ 'ip', '1.1.1.1' ], 'threatfox' => [ 'domain', 'example.com' ] ];

    public function getSchema() {
	$key = fn($key, $label, $help) => [ 'key' => $key, 'type' => 'password', 'label' => $label, 'encrypt' => true, 'default' => '', 'help' => $help, 'ui' => [ 'width' => 6 ] ];
	return array_merge(parent::getSchema(), [
	    $key('abuseipdbKey', 'AbuseIPDB key', 'IP addresses. abuseipdb.com > Account > API'),
	    $key('greynoiseKey', 'GreyNoise key', 'IP addresses. viz.greynoise.io > Account; the free plan allows few look-ups a week'),
	    $key('virustotalKey', 'VirusTotal key', 'IP addresses, domains, hashes. The free (public) key is not for commercial use'),
	    $key('abusechKey', 'abuse.ch key', 'ThreatFox, URLhaus, MalwareBazaar: domains, hashes, IP addresses. auth.abuse.ch'),
	]);
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	if (!array_filter(self::KEYS, fn($k) => trim((string)$this->$k) !== '')) {
	    $this->errors('abuseipdbKey', 'give at least one key');
	    $valid = false;
	}
	return $valid;
    }

    public function client($timeout = 60) {
	return new ThreatIntel($this, $timeout);
    }

    public function test() {
	$client = $this->client(60);
	$ok = [];
	$bad = [];
	foreach(self::TEST as $source => [ $type, $value ]) {
	    [ $label, $key ] = ThreatIntel::SOURCES[$source];
	    if (trim((string)$this->$key) === '')
		continue;
	    $label = $key === 'abusechKey' ? 'abuse.ch' : $label;
	    try {
		$client->ask($source, $type, $value);
		$ok[] = $label;
	    } catch (\RuntimeException $e) {
		$bad[] = "{$label}: " . $e->getMessage();
	    }
	}
	if ($bad)
	    throw new \Exception(implode('; ', $bad) . ($ok ? ' (working: ' . implode(', ', $ok) . ')' : ''));
	return 'the keys work: ' . implode(', ', $ok);
    }
}
