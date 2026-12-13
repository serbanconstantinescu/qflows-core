<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Veeam: the steps and credential of Veeam Backup & Replication (util\Veeam; event trigger) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    veeam); its checks in the core's check suite (hook check:suites, outside the web: veeam; checks.php, tests/)
*/

namespace plugins\Veeam;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Veeam Backup & Replication server (the Veeam steps and event trigger)
	    'CredentialVeeam' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialVeeam',
		'variant-of' => 'Credential',
	    ],
	    //Veeam Backup & Replication (one step per area, NodeAppVeeam their base; the event trigger, polling)
	    'NodeAppVeeamJobs' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVeeamJobs',
		'wfNode' => 'app::veeam-jobs',
	    ],
	    'NodeAppVeeamSessions' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVeeamSessions',
		'wfNode' => 'app::veeam-sessions',
	    ],
	    'NodeAppVeeamBackups' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVeeamBackups',
		'wfNode' => 'app::veeam-backups',
	    ],
	    'NodeAppVeeamInfrastructure' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVeeamInfrastructure',
		'wfNode' => 'app::veeam-infrastructure',
	    ],
	    'NodeAppVeeamRestore' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVeeamRestore',
		'wfNode' => 'app::veeam-restore',
	    ],
	    'NodeAppVeeamApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppVeeamApi',
		'wfNode' => 'app::veeam-api',
	    ],
	    'NodeTriggerVeeam' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerVeeam',
		'wfNode' => 'trigger::veeam',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family veeam
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['veeam'] = [ 'label' => 'Veeam Backup & Replication', 'prefix' => 'veeam', 'capability' => 'veeam', 'base' => models\node\NodeAppVeeam::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: veeam; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
