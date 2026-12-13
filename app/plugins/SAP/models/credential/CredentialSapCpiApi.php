<?php

/*
    SAP Cloud Integration (API): monitoring and managing a Cloud Integration tenant through its OData API (the Monitoring and Manage steps, the failed message trigger, the AI
    steps' tools), with a service key of a Process Integration Runtime instance of plan api, whose roles allow what the workflows read or change (e.g. MonitoringDataRead for
    the message processing logs, WorkspacePackagesRead for packages, WorkspaceArtifactsDeploy to deploy): its url is the tenant's address, the API is at <url>/api/v1. Fields and
    sign-in: SapCpiKeyTrait. Test: the sign-in and the deployed artifacts it can read. Provides `sapcpi_api`
*/

namespace plugins\SAP\models\credential;

class CredentialSapCpiApi extends \models\Credential {
    use SapCpiKeyTrait;

    public static $label = 'SAP Cloud Integration (API)';
    public static $provides = [ 'sapcpi_api' ];

    public function getSchema() {
	return array_merge(parent::getSchema(), $this->keySchema('Tenant URL', 'The service key\'s url: the tenant\'s address, without /api/v1', 'https://<...>.it-cpi<nnn>.cfapps.<region>.hana.ondemand.com'));
    }

    public function test() {
	try {
	    $c = $this->client($this->aid, 20);
	    $signIn = $this->signInText($c);
	    [ $rows ] = $c->odataList('IntegrationRuntimeArtifacts', [], 1000);
	    $first = $rows[0] ?? null;
	} catch (\RuntimeException $e) {
	    throw new \Exception($e->getMessage());
	}
	$host = (string)parse_url((string)$this->url, PHP_URL_HOST);
	return "connected to {$host} with {$signIn}: " . \util\Format::plural(count($rows), 'deployed artifact')
	    . ($first ? ' (e.g. ' . ($first['Name'] ?? $first['Id'] ?? '?') . ', ' . strtolower((string)($first['Status'] ?? '')) . ')' : '');
    }
}
