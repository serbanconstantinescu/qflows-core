<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Wazuh: the steps and credential of Wazuh (util\Wazuh; alert trigger) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    wazuh); its checks in the core's check suite (hook check:suites, outside the web: wazuh; checks.php, tests/)
*/

namespace plugins\Wazuh;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Wazuh installation (the Wazuh steps and alert trigger)
	    'CredentialWazuh' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialWazuh',
		'variant-of' => 'Credential',
	    ],
	    //Wazuh (one step per area, NodeAppWazuh their base; the alert trigger, polling the indexer)
	    'NodeAppWzAlerts' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppWzAlerts',
		'wfNode' => 'app::wazuh-alerts',
	    ],
	    'NodeAppWzVulnerabilities' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppWzVulnerabilities',
		'wfNode' => 'app::wazuh-vulnerabilities',
	    ],
	    'NodeAppWzAgents' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppWzAgents',
		'wfNode' => 'app::wazuh-agents',
	    ],
	    'NodeAppWzResponse' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppWzResponse',
		'wfNode' => 'app::wazuh-response',
	    ],
	    'NodeAppWzScans' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppWzScans',
		'wfNode' => 'app::wazuh-scans',
	    ],
	    'NodeAppWzInventory' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppWzInventory',
		'wfNode' => 'app::wazuh-inventory',
	    ],
	    'NodeAppWzManager' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppWzManager',
		'wfNode' => 'app::wazuh-manager',
	    ],
	    'NodeAppWzApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppWzApi',
		'wfNode' => 'app::wazuh-api',
	    ],
	    'NodeTriggerWazuh' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerWazuh',
		'wfNode' => 'trigger::wazuh',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family wazuh
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['wazuh'] = [ 'label' => 'Wazuh', 'prefix' => 'wazuh', 'capability' => 'wazuh', 'base' => models\node\NodeAppWazuh::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: wazuh; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
