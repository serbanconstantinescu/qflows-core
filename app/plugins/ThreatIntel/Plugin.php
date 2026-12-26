<?php

/*
    CLD: 2026-12-26T16:00:00+02:00: threat intelligence: what public services know about an IP address, a domain or a file's hash (AbuseIPDB, GreyNoise, VirusTotal, and abuse.ch's
    ThreatFox, URLhaus and MalwareBazaar), in one step with one verdict (util\ThreatIntel the client). One plugin for all of them, not one per vendor: the step's verdict is theirs together.
    Only looks up: nothing is submitted, never a file or a whole URL.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its step and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its step as a tool of AI steps (hook agent:families:
    threatIntel); its checks in the core's check suite (hook check:suites, outside the web: threatintel; checks.php, tests/)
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
	]);

	//its step as a tool of AI steps (util\agent\Tools): the family threatIntel
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['threatIntel'] = [ 'label' => 'Threat Intelligence', 'prefix' => 'threat_intel', 'capability' => 'threatintel', 'steps' => [ models\node\NodeAppThreatIntel::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: threatintel; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
