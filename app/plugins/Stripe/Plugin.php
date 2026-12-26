<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe: the steps and credential of a Stripe account's API: Payments, Checkout, Customers, Invoices, Subscriptions, Catalog, Finance, API
    (NodeAppStripe their base); the event trigger: the account's webhooks at /trigger/stripe/<token> (triggers/stripe.php), or its events read on a schedule.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps as the tools of AI steps (hook agent:families: stripe; what moves money is in each step's WRITES: not offered by default, asked for approval); its checks in the
    core's check suite (hook check:suites, outside the web: stripe; checks.php, tests/)
*/

namespace plugins\Stripe;

class Plugin {
    public function __construct() {
	$objects = [
	    'CredentialStripe' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialStripe',
		'variant-of' => 'Credential',
	    ],
	];
	foreach([ 'Payments', 'Checkout', 'Customers', 'Invoices', 'Subscriptions', 'Catalog', 'Finance', 'Api' ] as $step)
	    $objects["NodeAppStripe{$step}"] = [
		'class' => __NAMESPACE__ . "\\models\\node\\NodeAppStripe{$step}",
		'wfNode' => 'app::stripe-' . strtolower($step),
	    ];
	$objects['NodeTriggerStripe'] = [
	    'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerStripe',
	    'wfNode' => 'trigger::stripe',
	    'endpoint' => 'stripe',
	];
	\V::app()->om->registerObjects($objects);

	//its steps as the tools of AI steps (util\agent\Tools): the family stripe
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['stripe'] = [ 'label' => 'Stripe', 'prefix' => 'stripe', 'capability' => 'stripe', 'base' => models\node\NodeAppStripe::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: stripe; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
