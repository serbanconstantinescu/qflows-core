<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: SmartBill: the step and credential of SmartBill (Romanian invoicing): invoices, proformas, payments, PDF, email, series, VAT rates, stocks,
    Call the API (CredentialRoSmartBill, `smartbill`); util\SmartBill the client (until 0.99.1039 part of the RegionalRO plugin; the core's models\node\NodeAppOperations their
    base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    roSmartBill)
*/

namespace plugins\SmartBill;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialRoSmartBill' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialRoSmartBill',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppRoSmartBill' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoSmartBill',
		'wfNode' => 'app::ro-smartbill',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family roSmartBill
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['roSmartBill'] = [ 'label' => 'SmartBill', 'prefix' => 'smartbill', 'capability' => 'smartbill', 'steps' => [ models\node\NodeAppRoSmartBill::class ] ];
	});
    }
}
