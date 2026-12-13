<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: FGO: the step and credential of FGO (Romanian invoicing, API v2): invoices (issue, list, PDF, payment link, email, e-Factura, SPV, status,
    cancel, delete, reverse, AWB, payment), nomenclatures, articles, Call the API (CredentialRoFgo, `fgo`); util\Fgo the client (until 0.99.1039 part of the RegionalRO plugin;
    the core's models\node\NodeAppOperations their base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    roFgo)
*/

namespace plugins\FGO;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialRoFgo' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialRoFgo',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppRoFgo' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoFgo',
		'wfNode' => 'app::ro-fgo',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family roFgo
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['roFgo'] = [ 'label' => 'FGO', 'prefix' => 'fgo', 'capability' => 'fgo', 'steps' => [ models\node\NodeAppRoFgo::class ] ];
	});
    }
}
