<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: TED: the step and trigger of TED, the EU's public procurement notices: TED Tenders (search, one notice, its PDF / XML in the project's
    Files) and the TED notice trigger (a run for each new notice the filters find, polled on a schedule; public, no credential); util\Ted the client (until 0.99.1039 part of
    the RegionalEU plugin; the core's models\node\NodeAppOperations their base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families: euTed); its
    checks in the core's check suite (hook check:suites, outside the web: ted; checks.php, tests/)
*/

namespace plugins\TED;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'NodeAppEuTed' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppEuTed',
		'wfNode' => 'app::eu-ted',
	    ],
	    'NodeTriggerEuTed' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerEuTed',
		'wfNode' => 'trigger::eu-ted-notice',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family euTed
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['euTed'] = [ 'label' => 'TED Tenders', 'prefix' => 'eu_ted', 'credential' => false, 'steps' => [ models\node\NodeAppEuTed::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: ted; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
