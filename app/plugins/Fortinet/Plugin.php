<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Fortinet: the steps and credential of FortiGate (util\FortiGate; event trigger: an automation stitch's webhook to
    /trigger/fortigate/<token>) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: fortigate); its checks in the core's check suite (hook check:suites, outside the
    web: fortigate; checks.php, tests/)
*/

namespace plugins\Fortinet;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a FortiGate firewall (the FortiGate steps)
	    'CredentialFortiGate' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialFortiGate',
		'variant-of' => 'Credential',
	    ],
	    //FortiGate (one step per area, NodeAppFortiGate their base; the event trigger: an automation stitch's webhook)
	    'NodeAppFgtAddresses' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFgtAddresses',
		'wfNode' => 'app::fgt-addresses',
	    ],
	    'NodeAppFgtBanned' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFgtBanned',
		'wfNode' => 'app::fgt-banned',
	    ],
	    'NodeAppFgtPolicies' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFgtPolicies',
		'wfNode' => 'app::fgt-policies',
	    ],
	    'NodeAppFgtUsers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFgtUsers',
		'wfNode' => 'app::fgt-users',
	    ],
	    'NodeAppFgtSystem' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFgtSystem',
		'wfNode' => 'app::fgt-system',
	    ],
	    'NodeAppFgtApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFgtApi',
		'wfNode' => 'app::fgt-api',
	    ],
	    'NodeTriggerFortiGate' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerFortiGate',
		'wfNode' => 'trigger::fortigate',
		'endpoint' => 'fortigate',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family fortigate
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['fortigate'] = [ 'label' => 'FortiGate', 'prefix' => 'fgt', 'capability' => 'fortigate', 'base' => models\node\NodeAppFortiGate::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: fortigate; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
