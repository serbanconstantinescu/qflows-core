<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Shopify: the steps and credential of a Shopify store's Admin API: Orders, Products, Inventory, Customers, Store, GraphQL (NodeAppShopify
    their base); the event trigger: the store's webhooks at /trigger/shopify/<token> (triggers/shopify.php).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: shopify); its checks in the core's check suite (hook check:suites, outside the web:
    shopify; checks.php, tests/)
*/

namespace plugins\Shopify;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialShopify' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialShopify',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppShopOrders' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppShopOrders',
		'wfNode' => 'app::shopify-orders',
	    ],
	    'NodeAppShopProducts' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppShopProducts',
		'wfNode' => 'app::shopify-products',
	    ],
	    'NodeAppShopInventory' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppShopInventory',
		'wfNode' => 'app::shopify-inventory',
	    ],
	    'NodeAppShopCustomers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppShopCustomers',
		'wfNode' => 'app::shopify-customers',
	    ],
	    'NodeAppShopStore' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppShopStore',
		'wfNode' => 'app::shopify-store',
	    ],
	    'NodeAppShopGraphql' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppShopGraphql',
		'wfNode' => 'app::shopify-graphql',
	    ],
	    'NodeTriggerShopify' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerShopify',
		'wfNode' => 'trigger::shopify',
		'endpoint' => 'shopify',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family shopify
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['shopify'] = [ 'label' => 'Shopify', 'prefix' => 'shopify', 'capability' => 'shopify', 'base' => models\node\NodeAppShopify::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: shopify; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
