<?php

/*
    CLD: 2026-12-26T15:00:00+02:00: threat intelligence. Threat Intelligence: what public services know about an IP address, a domain or a file's hash (AbuseIPDB, GreyNoise, VirusTotal, and abuse.ch's
    ThreatFox, URLhaus and MalwareBazaar), in one step with one verdict (util\ThreatIntel the client). One plugin for all of them, not one per vendor: the step's verdict is theirs together.
    Only looks up: nothing is submitted, never a file or a whole URL.
    CVE Intelligence: what NVD, EPSS, CISA, Red Hat, Ubuntu, Microsoft and OSV publish about vulnerabilities, without a credential (util\Cve).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as tools of AI steps (hook agent:families:
    threatIntel, cve); its checks in the core's check suite (hook check:suites, outside the web: threatintel, cve; checks.php, tests/)
*/

namespace plugins\ThreatIntel;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialThreatIntel' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialThreatIntel',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppThreatIntel' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppThreatIntel',
		'wfNode' => 'app::threat-intel',
	    ],
	    'NodeAppCve' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppCve',
		'wfNode' => 'app::cve',
	    ],
	]);

	//its steps as tools of AI steps (util\agent\Tools): the families threatIntel, cve
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['threatIntel'] = [ 'label' => 'Threat Intelligence', 'prefix' => 'threat_intel', 'capability' => 'threatintel', 'steps' => [ models\node\NodeAppThreatIntel::class ] ];
	    $families['cve'] = [ 'label' => 'CVE Intelligence', 'prefix' => 'cve', 'credential' => false, 'steps' => [ models\node\NodeAppCve::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: threatintel, cve; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
