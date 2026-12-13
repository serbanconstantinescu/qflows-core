<?php

/*
    the base of the SAP Cloud Integration steps (not registered itself; NodeAppSap the shape and settings): the client util\Cpi of the step's credential (Call an iFlow: an
    iFlows credential, `sapcpi_runtime`; Monitoring and Manage: an API credential, `sapcpi_api`), and the shapes the steps and the failed message trigger give:
	mpl()        a message processing log: messageGuid, iflow (its name), iflowId, status, customStatus, logStart, logEnd (ISO 8601 UTC), correlationId, applicationMessageId,
	             applicationMessageType, sender, receiver, logLevel, transactionId, link (the monitor's page of the message)
	artifact()   a deployed (runtime) artifact: id, name, version, type, status, deployedBy, deployedOn
	design()     a design-time artifact of a package: id, name, version, packageId, description
	package()    an integration package: id, name, version, shortText, vendor, mode, createdBy, modifiedBy, modifiedAt
*/

namespace plugins\SAP\models\node;

use plugins\SAP\util\Cpi;

abstract class NodeAppSapCpi extends NodeAppSap {
    public static $icon = 'bi-diagram-3';
    public static $capability = 'sapcpi_api';
    public static $credentialLabel = 'SAP Cloud Integration (API) credential';
    public static $defaultVariable = 'cpi';

    //the statuses of a message processing log
    const STATUSES = [ 'FAILED' => 'Failed', 'RETRY' => 'Retry', 'ESCALATED' => 'Escalated', 'COMPLETED' => 'Completed', 'PROCESSING' => 'Processing',
	'CANCELLED' => 'Cancelled', 'DISCARDED' => 'Discarded', 'ABANDONED' => 'Abandoned' ];
    //an error text kept at most this long (the trigger's variable, the logs)
    const MAX_ERROR_TEXT = 4000;

    protected function makeClient($cred, $timeout) {
	return $cred->client($this->exec->aid, $timeout);
    }

    public static function mpl(array $r) {
	return [
	    'messageGuid' => (string)($r['MessageGuid'] ?? ''),
	    'iflow' => (string)($r['IntegrationFlowName'] ?? ($r['IntegrationArtifact']['Name'] ?? '')),
	    'iflowId' => (string)($r['IntegrationArtifact']['Id'] ?? ''),
	    'status' => (string)($r['Status'] ?? ''),
	    'customStatus' => (string)($r['CustomStatus'] ?? ''),
	    'logStart' => Cpi::iso($r['LogStart'] ?? null),
	    'logEnd' => Cpi::iso($r['LogEnd'] ?? null),
	    'correlationId' => (string)($r['CorrelationId'] ?? ''),
	    'applicationMessageId' => (string)($r['ApplicationMessageId'] ?? ''),
	    'applicationMessageType' => (string)($r['ApplicationMessageType'] ?? ''),
	    'sender' => (string)($r['Sender'] ?? ''),
	    'receiver' => (string)($r['Receiver'] ?? ''),
	    'logLevel' => (string)($r['LogLevel'] ?? ''),
	    'transactionId' => (string)($r['TransactionId'] ?? ''),
	    'link' => (string)($r['AlternateWebLink'] ?? ''),
	];
    }

    public static function artifact(array $r) {
	return [
	    'id' => (string)($r['Id'] ?? ''),
	    'name' => (string)($r['Name'] ?? ''),
	    'version' => (string)($r['Version'] ?? ''),
	    'type' => (string)($r['Type'] ?? ''),
	    'status' => (string)($r['Status'] ?? ''),
	    'deployedBy' => (string)($r['DeployedBy'] ?? ''),
	    'deployedOn' => Cpi::iso($r['DeployedOn'] ?? null),
	];
    }

    public static function design(array $r) {
	return [
	    'id' => (string)($r['Id'] ?? ''),
	    'name' => (string)($r['Name'] ?? ''),
	    'version' => (string)($r['Version'] ?? ''),
	    'packageId' => (string)($r['PackageId'] ?? ''),
	    'description' => (string)($r['Description'] ?? ''),
	];
    }

    public static function package(array $r) {
	return [
	    'id' => (string)($r['Id'] ?? ''),
	    'name' => (string)($r['Name'] ?? ''),
	    'version' => (string)($r['Version'] ?? ''),
	    'shortText' => (string)($r['ShortText'] ?? ''),
	    'vendor' => (string)($r['Vendor'] ?? ''),
	    'mode' => (string)($r['Mode'] ?? ''),
	    'createdBy' => (string)($r['CreatedBy'] ?? ''),
	    'modifiedBy' => (string)($r['ModifiedBy'] ?? ''),
	    'modifiedAt' => Cpi::iso($r['ModifiedDate'] ?? ($r['ModificationDate'] ?? null)),
	];
    }

    //the error text of message $guid (MessageProcessingLogs('<guid>')/ErrorInformation/$value), cut to $max characters; '' when there is none
    public static function errorTextOf(Cpi $c, $guid, $max = self::MAX_ERROR_TEXT) {
	$v = $c->value('MessageProcessingLogs(' . Cpi::key($guid) . ')/ErrorInformation/$value');
	$t = $v === null ? '' : trim($v[0]);
	return mb_strlen($t) > $max ? mb_substr($t, 0, $max) . '…' : $t;
    }

    //the $filter of message processing logs: statuses, iFlow names, LogEnd from / to (Unix times), correlation / application id
    public static function logFilter(array $statuses, array $iflows, $from, $to, $correlationId = '', $applicationId = '') {
	$and = [];
	if ($statuses)
	    $and[] = '(' . implode(' or ', array_map(fn($s) => 'Status eq ' . Cpi::literal($s), $statuses)) . ')';
	if ($iflows)
	    $and[] = '(' . implode(' or ', array_map(fn($n) => 'IntegrationFlowName eq ' . Cpi::literal($n), $iflows)) . ')';
	if ($from)
	    $and[] = 'LogEnd ge ' . Cpi::datetime($from);
	if ($to)
	    $and[] = 'LogEnd le ' . Cpi::datetime($to);
	if ($correlationId !== '')
	    $and[] = 'CorrelationId eq ' . Cpi::literal($correlationId);
	if ($applicationId !== '')
	    $and[] = 'ApplicationMessageId eq ' . Cpi::literal($applicationId);
	return implode(' and ', $and);
    }

    //names (iFlows): a list, or separated by commas / new lines
    public static function names($value) {
	$parts = is_array($value) ? array_values($value) : preg_split('/[\r\n,]+/', \util\Expression::toText($value));
	return array_values(array_unique(array_filter(array_map(fn($v) => trim(\util\Expression::toText(is_array($v) ? ($v['name'] ?? $v['id'] ?? '') : $v)), $parts), fn($v) => $v !== '')));
    }

    //a time setting (ISO 8601, or what strtotime reads, e.g. "-1 hour"): a Unix time; empty: null
    protected static function timeOf($raw, $label) {
	$raw = trim((string)$raw);
	if ($raw === '')
	    return null;
	$t = strtotime($raw);
	if ($t === false)
	    throw new \RuntimeException("{$label}: not a time: `" . mb_substr($raw, 0, 40) . '` (e.g. 2026-11-01T08:00:00Z, or -2 hours)');
	return $t;
    }

    //an id setting (a message GUID, an artifact id): text without quotes, slashes or spaces; $label in its error
    protected static function idOf($raw, $label) {
	$v = trim(\util\Expression::toText(is_array($raw) ? ($raw['messageGuid'] ?? $raw['id'] ?? '') : $raw));
	if ($v === '')
	    throw new \RuntimeException("{$label}: empty");
	if (mb_strlen($v) > 200 || preg_match('~[\s/\\\\]~', $v))
	    throw new \RuntimeException("{$label}: not an id: `" . mb_substr($v, 0, 60) . '`');
	return $v;
    }
}
