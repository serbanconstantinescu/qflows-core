<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Zendesk: the steps and credential of Zendesk Support: Tickets, Users, Setup, API (NodeAppZendesk their base); the ticket trigger: a search
    on a schedule.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    zendesk); its checks in the core's check suite (hook check:suites, outside the web: zendesk; checks.php, tests/)
*/

namespace plugins\Zendesk;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialZendesk' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialZendesk',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppZendeskTickets' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppZendeskTickets',
		'wfNode' => 'app::zendesk-tickets',
	    ],
	    'NodeAppZendeskUsers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppZendeskUsers',
		'wfNode' => 'app::zendesk-users',
	    ],
	    'NodeAppZendeskSetup' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppZendeskSetup',
		'wfNode' => 'app::zendesk-setup',
	    ],
	    'NodeAppZendeskApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppZendeskApi',
		'wfNode' => 'app::zendesk-api',
	    ],
	    'NodeTriggerZendesk' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerZendesk',
		'wfNode' => 'trigger::zendesk',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family zendesk
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['zendesk'] = [ 'label' => 'Zendesk', 'prefix' => 'zendesk', 'capability' => 'zendesk', 'base' => models\node\NodeAppZendesk::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: zendesk; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
