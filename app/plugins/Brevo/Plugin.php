<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Brevo: the steps and credential of Brevo: Email, Contacts, API (the core's models\node\NodeAppEmailService their base); no trigger: Brevo's
    events reach the Webhook trigger.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    brevo); its checks in the core's check suite (hook check:suites, outside the web: brevo; checks.php, tests/)
*/

namespace plugins\Brevo;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialBrevo' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialBrevo',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppBrevoEmail' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppBrevoEmail',
		'wfNode' => 'app::brevo-email',
	    ],
	    'NodeAppBrevoContacts' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppBrevoContacts',
		'wfNode' => 'app::brevo-contacts',
	    ],
	    'NodeAppBrevoApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppBrevoApi',
		'wfNode' => 'app::brevo-api',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family brevo
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['brevo'] = [ 'label' => 'Brevo', 'prefix' => 'brevo', 'capability' => 'brevo', 'steps' => [ models\node\NodeAppBrevoEmail::class, models\node\NodeAppBrevoContacts::class, models\node\NodeAppBrevoApi::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: brevo; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
