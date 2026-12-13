<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: PatchMon: the steps and credential of PatchMon (util\PatchMon: its integration API, and the web API signed in as a user for patching; host
    trigger) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    patchmon); its checks in the core's check suite (hook check:suites, outside the web: patchmon; checks.php, tests/)
*/

namespace plugins\PatchMon;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a PatchMon server (the PatchMon steps and host trigger)
	    'CredentialPatchMon' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialPatchMon',
		'variant-of' => 'Credential',
	    ],
	    //PatchMon (one step per area, NodeAppPatchMon their base; the host trigger, polling)
	    'NodeAppPmHosts' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppPmHosts',
		'wfNode' => 'app::pm-hosts',
	    ],
	    'NodeAppPmPackages' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppPmPackages',
		'wfNode' => 'app::pm-packages',
	    ],
	    'NodeAppPmPatching' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppPmPatching',
		'wfNode' => 'app::pm-patching',
	    ],
	    'NodeAppPmApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppPmApi',
		'wfNode' => 'app::pm-api',
	    ],
	    'NodeTriggerPatchMon' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerPatchMon',
		'wfNode' => 'trigger::patchmon',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family patchmon
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['patchmon'] = [ 'label' => 'PatchMon', 'prefix' => 'pm', 'capability' => 'patchmon', 'base' => models\node\NodeAppPatchMon::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: patchmon; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
