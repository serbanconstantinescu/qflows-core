<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Fortinet: the steps and credential of FortiGate (util\FortiGate; event trigger: an automation stitch's webhook to
    /trigger/fortigate/<token>) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: fortigate); its checks in the core's check suite (hook check:suites, outside the
    web: fortigate; checks.php, tests/)
    CLD: 2026-12-20T12:00:00+02:00: and FortiSIEM's (util\FortiSiem): Incidents, Events, CMDB, Watch lists, API; the incident trigger (polling) and the notification trigger (an
    incident notification's XML to /trigger/fortisiem/<token>); AI family fortisiem; check suite fortisiem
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
	    'NodeAppFgtFirmware' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFgtFirmware',
		'wfNode' => 'app::fgt-firmware',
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
	    //a FortiSIEM Supervisor (the FortiSIEM steps and incident trigger)
	    'CredentialFortiSiem' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialFortiSiem',
		'variant-of' => 'Credential',
	    ],
	    //FortiSIEM (one step per area, NodeAppFortiSiem their base; the incident trigger polls, the notification trigger is called by a notification policy)
	    'NodeAppFsmIncidents' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFsmIncidents',
		'wfNode' => 'app::fsm-incidents',
	    ],
	    'NodeAppFsmEvents' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFsmEvents',
		'wfNode' => 'app::fsm-events',
	    ],
	    'NodeAppFsmCmdb' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFsmCmdb',
		'wfNode' => 'app::fsm-cmdb',
	    ],
	    'NodeAppFsmWatchlists' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFsmWatchlists',
		'wfNode' => 'app::fsm-watchlists',
	    ],
	    'NodeAppFsmApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppFsmApi',
		'wfNode' => 'app::fsm-api',
	    ],
	    'NodeTriggerFortiSiemIncident' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerFortiSiemIncident',
		'wfNode' => 'trigger::fortisiem-incident',
	    ],
	    'NodeTriggerFortiSiem' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerFortiSiem',
		'wfNode' => 'trigger::fortisiem',
		'endpoint' => 'fortisiem',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the families fortigate, fortisiem
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['fortigate'] = [ 'label' => 'FortiGate', 'prefix' => 'fgt', 'capability' => 'fortigate', 'base' => models\node\NodeAppFortiGate::class ];
	    $families['fortisiem'] = [ 'label' => 'FortiSIEM', 'prefix' => 'fsm', 'capability' => 'fortisiem', 'base' => models\node\NodeAppFortiSiem::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: fortigate; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
