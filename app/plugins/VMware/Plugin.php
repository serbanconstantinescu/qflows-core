<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: VMware: the steps and credential of VMware vCenter (util\VSphere, VSphereError; alarm trigger) (until 0.99.1038 a product of the ITOps
    plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    vmware); its checks in the core's check suite (hook check:suites, outside the web: vmware; checks.php, tests/)
*/

namespace plugins\VMware;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a VMware vCenter Server (the VMware steps and alarm trigger)
	    'CredentialVmware' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialVmware',
		'variant-of' => 'Credential',
	    ],
	    //VMware vCenter (one step per area, NodeAppVmware their base; the alarm trigger, polling)
	    'NodeAppVmwareVms' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVmwareVms',
		'wfNode' => 'app::vmware-vms',
	    ],
	    'NodeAppVmwareSnapshots' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVmwareSnapshots',
		'wfNode' => 'app::vmware-snapshots',
	    ],
	    'NodeAppVmwareInventory' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVmwareInventory',
		'wfNode' => 'app::vmware-inventory',
	    ],
	    'NodeAppVmwareAlarms' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVmwareAlarms',
		'wfNode' => 'app::vmware-alarms',
	    ],
	    'NodeAppVmwareApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVmwareApi',
		'wfNode' => 'app::vmware-api',
	    ],
	    'NodeTriggerVmware' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerVmware',
		'wfNode' => 'trigger::vmware',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family vmware
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['vmware'] = [ 'label' => 'VMware vCenter', 'prefix' => 'vmware', 'capability' => 'vmware', 'base' => models\node\NodeAppVmware::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: vmware; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
