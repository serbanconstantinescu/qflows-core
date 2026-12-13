<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: ANAF: the steps and credential of ANAF (Romania's tax administration): ANAF Company Lookup (companies by CUI / CIF, public), ANAF e-Factura
    (upload, status, messages, download; validate and PDF, public) and ANAF e-Transport (upload: the UIT, status, list) through the ANAF credential (SPV, OAuth with the
    holder's qualified certificate; provides `anaf`); NodeAppAnaf their base, util\Anaf the client (until 0.99.1039 part of the RegionalRO plugin; the core's
    models\node\NodeAppOperations their base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    roCompany, roAnaf)
*/

namespace plugins\ANAF;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialRoAnaf' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialRoAnaf',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppRoCompany' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoCompany',
		'wfNode' => 'app::ro-company',
	    ],
	    'NodeAppRoEFactura' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoEFactura',
		'wfNode' => 'app::ro-efactura',
	    ],
	    'NodeAppRoETransport' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoETransport',
		'wfNode' => 'app::ro-etransport',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the families roCompany, roAnaf
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['roCompany'] = [ 'label' => 'ANAF Company Lookup', 'prefix' => 'ro_company', 'credential' => false, 'steps' => [ models\node\NodeAppRoCompany::class ] ];
	    $families['roAnaf'] = [ 'label' => 'ANAF e-Factura / e-Transport', 'prefix' => 'anaf', 'capability' => 'anaf', 'steps' => [ models\node\NodeAppRoEFactura::class, models\node\NodeAppRoETransport::class ] ];
	});
    }
}
