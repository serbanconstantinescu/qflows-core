<?php

/*
    SAP: the steps and credentials of SAP products, for the installations whose accounts integrate with SAP. CLD: 2026-12-13T12:00:00+02:00: kept in the core's repository
    (util\Setup::PLUGINS; until 0.99.1038 in its own), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped). Its steps
    and credentials are registered here (\V::app()->om->registerObjects: `wfNode` for a step, `variant-of` Credential for a credential), as the core's are in data\SysObjects;
    they are in the designer's palette of every account of the installation (no tier feature), in the group SAP; the credentials in the group SAP. One product per family of
    credentials, steps and client, so more SAP products are added beside the first (SAP Business One Service Layer, S/4HANA OData: their credentials, a base under
    models\node\NodeAppSap, a client in util/ on util\Rest):
      SAP Cloud Integration (CPI, SAP Integration Suite on SAP BTP; Cloud Foundry, Neo with Basic sign-in as a fallback):
	models/credential/   CredentialSapCpiRuntime  SAP Cloud Integration (iFlows): a service key of plan integration-flow; provides `sapcpi_runtime`
	                     CredentialSapCpiApi      SAP Cloud Integration (API): a service key of plan api; provides `sapcpi_api`
	                     (SapCpiKeyTrait: the service key pasted or field by field; OAuth client credentials, client certificate, Basic)
	models/node/         NodeAppSap (the base of every SAP step) > NodeAppSapCpi (the base of the CPI steps):
	  NodeAppSapCpiIflow     SAP CPI Call an iFlow: a request to an iFlow (<runtime url>/http/<path>): status, headers, body, the message processing log id
	  NodeAppSapCpiMonitor   SAP CPI Monitoring: message processing logs (list, one with its error, attachments), deployed artifacts, packages, Call the API (read)
	  NodeAppSapCpiManage    SAP CPI Manage: deploy / undeploy an integration flow, Call the API
	  NodeTriggerSapCpiFailed  SAP CPI failed message: a run per failed (retry, escalated) message, checked on a schedule
	util/                Rest (the requests: util\Http, the time left, tokens kept in the process), Cpi (the client: OAuth, mTLS, CSRF, OData v2 paging, SAP's errors)
      Inbound calls from Cloud Integration use the core's Webhook trigger (an HTTP receiver adapter pointed at its URL).
    the steps as the tools of AI steps (the core's util\agent\Tools, hook agent:families): the family sapcpi (SAP Cloud Integration; an API credential): Monitoring (read) and Manage
	(write: approval by default), tools cpi_monitor_<operation>, cpi_manage_<operation>. Call an iFlow is not offered: an iFlow usually writes into SAP systems, and SAP's API
	Policy restricts (semi-)autonomous AI systems that plan and run SAP API calls (a workflow that calls an iFlow can still be offered by its owner as a wf_ tool)
    its checks in the core's check suite (hook check:suites, outside the web): sapcpi (checks.php; the fake tenant tests/CpiTestServer.php)
*/

namespace plugins\SAP;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialSapCpiRuntime' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialSapCpiRuntime',
		'variant-of' => 'Credential',
	    ],
	    'CredentialSapCpiApi' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialSapCpiApi',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppSapCpiIflow' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSapCpiIflow',
		'wfNode' => 'app::sapcpi-iflow',
	    ],
	    'NodeAppSapCpiMonitor' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSapCpiMonitor',
		'wfNode' => 'app::sapcpi-monitor',
	    ],
	    'NodeAppSapCpiManage' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSapCpiManage',
		'wfNode' => 'app::sapcpi-manage',
	    ],
	    'NodeTriggerSapCpiFailed' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerSapCpiFailed',
		'wfNode' => 'trigger::sapcpi-failed',
	    ],
	]);

	//the families of the AI steps' tools: Monitoring and Manage (not Call an iFlow)
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['sapcpi'] = [ 'label' => 'SAP Cloud Integration', 'prefix' => 'cpi', 'capability' => 'sapcpi_api',
		'steps' => [ models\node\NodeAppSapCpiMonitor::class, models\node\NodeAppSapCpiManage::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: sapcpi; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
