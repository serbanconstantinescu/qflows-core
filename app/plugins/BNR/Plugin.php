<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: BNR: the step of the National Bank of Romania: BNR Exchange Rates (the reference rates of a day, a conversion; public, no credential);
    util\Bnr the client (until 0.99.1039 part of the RegionalRO plugin; the core's models\node\NodeAppOperations their base, in the step picker's group Regional).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families: roBnr)
*/

namespace plugins\BNR;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'NodeAppRoBnr' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppRoBnr',
		'wfNode' => 'app::ro-bnr-rates',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family roBnr
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['roBnr'] = [ 'label' => 'BNR Exchange Rates', 'prefix' => 'ro_bnr', 'credential' => false, 'steps' => [ models\node\NodeAppRoBnr::class ] ];
	});
    }
}
