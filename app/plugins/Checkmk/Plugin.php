<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Checkmk: the steps and credential of Checkmk (util\Checkmk; problem trigger) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    checkmk); its checks in the core's check suite (hook check:suites, outside the web: checkmk; checks.php, tests/)
*/

namespace plugins\Checkmk;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Checkmk site (the Checkmk steps and problem trigger)
	    'CredentialCheckmk' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialCheckmk',
		'variant-of' => 'Credential',
	    ],
	    //Checkmk (one step per area, NodeAppCheckmk their base; the problem trigger, polling)
	    'NodeAppCmkStatus' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppCmkStatus',
		'wfNode' => 'app::cmk-status',
	    ],
	    'NodeAppCmkAck' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppCmkAck',
		'wfNode' => 'app::cmk-ack',
	    ],
	    'NodeAppCmkHosts' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppCmkHosts',
		'wfNode' => 'app::cmk-hosts',
	    ],
	    'NodeAppCmkApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppCmkApi',
		'wfNode' => 'app::cmk-api',
	    ],
	    'NodeTriggerCheckmk' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerCheckmk',
		'wfNode' => 'trigger::checkmk',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family checkmk
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['checkmk'] = [ 'label' => 'Checkmk', 'prefix' => 'cmk', 'capability' => 'checkmk', 'base' => models\node\NodeAppCheckmk::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: checkmk; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
