<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Bitdefender: the steps and credential of Bitdefender GravityZone (util\GravityZone; event trigger: GravityZone's push service to
    /trigger/gravityzone/<token>) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: gravityzone); its checks in the core's check suite (hook check:suites, outside the
    web: gravityzone; checks.php, tests/)
*/

namespace plugins\Bitdefender;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Bitdefender GravityZone console (the GravityZone steps and event trigger)
	    'CredentialGravityZone' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGravityZone',
		'variant-of' => 'Credential',
	    ],
	    //Bitdefender GravityZone (one step per API area, NodeAppGravityZone their base; the event trigger)
	    'NodeAppGzEndpoints' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGzEndpoints',
		'wfNode' => 'app::gz-endpoints',
	    ],
	    'NodeAppGzIncidents' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGzIncidents',
		'wfNode' => 'app::gz-incidents',
	    ],
	    'NodeAppGzBlocklist' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGzBlocklist',
		'wfNode' => 'app::gz-blocklist',
	    ],
	    'NodeAppGzQuarantine' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGzQuarantine',
		'wfNode' => 'app::gz-quarantine',
	    ],
	    'NodeAppGzInvestigation' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGzInvestigation',
		'wfNode' => 'app::gz-investigation',
	    ],
	    'NodeAppGzReports' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGzReports',
		'wfNode' => 'app::gz-reports',
	    ],
	    'NodeAppGzApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGzApi',
		'wfNode' => 'app::gz-api',
	    ],
	    'NodeTriggerGravityZone' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerGravityZone',
		'wfNode' => 'trigger::gravityzone',
		'endpoint' => 'gravityzone',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family gravityzone
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['gravityzone'] = [ 'label' => 'Bitdefender GravityZone', 'prefix' => 'gz', 'capability' => 'gravityzone', 'base' => models\node\NodeAppGravityZone::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: gravityzone; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
