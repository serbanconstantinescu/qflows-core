<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: ECB: the step of the European Central Bank: ECB Exchange Rates (the euro reference rates of a day, a conversion, the rates between two days;
    public, no credential); util\Ecb the client (until 0.99.1039 part of the RegionalEU plugin; the core's models\node\NodeAppOperations their base, in the step picker's group
    Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families: euEcb); its
    checks in the core's check suite (hook check:suites, outside the web: ecb; checks.php, tests/)
*/

namespace plugins\ECB;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'NodeAppEuEcb' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppEuEcb',
		'wfNode' => 'app::eu-ecb-rates',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family euEcb
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['euEcb'] = [ 'label' => 'ECB Exchange Rates', 'prefix' => 'eu_ecb', 'credential' => false, 'steps' => [ models\node\NodeAppEuEcb::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: ecb; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
