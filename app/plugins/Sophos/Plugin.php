<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Sophos: the steps and credential of Sophos Firewall (util\Sophos, its XML API; no trigger) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    sophos); its checks in the core's check suite (hook check:suites, outside the web: sophos; checks.php, tests/)
*/

namespace plugins\Sophos;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Sophos Firewall (the Sophos Firewall steps: its XML API)
	    'CredentialSophos' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialSophos',
		'variant-of' => 'Credential',
	    ],
	    //Sophos Firewall (one step per area, NodeAppSophos their base; no trigger: SFOS sends no webhooks)
	    'NodeAppSfosHosts' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfosHosts',
		'wfNode' => 'app::sfos-hosts',
	    ],
	    'NodeAppSfosRules' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfosRules',
		'wfNode' => 'app::sfos-rules',
	    ],
	    'NodeAppSfosUsers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfosUsers',
		'wfNode' => 'app::sfos-users',
	    ],
	    'NodeAppSfosWeb' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfosWeb',
		'wfNode' => 'app::sfos-web',
	    ],
	    'NodeAppSfosSystem' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfosSystem',
		'wfNode' => 'app::sfos-system',
	    ],
	    'NodeAppSfosApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSfosApi',
		'wfNode' => 'app::sfos-api',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family sophos
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['sophos'] = [ 'label' => 'Sophos Firewall', 'prefix' => 'sfos', 'capability' => 'sophos', 'base' => models\node\NodeAppSophos::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: sophos; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
