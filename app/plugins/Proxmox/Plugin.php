<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Proxmox: the steps and credential of Proxmox VE (util\Proxmox; task trigger) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    proxmox); its checks in the core's check suite (hook check:suites, outside the web: proxmox; checks.php, tests/)
*/

namespace plugins\Proxmox;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Proxmox VE cluster or server (the Proxmox steps and task trigger)
	    'CredentialProxmox' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialProxmox',
		'variant-of' => 'Credential',
	    ],
	    //Proxmox VE (one step per area, NodeAppProxmox their base; the task trigger, polling)
	    'NodeAppProxmoxGuests' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppProxmoxGuests',
		'wfNode' => 'app::proxmox-guests',
	    ],
	    'NodeAppProxmoxSnapshots' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppProxmoxSnapshots',
		'wfNode' => 'app::proxmox-snapshots',
	    ],
	    'NodeAppProxmoxBackups' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppProxmoxBackups',
		'wfNode' => 'app::proxmox-backups',
	    ],
	    'NodeAppProxmoxCluster' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppProxmoxCluster',
		'wfNode' => 'app::proxmox-cluster',
	    ],
	    'NodeAppProxmoxApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppProxmoxApi',
		'wfNode' => 'app::proxmox-api',
	    ],
	    'NodeTriggerProxmox' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerProxmox',
		'wfNode' => 'trigger::proxmox',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family proxmox
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['proxmox'] = [ 'label' => 'Proxmox VE', 'prefix' => 'proxmox', 'capability' => 'proxmox', 'base' => models\node\NodeAppProxmox::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: proxmox; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
