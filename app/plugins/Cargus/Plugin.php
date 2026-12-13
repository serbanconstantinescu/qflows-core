<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Cargus: the step and credential of Cargus (a Romanian courier): AWB, price, details, trace, documents, delete, pickup locations, counties,
    localities, Call the API (CredentialRoCargus, `cargus`); util\Cargus the client (until 0.99.1039 part of the RegionalRO plugin; the core's models\node\NodeAppOperations
    their base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    roCargus)
*/

namespace plugins\Cargus;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialRoCargus' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialRoCargus',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppRoCargus' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoCargus',
		'wfNode' => 'app::ro-cargus',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family roCargus
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['roCargus'] = [ 'label' => 'Cargus', 'prefix' => 'cargus', 'capability' => 'cargus', 'steps' => [ models\node\NodeAppRoCargus::class ] ];
	});
    }
}
