<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: HubSpot: the steps and credential of HubSpot: Records, CRM, API (NodeAppHubSpot their base); the record trigger: a CRM search on a schedule.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    hubspot); its checks in the core's check suite (hook check:suites, outside the web: hubspot; checks.php, tests/)
*/

namespace plugins\HubSpot;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialHubSpot' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialHubSpot',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppHsRecords' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppHsRecords',
		'wfNode' => 'app::hubspot-records',
	    ],
	    'NodeAppHsCrm' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppHsCrm',
		'wfNode' => 'app::hubspot-crm',
	    ],
	    'NodeAppHsApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppHsApi',
		'wfNode' => 'app::hubspot-api',
	    ],
	    'NodeTriggerHubSpot' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerHubSpot',
		'wfNode' => 'trigger::hubspot',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family hubspot
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['hubspot'] = [ 'label' => 'HubSpot', 'prefix' => 'hubspot', 'capability' => 'hubspot', 'base' => models\node\NodeAppHubSpot::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: hubspot; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
