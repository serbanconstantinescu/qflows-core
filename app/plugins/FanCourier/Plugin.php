<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: FanCourier: the step and credential of FAN Courier (a Romanian courier): AWB, tariff, tracking, labels, delete, services, counties,
    localities, Call the API (CredentialRoFanCourier, `fancourier`); util\FanCourier the client (until 0.99.1039 part of the RegionalRO plugin; the core's
    models\node\NodeAppOperations their base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    roFanCourier)
*/

namespace plugins\FanCourier;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialRoFanCourier' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialRoFanCourier',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppRoFanCourier' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoFanCourier',
		'wfNode' => 'app::ro-fancourier',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family roFanCourier
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['roFanCourier'] = [ 'label' => 'FAN Courier', 'prefix' => 'fan', 'capability' => 'fancourier', 'steps' => [ models\node\NodeAppRoFanCourier::class ] ];
	});
    }
}
