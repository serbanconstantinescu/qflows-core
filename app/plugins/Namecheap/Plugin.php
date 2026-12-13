<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Namecheap: the steps and credential of Namecheap (util\Namecheap) (until 0.99.1038 a product of the ITOps plugin).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    namecheap); its checks in the core's check suite (hook check:suites, outside the web: namecheap; checks.php, tests/)
*/

namespace plugins\Namecheap;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    //a Namecheap account's API access (the Namecheap steps)
	    'CredentialNamecheap' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialNamecheap',
		'variant-of' => 'Credential',
	    ],
	    //Namecheap (one step per area, NodeAppNamecheap their base)
	    'NodeAppNcDomains' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNcDomains',
		'wfNode' => 'app::namecheap-domains',
	    ],
	    'NodeAppNcDns' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNcDns',
		'wfNode' => 'app::namecheap-dns',
	    ],
	    'NodeAppNcAccount' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNcAccount',
		'wfNode' => 'app::namecheap-account',
	    ],
	    'NodeAppNcApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppNcApi',
		'wfNode' => 'app::namecheap-api',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family namecheap
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['namecheap'] = [ 'label' => 'Namecheap', 'prefix' => 'namecheap', 'capability' => 'namecheap', 'base' => models\node\NodeAppNamecheap::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: namecheap; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
