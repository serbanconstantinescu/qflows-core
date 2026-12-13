<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Amazon: the steps and credential of Amazon's services, but S3 (S3 storage is the core's). Amazon SES: Email, Account, API (the core's
    models\node\NodeAppEmailService their base, util\vendor\AwsSigV4 the requests' signatures); no trigger: SES's events reach the Webhook trigger.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    amazonses); its checks in the core's check suite (hook check:suites, outside the web: amazonses; checks.php, tests/)
*/

namespace plugins\Amazon;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialAmazonSes' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialAmazonSes',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppSesEmail' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSesEmail',
		'wfNode' => 'app::ses-email',
	    ],
	    'NodeAppSesAccount' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSesAccount',
		'wfNode' => 'app::ses-account',
	    ],
	    'NodeAppSesApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSesApi',
		'wfNode' => 'app::ses-api',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family amazonses
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['amazonses'] = [ 'label' => 'Amazon SES', 'prefix' => 'ses', 'capability' => 'amazonses', 'steps' => [ models\node\NodeAppSesEmail::class, models\node\NodeAppSesAccount::class, models\node\NodeAppSesApi::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: amazonses; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
