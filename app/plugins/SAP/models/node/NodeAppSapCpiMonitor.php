<?php

/*
    SAP Cloud Integration: Monitoring - reads the tenant through the OData API, with an API credential (CredentialSapCpiApi, `sapcpi_api`); nothing is changed. Operations:
	logs          message processing logs: by status, iFlow names, the time they ended (from / to), correlation id or application message id; newest first; up to At most:
	              { items: [ mpl() ], count, total, truncated }
	log           one message processing log by its id (e.g. {{ iflow.messageId }}): mpl() + errorText (its ErrorInformation, when it has one)
	attachments   the attachments of a message processing log: [ { id, name, contentType, size, timeStamp } ]; with "Save their content": each also saved to the
	              project's Files (file)
	artifacts     the deployed (runtime) artifacts, optionally of a status: [ artifact() ]
	artifact      one deployed artifact: artifact() + errorText (when it is in error)
	packages      the integration packages: [ package() ]
	packageArtifacts  the integration flows (design-time artifacts) of a package: [ design() ]
	api           Call the API: a GET of any resource of the OData API (the decoded answer)
    All read (an AI step's tools: ticked by default)
*/

namespace plugins\SAP\models\node;

use plugins\SAP\util\Cpi;

class NodeAppSapCpiMonitor extends NodeAppSapCpi {
    public static $name = 'sapcpi-monitor';
    public static $label = 'SAP CPI Monitoring';
    public static $icon = 'bi-activity';
    public static $defaultOperation = 'logs';
    public static $defaultVariable = 'cpi';

    const OPERATIONS = [
	'logs' => 'List message processing logs',
	'log' => 'Get a message processing log',
	'attachments' => 'List a message\'s attachments',
	'artifacts' => 'List deployed artifacts',
	'artifact' => 'Get a deployed artifact',
	'packages' => 'List integration packages',
	'packageArtifacts' => 'List a package\'s integration flows',
	'api' => 'Call the API (read)',
    ];
    const WRITES = [];
    const LISTS = [ 'logs', 'attachments', 'artifacts', 'packages', 'packageArtifacts' ];
    const RUNTIME_STATUSES = [ 'any' => 'Any status', 'STARTED' => 'Started', 'STARTING' => 'Starting', 'ERROR' => 'Error', 'STOPPING' => 'Stopping' ];

    protected static function operationFields() {
	return array_merge([
	    self::field('status', 'Status', [ 'logs' ], [ 'type' => 'select', 'default' => 'FAILED', 'choices' => [ 'any' => 'Any status' ] + self::STATUSES, 'ui' => [ 'width' => 6 ] ]),
	    self::field('iflows', 'iFlows', [ 'logs' ], [ 'help' => 'Their names, separated by commas; empty: all', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    self::field('from', 'Ended from', [ 'logs' ], [ 'help' => 'A time (2026-11-01T08:00:00Z) or a relative one (-1 hour); empty: no limit', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('to', 'Ended until', [ 'logs' ], [ 'help' => 'Empty: now', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('correlationId', 'Correlation id', [ 'logs' ], [ 'ui' => [ 'expression' => 'text', 'width' => 6, 'advanced' => true ] ]),
	    self::field('applicationId', 'Application message id', [ 'logs' ], [ 'ui' => [ 'expression' => 'text', 'width' => 6, 'advanced' => true ] ]),
	    self::field('messageGuid', 'Message', [ 'log', 'attachments' ], [ 'required' => true, 'help' => 'Its message processing log id, e.g. {{ iflow.messageId }} or {{ cpi.messageGuid }}',
		'ui' => [ 'expression' => 'text' ] ]),
	    self::field('saveContent', 'Save their content', [ 'attachments' ], [ 'type' => 'switch', 'default' => false, 'help' => 'Each attachment saved to the project\'s Files' ]),
	    //CLD: 2026-11-27T12:00:00+02:00: the folder of Files the saved files go in
	    self::filesFolderField([ 'ui' => [ 'showIf' => "data.operation === 'attachments' && !!data.saveContent" ] ]),
	    self::field('runtimeStatus', 'Status', [ 'artifacts' ], [ 'type' => 'select', 'default' => 'any', 'choices' => self::RUNTIME_STATUSES, 'ui' => [ 'width' => 6 ] ]),
	    self::field('artifactId', 'Artifact', [ 'artifact' ], [ 'required' => true, 'help' => 'Its id (e.g. the iFlow\'s id)', 'ui' => [ 'expression' => 'text' ] ]),
	    self::field('packageId', 'Package', [ 'packageArtifacts' ], [ 'required' => true, 'help' => 'Its id', 'ui' => [ 'expression' => 'text' ] ]),
	], self::apiFields('A resource of the API, after /api/v1/ (e.g. MessageProcessingLogs, IntegrationRuntimeArtifacts(\'MyFlow\'))', [ 'GET' ]));
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$c = $this->client;
	switch($operation) {
	    case 'logs':
		$status = (string)$this->cfg('status', 'FAILED');
		$filter = self::logFilter(isset(self::STATUSES[$status]) ? [ $status ] : [], self::names($value('iflows')), self::timeOf($text('from'), 'Ended from'),
		    self::timeOf($text('to'), 'Ended until'), $text('correlationId'), $text('applicationId'));
		[ $rows, $truncated, $total ] = $c->odataList('MessageProcessingLogs', [ '$filter' => $filter, '$orderby' => 'LogEnd desc', '$inlinecount' => 'allpages' ], $this->maxItems());
		return $this->listResult(array_map([ self::class, 'mpl' ], $rows), $truncated, 'message', $total);
	    case 'log':
		$guid = self::idOf($value('messageGuid'), 'Message');
		$d = (array)$c->odata('GET', 'MessageProcessingLogs(' . Cpi::key($guid) . ')');
		$m = self::mpl($d);
		$m['errorText'] = in_array($m['status'], [ 'COMPLETED', 'PROCESSING' ], true) ? '' : self::errorTextOf($c, $guid);
		return [ $m, "message {$guid}: {$m['iflow']}, " . strtolower($m['status']) ];
	    case 'attachments':
		$guid = self::idOf($value('messageGuid'), 'Message');
		[ $rows, $truncated ] = $c->odataList('MessageProcessingLogs(' . Cpi::key($guid) . ')/Attachments', [], $this->maxItems());
		$save = (bool)$this->cfg('saveContent', false);
		$items = [];
		foreach($rows as $a) {
		    $item = [ 'id' => (string)($a['Id'] ?? ''), 'name' => (string)($a['Name'] ?? ''), 'contentType' => (string)($a['ContentType'] ?? ''),
			'size' => isset($a['PayloadSize']) ? (int)$a['PayloadSize'] : null, 'timeStamp' => Cpi::iso($a['TimeStamp'] ?? null), 'file' => null ];
		    if ($save && $item['id'] !== '') {
			$v = $c->value('MessageProcessingLogAttachments(' . Cpi::key($item['id']) . ')/$value');
			if ($v !== null) {
			    $name = $item['name'] !== '' ? $item['name'] : $item['id'];
			    if (pathinfo($name, PATHINFO_EXTENSION) === '' && ($ext = array_search(strtolower(explode(';', $item['contentType'])[0]), \models\File::CONTENT_TYPES, true)))
				$name .= ".{$ext}";
			    $item['file'] = $this->saveFile($name, $v[0], $item['contentType'] ?: null);
			}
		    }
		    $items[] = $item;
		}
		return $this->listResult($items, $truncated, 'attachment');
	    case 'artifacts':
		$status = (string)$this->cfg('runtimeStatus', 'any');
		[ $rows, $truncated ] = $c->odataList('IntegrationRuntimeArtifacts', isset(self::RUNTIME_STATUSES[$status]) && $status !== 'any' ? [ '$filter' => 'Status eq ' . Cpi::literal($status) ] : [], $this->maxItems());
		return $this->listResult(array_map([ self::class, 'artifact' ], $rows), $truncated, 'deployed artifact');
	    case 'artifact':
		$id = self::idOf($value('artifactId'), 'Artifact');
		$a = self::artifact((array)$c->odata('GET', 'IntegrationRuntimeArtifacts(' . Cpi::key($id) . ')'));
		$a['errorText'] = '';
		if ($a['status'] === 'ERROR') {
		    $v = $c->value('IntegrationRuntimeArtifacts(' . Cpi::key($id) . ')/ErrorInformation/$value');
		    $a['errorText'] = $v === null ? '' : mb_substr(trim($v[0]), 0, self::MAX_ERROR_TEXT);
		}
		return [ $a, "artifact {$a['id']} {$a['version']}: " . strtolower($a['status']) ];
	    case 'packages':
		[ $rows, $truncated ] = $c->odataList('IntegrationPackages', [], $this->maxItems());
		return $this->listResult(array_map([ self::class, 'package' ], $rows), $truncated, 'package');
	    case 'packageArtifacts':
		$id = self::idOf($value('packageId'), 'Package');
		[ $rows, $truncated ] = $c->odataList('IntegrationPackages(' . Cpi::key($id) . ')/IntegrationDesigntimeArtifacts', [], $this->maxItems());
		return $this->listResult(array_map([ self::class, 'design' ], $rows), $truncated, 'integration flow');
	    case 'api':
		[ $method, $path, $query ] = $this->apiCall($text, $value, [ 'GET' ]);
		$out = $c->odata('GET', $path, $query);
		return [ $out, "GET {$path}" . (is_array($out) && isset($out['results']) ? ': ' . \util\Format::plural(count((array)$out['results']), 'result') : '') ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }
}
