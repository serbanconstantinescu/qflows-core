<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: GLPI: the steps and credential of GLPI (util\Glpi; ticket trigger) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    glpi); its checks in the core's check suite (hook check:suites, outside the web: glpi; checks.php, tests/)
*/

namespace plugins\GLPI;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a GLPI server (the GLPI steps and ticket trigger)
	    'CredentialGlpi' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGlpi',
		'variant-of' => 'Credential',
	    ],
	    //GLPI (one step per area, NodeAppGlpi their base; the ticket trigger: a search on a schedule)
	    'NodeAppGlpiTickets' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGlpiTickets',
		'wfNode' => 'app::glpi-tickets',
	    ],
	    'NodeAppGlpiAssets' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGlpiAssets',
		'wfNode' => 'app::glpi-assets',
	    ],
	    'NodeAppGlpiSetup' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGlpiSetup',
		'wfNode' => 'app::glpi-setup',
	    ],
	    'NodeAppGlpiApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGlpiApi',
		'wfNode' => 'app::glpi-api',
	    ],
	    'NodeTriggerGlpi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerGlpi',
		'wfNode' => 'trigger::glpi',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family glpi
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['glpi'] = [ 'label' => 'GLPI', 'prefix' => 'glpi', 'capability' => 'glpi', 'base' => models\node\NodeAppGlpi::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: glpi; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
