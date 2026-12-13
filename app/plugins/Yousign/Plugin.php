<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Yousign: the steps and credential of Yousign e-signature: Signature Requests, Account, API (NodeAppYousign their base); the event trigger:
    Yousign's webhooks at /trigger/yousign/<token> (triggers/yousign.php).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: yousign); its checks in the core's check suite (hook check:suites, outside the web:
    yousign; checks.php, tests/)
*/

namespace plugins\Yousign;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialYousign' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialYousign',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppYousignRequests' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppYousignRequests',
		'wfNode' => 'app::yousign-requests',
	    ],
	    'NodeAppYousignAccount' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppYousignAccount',
		'wfNode' => 'app::yousign-account',
	    ],
	    'NodeAppYousignApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppYousignApi',
		'wfNode' => 'app::yousign-api',
	    ],
	    'NodeTriggerYousign' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerYousign',
		'wfNode' => 'trigger::yousign',
		'endpoint' => 'yousign',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family yousign
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['yousign'] = [ 'label' => 'Yousign', 'prefix' => 'yousign', 'capability' => 'yousign', 'base' => models\node\NodeAppYousign::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: yousign; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
