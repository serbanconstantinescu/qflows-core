<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: VIES: the step of the EU's VIES: VIES VAT Check (EU VAT numbers checked in the member states' registers, with a consultation number, trader
    matching; VIES' availability; public, no credential); util\Vies the client (until 0.99.1039 part of the RegionalEU plugin; the core's models\node\NodeAppOperations their
    base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families: euVies); its
    checks in the core's check suite (hook check:suites, outside the web: vies; checks.php, tests/)
*/

namespace plugins\VIES;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'NodeAppEuVies' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppEuVies',
		'wfNode' => 'app::eu-vies',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family euVies
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['euVies'] = [ 'label' => 'VIES VAT Check', 'prefix' => 'eu_vies', 'credential' => false, 'steps' => [ models\node\NodeAppEuVies::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: vies; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
