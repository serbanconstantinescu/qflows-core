<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Mailjet: the steps and credential of Mailjet: Email, Contacts, API (the core's models\node\NodeAppEmailService their base); no trigger:
    Mailjet's events reach the Webhook trigger.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    mailjet); its checks in the core's check suite (hook check:suites, outside the web: mailjet; checks.php, tests/)
*/

namespace plugins\Mailjet;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialMailjet' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialMailjet',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppMailjetEmail' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppMailjetEmail',
		'wfNode' => 'app::mailjet-email',
	    ],
	    'NodeAppMailjetContacts' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppMailjetContacts',
		'wfNode' => 'app::mailjet-contacts',
	    ],
	    'NodeAppMailjetApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppMailjetApi',
		'wfNode' => 'app::mailjet-api',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family mailjet
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['mailjet'] = [ 'label' => 'Mailjet', 'prefix' => 'mailjet', 'capability' => 'mailjet', 'steps' => [ models\node\NodeAppMailjetEmail::class, models\node\NodeAppMailjetContacts::class, models\node\NodeAppMailjetApi::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: mailjet; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
