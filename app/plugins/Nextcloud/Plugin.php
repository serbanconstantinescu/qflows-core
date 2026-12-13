<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Nextcloud: the steps and credential of a Nextcloud server: Files, Shares, Users, Talk, API (NodeAppNextcloud their base); the file trigger:
    a folder read on a schedule.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    nextcloud); its checks in the core's check suite (hook check:suites, outside the web: nextcloud; checks.php, tests/)
*/

namespace plugins\Nextcloud;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialNextcloud' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialNextcloud',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppNxFiles' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNxFiles',
		'wfNode' => 'app::nextcloud-files',
	    ],
	    'NodeAppNxShares' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNxShares',
		'wfNode' => 'app::nextcloud-shares',
	    ],
	    'NodeAppNxUsers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNxUsers',
		'wfNode' => 'app::nextcloud-users',
	    ],
	    'NodeAppNxTalk' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNxTalk',
		'wfNode' => 'app::nextcloud-talk',
	    ],
	    'NodeAppNxApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNxApi',
		'wfNode' => 'app::nextcloud-api',
	    ],
	    'NodeTriggerNextcloud' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerNextcloud',
		'wfNode' => 'trigger::nextcloud',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family nextcloud
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['nextcloud'] = [ 'label' => 'Nextcloud', 'prefix' => 'nextcloud', 'capability' => 'nextcloud', 'base' => models\node\NodeAppNextcloud::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: nextcloud; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
