<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Infobip: the steps and credential of an Infobip account: SMS, WhatsApp, Email, 2FA, Account, API (NodeAppInfobip their base); the message
    trigger: Infobip's posts to /trigger/infobip/<token> (triggers/infobip.php).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: infobip); its checks in the core's check suite (hook check:suites, outside the web:
    infobip; checks.php, tests/)
*/

namespace plugins\Infobip;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialInfobip' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialInfobip',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppInfobipSms' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppInfobipSms',
		'wfNode' => 'app::infobip-sms',
	    ],
	    'NodeAppInfobipWhatsapp' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppInfobipWhatsapp',
		'wfNode' => 'app::infobip-whatsapp',
	    ],
	    'NodeAppInfobipEmail' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppInfobipEmail',
		'wfNode' => 'app::infobip-email',
	    ],
	    'NodeAppInfobip2fa' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppInfobip2fa',
		'wfNode' => 'app::infobip-2fa',
	    ],
	    'NodeAppInfobipAccount' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppInfobipAccount',
		'wfNode' => 'app::infobip-account',
	    ],
	    'NodeAppInfobipApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppInfobipApi',
		'wfNode' => 'app::infobip-api',
	    ],
	    'NodeTriggerInfobip' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerInfobip',
		'wfNode' => 'trigger::infobip',
		'endpoint' => 'infobip',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family infobip
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['infobip'] = [ 'label' => 'Infobip', 'prefix' => 'infobip', 'capability' => 'infobip', 'base' => models\node\NodeAppInfobip::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: infobip; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
