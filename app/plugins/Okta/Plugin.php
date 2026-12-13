<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Okta: the steps and credential of an Okta org: Users, Groups, Access, API (NodeAppOkta their base); the event trigger: the System Log on a
    schedule, or an event hook at /trigger/okta/<token> (triggers/okta.php).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: okta); its checks in the core's check suite (hook check:suites, outside the web:
    okta; checks.php, tests/)
*/

namespace plugins\Okta;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialOkta' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialOkta',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppOktaUsers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppOktaUsers',
		'wfNode' => 'app::okta-users',
	    ],
	    'NodeAppOktaGroups' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppOktaGroups',
		'wfNode' => 'app::okta-groups',
	    ],
	    'NodeAppOktaAccess' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppOktaAccess',
		'wfNode' => 'app::okta-access',
	    ],
	    'NodeAppOktaApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppOktaApi',
		'wfNode' => 'app::okta-api',
	    ],
	    'NodeTriggerOkta' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerOkta',
		'wfNode' => 'trigger::okta',
		'endpoint' => 'okta',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family okta
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['okta'] = [ 'label' => 'Okta', 'prefix' => 'okta', 'capability' => 'okta', 'base' => models\node\NodeAppOkta::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: okta; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
