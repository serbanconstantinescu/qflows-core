<?php

/*
    SAP Cloud Integration: Manage - changes the tenant through the OData API, with an API credential (CredentialSapCpiApi, `sapcpi_api`; its roles must allow it, e.g.
    WorkspaceArtifactsDeploy). Operations (all change something: an AI step's tools ask for approval by default):
	deploy     deploys a design-time integration flow: POST DeployIntegrationDesigntimeArtifact?Id='<id>'&Version='<version>' (default active): { id, version, taskId, status };
	           with "Wait until deployed": BuildAndDeployStatus(TaskId=...) read every 3 s until it is no longer in progress (or the step's timeout) - a failed build is an error
	undeploy   undeploys a deployed (runtime) artifact: DELETE IntegrationRuntimeArtifacts('<id>'): { id, undeployed: true }
	api        Call the API: any call of the OData API (method, resource, query, JSON body): the decoded answer
    The writes carry a CSRF token (util\Cpi)
*/

namespace plugins\SAP\models\node;

use plugins\SAP\util\Cpi;

class NodeAppSapCpiManage extends NodeAppSapCpi {
    public static $name = 'sapcpi-manage';
    public static $label = 'SAP CPI Manage';
    public static $icon = 'bi-gear-wide-connected';
    public static $defaultOperation = 'deploy';
    public static $defaultVariable = 'cpi';

    const OPERATIONS = [
	'deploy' => 'Deploy an integration flow',
	'undeploy' => 'Undeploy an artifact',
	'api' => 'Call the API',
    ];
    const WRITES = [ 'deploy', 'undeploy', 'api' ];
    //BuildAndDeployStatus read this often while waiting (seconds)
    const POLL = 3;

    protected static function operationFields() {
	return array_merge([
	    self::field('artifactId', 'Artifact', [ 'deploy', 'undeploy' ], [ 'required' => true, 'help' => 'Its id (the integration flow\'s id)', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('version', 'Version', [ 'deploy' ], [ 'default' => 'active', 'help' => 'Its version, or active (the latest saved)', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('wait', 'Wait until deployed', [ 'deploy' ], [ 'type' => 'switch', 'default' => true, 'help' => 'The build and deploy status read until it is done (within the timeout)' ]),
	], self::apiFields('A resource of the API, after /api/v1/ (e.g. IntegrationRuntimeArtifacts(\'MyFlow\'))'));
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$c = $this->client;
	switch($operation) {
	    case 'deploy':
		$id = self::idOf($value('artifactId'), 'Artifact');
		$version = $text('version') ?: 'active';
		if (preg_match('~[\s/\\\\\']~', $version))
		    throw new \RuntimeException("Version: not a version: `" . mb_substr($version, 0, 40) . '`');
		$r = $c->odata('POST', 'DeployIntegrationDesigntimeArtifact', [ 'Id' => Cpi::literal($id), 'Version' => Cpi::literal($version) ], null, [], true);
		if ($r['status'] < 200 || $r['status'] >= 300)
		    throw new \RuntimeException(Cpi::errorText($r));
		//the task id: the answer's text (or d.TaskId)
		$taskId = is_array($r['data']) ? (string)($r['data']['d']['TaskId'] ?? $r['data']['TaskId'] ?? '') : trim((string)$r['body'], " \t\r\n\"");
		$status = 'DEPLOYING';
		if ($taskId !== '' && $this->cfg('wait', true)) {
		    do {
			$d = (array)$c->odata('GET', 'BuildAndDeployStatus(TaskId=' . Cpi::key($taskId) . ')');
			$status = strtoupper((string)($d['Status'] ?? ''));
			if ($status === '' || in_array($status, [ 'DEPLOYING', 'BUILDING', 'IN_PROCESS', 'INPROCESS', 'PENDING', 'RUNNING' ], true)) {
			    if ($c->left() <= self::POLL + 1)
				throw new \RuntimeException("deploying {$id} {$version} (task {$taskId}) took longer than the step's timeout");
			    sleep(self::POLL);
			    continue;
			}
			break;
		    } while (true);
		    if (in_array($status, [ 'FAIL', 'FAILED', 'ERROR' ], true))
			throw new \RuntimeException("deploying {$id} {$version} failed (task {$taskId}, status {$status})");
		}
		return [ [ 'id' => $id, 'version' => $version, 'taskId' => $taskId, 'status' => $status ], "{$id} {$version}: " . strtolower($status) . ($taskId !== '' ? " (task {$taskId})" : '') ];
	    case 'undeploy':
		$id = self::idOf($value('artifactId'), 'Artifact');
		$c->odata('DELETE', 'IntegrationRuntimeArtifacts(' . Cpi::key($id) . ')');
		return [ [ 'id' => $id, 'undeployed' => true ], "{$id} undeployed" ];
	    case 'api':
		[ $method, $path, $query, $body ] = $this->apiCall($text, $value);
		$out = $c->odata($method, $path, $query, $body);
		return [ $out, "{$method} {$path}" ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }
}
