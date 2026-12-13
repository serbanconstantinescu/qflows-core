<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Zabbix: the steps and credential of Zabbix (util\Zabbix; problem trigger) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    zabbix); its checks in the core's check suite (hook check:suites, outside the web: zabbix; checks.php, tests/)
*/

namespace plugins\Zabbix;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Zabbix server (the Zabbix steps and problem trigger)
	    'CredentialZabbix' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialZabbix',
		'variant-of' => 'Credential',
	    ],
	    //Zabbix (one step per area, NodeAppZabbix their base; the problem trigger, polling)
	    'NodeAppZbxProblems' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppZbxProblems',
		'wfNode' => 'app::zbx-problems',
	    ],
	    'NodeAppZbxAck' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppZbxAck',
		'wfNode' => 'app::zbx-ack',
	    ],
	    'NodeAppZbxHosts' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppZbxHosts',
		'wfNode' => 'app::zbx-hosts',
	    ],
	    'NodeAppZbxApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppZbxApi',
		'wfNode' => 'app::zbx-api',
	    ],
	    'NodeTriggerZabbix' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerZabbix',
		'wfNode' => 'trigger::zabbix',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family zabbix
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['zabbix'] = [ 'label' => 'Zabbix', 'prefix' => 'zbx', 'capability' => 'zabbix', 'base' => models\node\NodeAppZabbix::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: zabbix; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
