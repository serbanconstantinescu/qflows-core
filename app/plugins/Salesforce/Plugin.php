<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Salesforce: the steps and credential of a Salesforce org: Records, Org, API (NodeAppSalesforce their base); the record trigger: a SOQL query
    on a schedule.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    salesforce); its checks in the core's check suite (hook check:suites, outside the web: salesforce; checks.php, tests/)
*/

namespace plugins\Salesforce;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialSalesforce' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialSalesforce',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppSfRecords' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfRecords',
		'wfNode' => 'app::salesforce-records',
	    ],
	    'NodeAppSfOrg' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfOrg',
		'wfNode' => 'app::salesforce-org',
	    ],
	    'NodeAppSfApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfApi',
		'wfNode' => 'app::salesforce-api',
	    ],
	    'NodeTriggerSalesforce' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerSalesforce',
		'wfNode' => 'trigger::salesforce',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family salesforce
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['salesforce'] = [ 'label' => 'Salesforce', 'prefix' => 'salesforce', 'capability' => 'salesforce', 'base' => models\node\NodeAppSalesforce::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: salesforce; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
