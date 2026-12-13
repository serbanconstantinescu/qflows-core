<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Synology: the steps and credential of Synology NAS (util\Synology: DSM's Web API, signed in as a DSM account; NAS trigger, polling;
    notification trigger: DSM's webhook to /trigger/synology/<token>) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: synology); its checks in the core's check suite (hook check:suites, outside the
    web: synology; checks.php, tests/)
*/

namespace plugins\Synology;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Synology NAS (the Synology steps and NAS trigger)
	    'CredentialSynology' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialSynology',
		'variant-of' => 'Credential',
	    ],
	    //Synology (one step per area, NodeAppSynology their base; the NAS trigger, polling; the notification trigger, DSM's webhook)
	    'NodeAppSynoFiles' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSynoFiles',
		'wfNode' => 'app::syno-files',
	    ],
	    'NodeAppSynoSystem' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSynoSystem',
		'wfNode' => 'app::syno-system',
	    ],
	    'NodeAppSynoStorage' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSynoStorage',
		'wfNode' => 'app::syno-storage',
	    ],
	    'NodeAppSynoUsers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSynoUsers',
		'wfNode' => 'app::syno-users',
	    ],
	    'NodeAppSynoBackup' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSynoBackup',
		'wfNode' => 'app::syno-backup',
	    ],
	    'NodeAppSynoApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSynoApi',
		'wfNode' => 'app::syno-api',
	    ],
	    'NodeTriggerSynology' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerSynology',
		'wfNode' => 'trigger::synology-nas',
	    ],
	    'NodeTriggerSynologyNotification' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerSynologyNotification',
		'wfNode' => 'trigger::synology-notification',
		'endpoint' => 'synology',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family synology
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['synology'] = [ 'label' => 'Synology NAS', 'prefix' => 'syno', 'capability' => 'synology', 'base' => models\node\NodeAppSynology::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: synology; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
