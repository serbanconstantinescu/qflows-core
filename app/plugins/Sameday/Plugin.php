<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Sameday: the step and credential of Sameday (a Romanian courier): AWB, cost, status, label, delete, pickup points, services, easyboxes,
    cities, Call the API (CredentialRoSameday, `sameday`); util\Sameday the client (until 0.99.1039 part of the RegionalRO plugin; the core's models\node\NodeAppOperations
    their base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    roSameday)
*/

namespace plugins\Sameday;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialRoSameday' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialRoSameday',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppRoSameday' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoSameday',
		'wfNode' => 'app::ro-sameday',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family roSameday
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['roSameday'] = [ 'label' => 'Sameday', 'prefix' => 'sameday', 'capability' => 'sameday', 'steps' => [ models\node\NodeAppRoSameday::class ] ];
	});
    }
}
