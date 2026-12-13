<?php

/*
    SAP CPI failed message - starts the workflow when a message fails on a Cloud Integration tenant. It checks on its schedule (models\wf\WfSchedule, every 5 minutes by default;
    util\Scheduler runs runScheduled) through an API credential (CredentialSapCpiApi, `sapcpi_api`): the message processing logs with status FAILED (optionally also RETRY and
    ESCALATED) of all iFlows or of chosen ones that ended since the last check, minus a look-back (late writes: a log may be written after its end time). Each message starts a run
    once (models\TriggerState: the ids seen within the window); the first check only notes the messages already there. Runs: one per message (the variable: NodeAppSapCpi::mpl()
    + errorText, cut to MAX_ERROR_TEXT) or one per check { messages, count }; at most MAX_RUNS per check (the rest: the next check). Run in the designer: the newest failed message
*/

namespace plugins\SAP\models\node;

use plugins\SAP\util\Cpi;

class NodeTriggerSapCpiFailed extends \models\wf\WfNode {
    public static $type = 'trigger';
    public static $name = 'sapcpi-failed';
    public static $label = 'SAP CPI failed message';
    public static $icon = 'bi-diagram-3';
    public static $inputs = 0;
    public static $outputs = 1;
    public static $scheduled = true;

    const RUNS = [ 'each' => 'One run per message', 'batch' => 'One run per check with messages' ];
    const MAX_RUNS = 200;
    //the runs per check at most (MAX_RUNS; the check suite lowers it)
    public static $maxRuns = self::MAX_RUNS;
    //the logs read per check at most
    const MAX_LOGS = 5000;
    const TIMEOUT = 60;
    const LOOK_BACK = 2;
    const MAX_LOOK_BACK = 60;

    public static function configSchema() {
	$choices = [];
	if (\V::app()->config('app.mode') == 'web' && !\V::app()->user->isGuest && !empty(\V::app()->user->crtProject))
	    foreach(\models\Credential::choicesFor('sapcpi_api', \V::app()->config('rt.account')->_id ?? null, \V::app()->user->crtProject) as $c)
		$choices[$c['value']] = $c['label'];
	return array_merge([
	    [
		'key' => 'credential',
		'type' => 'select',
		'label' => 'SAP Cloud Integration (API) credential',
		'choices' => $choices,
		'help' => 'The tenant whose failed messages start the workflow (its key\'s roles: MonitoringDataRead)',
		'required' => true,
	    ],
	    [
		'key' => 'iflows',
		'type' => 'text',
		'label' => 'iFlows',
		'default' => '',
		'help' => 'Their names, separated by commas; empty: all',
		'ui' => [ 'width' => 12 ],
	    ],
	    [
		'key' => 'retry',
		'type' => 'switch',
		'label' => 'Also messages in Retry',
		'default' => false,
		'ui' => [ 'width' => 4, 'newRow' => true ],
	    ],
	    [
		'key' => 'escalated',
		'type' => 'switch',
		'label' => 'Also escalated messages',
		'default' => false,
		'ui' => [ 'width' => 4 ],
	    ],
	    [
		'key' => 'lookBack',
		'type' => 'number',
		'label' => 'Look-back (minutes)',
		'required' => true,
		'default' => self::LOOK_BACK,
		'help' => 'Each check also reads this far before the last one (logs written late); a message still starts one run',
		'validate' => [ [ 'inRange', 'lower' => 0, 'upper' => self::MAX_LOOK_BACK, 'skipEmpty' => true, 'message' => 'from 0 to ' . self::MAX_LOOK_BACK ] ],
		'ui' => [ 'width' => 4, 'step' => 1, 'advanced' => true ],
	    ],
	    [
		'key' => 'runs',
		'type' => 'select',
		'label' => 'Runs',
		'required' => true,
		'default' => 'each',
		'choices' => self::RUNS,
		'ui' => [ 'width' => 6, 'newRow' => true ],
	    ],
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Message variable',
		'required' => true,
		'default' => 'cpi',
		'help' => 'e.g. {{ cpi.iflow }}, {{ cpi.messageGuid }}, {{ cpi.errorText }}, {{ cpi.logEnd }}',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'width' => 6, 'variableName' => 'write' ],
	    ],
	], \models\wf\WfSchedule::configSchema([ 'mode' => 'interval', 'every' => 5, 'every_unit' => 'minutes' ]));
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	$error = \models\wf\WfSchedule::validate(is_array($this->config) ? $this->config : []);
	if ($error !== null) {
	    $this->errors('config', $error);
	    $valid = false;
	}
	$cred = (string)$this->cfg('credential', '');
	if ($cred !== '' && (!$this->workflow || empty(\models\Credential::findFor($this->workflow, $cred, 'sapcpi_api')))) {
	    $this->errors('config', 'SAP CPI failed message: choose an SAP Cloud Integration (API) credential of this project');
	    $valid = false;
	}
	return $valid;
    }

    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? 'cpi') : 'cpi';
	if (!\util\Validator::isIdentifier($name))
	    return [];
	if (is_array($config) && ($config['runs'] ?? 'each') === 'batch')
	    return [ $name => [ 'type' => 'object', 'info' => '{ messages, count }', 'fields' => [
		'messages' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'info' => 'a failed message' ] ], 'count' => [ 'type' => 'number' ] ] ] ];
	return [ $name => [ 'type' => 'object', 'info' => 'the failed message', 'fields' => [
	    'messageGuid' => [ 'type' => 'string', 'info' => 'its message processing log id' ], 'iflow' => [ 'type' => 'string', 'info' => 'the iFlow\'s name' ],
	    'iflowId' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string', 'info' => 'FAILED, RETRY or ESCALATED' ],
	    'errorText' => [ 'type' => 'string', 'info' => 'the error (cut to ' . NodeAppSapCpi::MAX_ERROR_TEXT . ' characters)' ],
	    'logStart' => [ 'type' => 'string', 'info' => 'ISO 8601' ], 'logEnd' => [ 'type' => 'string', 'info' => 'ISO 8601' ],
	    'correlationId' => [ 'type' => 'string' ], 'applicationMessageId' => [ 'type' => 'string' ], 'applicationMessageType' => [ 'type' => 'string' ],
	    'sender' => [ 'type' => 'string' ], 'receiver' => [ 'type' => 'string' ], 'customStatus' => [ 'type' => 'string' ],
	    'link' => [ 'type' => 'string', 'info' => 'the message in the monitor' ] ] ] ];
    }

    //the statuses the step watches
    protected static function statuses(array $cfg) {
	return array_merge([ 'FAILED' ], !empty($cfg['retry']) ? [ 'RETRY' ] : [], !empty($cfg['escalated']) ? [ 'ESCALATED' ] : []);
    }

    protected static function client($wf, array $cfg, $timeout) {
	$cred = \models\Credential::findFor($wf, (string)($cfg['credential'] ?? ''), 'sapcpi_api');
	if (!$cred)
	    throw new \Exception('SAP CPI failed message: the credential is no longer available');
	return $cred->client($wf->aid, $timeout);
    }

    public static function runScheduled($wf, array $node, $at) {
	$state = \models\TriggerState::acquire($wf, $node['wfid']);
	if (!$state) {
	    \V::app()->log->info("SAP CPI failed message: workflow {$wf->_id}, step {$node['wfid']}: the previous check is still running, skipped");
	    return;
	}
	try {
	    [ $data, $started ] = self::check($wf, $node, $state->dataArray());
	} catch (\Throwable $e) {
	    $state->release();
	    throw $e;
	}
	$state->finish($data);
	return $started;
    }

    //one check ($now: the time of the check, the suite's): [ the new state data { started, since (Unix time: the logs ended from it, minus the look-back, are read next),
    //seen { guid: LogEnd (Unix) } (the messages within the window, started or noted) }, the executions started ]
    public static function check($wf, array $node, array $data, $now = null) {
	$cfg = (array)($node['config'] ?? []);
	$now = $now ?? time();
	$first = empty($data['started']);
	$lookBack = 60 * max(0, min(self::MAX_LOOK_BACK, (int)($cfg['lookBack'] ?? self::LOOK_BACK)));
	$since = (int)($data['since'] ?? 0) ?: $now;
	$from = ($first ? $now : $since) - $lookBack;
	$seen = array_map('intval', (array)($data['seen'] ?? []));
	$c = self::client($wf, $cfg, self::TIMEOUT);
	[ $rows, $truncated ] = $c->odataList('MessageProcessingLogs', [ '$filter' => NodeAppSapCpi::logFilter(self::statuses($cfg), NodeAppSapCpi::names((string)($cfg['iflows'] ?? '')), $from, 0),
	    '$orderby' => 'LogEnd asc' ], self::MAX_LOGS);

	$events = [];
	$nextSince = $now;
	foreach($rows as $row) {
	    $m = NodeAppSapCpi::mpl($row);
	    $guid = $m['messageGuid'];
	    if ($guid === '' || isset($seen[$guid]))
		continue;
	    $end = Cpi::unix($row['LogEnd'] ?? '') ?: $now;
	    if ($first) {
		$seen[$guid] = $end;
		continue;
	    }
	    if (count($events) >= self::$maxRuns) {
		//the rest: the next check reads from the first one left
		$nextSince = min($nextSince, $end + $lookBack);
		break;
	    }
	    $events[] = $m;
	    $seen[$guid] = $end;
	}
	//more logs than read: the next check reads from the last one read
	if ($truncated && $rows)
	    $nextSince = min($nextSince, (Cpi::unix(end($rows)['LogEnd'] ?? '') ?: $now) + $lookBack);
	//only the messages that can come back in the next window are kept
	$keepFrom = $nextSince - $lookBack - 60;
	$seen = array_filter($seen, fn($t) => $t >= $keepFrom);

	$name = \util\Validator::isIdentifier((string)($cfg['variable'] ?? '')) ? (string)$cfg['variable'] : 'cpi';
	$batch = ($cfg['runs'] ?? 'each') === 'batch';
	foreach($events as $i => $m) {
	    try {
		$events[$i]['errorText'] = NodeAppSapCpi::errorTextOf($c, $m['messageGuid']);
	    } catch (\RuntimeException $e) {
		$events[$i]['errorText'] = '';
	    }
	}
	$values = !$events ? [] : ($batch ? [ [ 'messages' => $events, 'count' => count($events) ] ] : $events);
	$started = [];
	foreach($values as $v) {
	    $exe = \models\wf\WfExecution::startFor($wf, 'sapcpi', [ 'started_at' => new \MongoDB\BSON\UTCDateTime(), 'vars' => [ $name => $v ] ], $node['wfid']);
	    $exe->log($node['wfid'], isset($v['messages']) ? 'SAP CPI: ' . \util\Format::plural($v['count'], 'failed message')
		: "SAP CPI: {$v['iflow']}: message {$v['messageGuid']} " . strtolower($v['status']));
	    $exe->queue();
	    $started[] = $exe;
	}
	return [ [ 'started' => true, 'since' => $nextSince, 'seen' => (object)$seen ], $started ];
    }

    //Run in the designer: one run with the newest message the step watches (its error text); the trigger's state is not changed
    public static function startNow($wf, array $node) {
	$cfg = (array)($node['config'] ?? []);
	try {
	    $c = self::client($wf, $cfg, 30);
	    [ $rows ] = $c->odataList('MessageProcessingLogs', [ '$filter' => NodeAppSapCpi::logFilter(self::statuses($cfg), NodeAppSapCpi::names((string)($cfg['iflows'] ?? '')), 0, 0),
		'$orderby' => 'LogEnd desc', '$top' => '1' ], 1);
	    if (!$rows)
		return [ 'executions' => [], 'message' => 'SAP CPI failed message: no failed message found' ];
	    $m = NodeAppSapCpi::mpl($rows[0]);
	    $m['errorText'] = NodeAppSapCpi::errorTextOf($c, $m['messageGuid']);
	} catch (\Throwable $e) {
	    return [ 'executions' => [], 'message' => 'SAP CPI failed message: ' . $e->getMessage() ];
	}
	$name = \util\Validator::isIdentifier((string)($cfg['variable'] ?? '')) ? (string)$cfg['variable'] : 'cpi';
	$exe = \models\wf\WfExecution::startFor($wf, 'sapcpi', [ 'started_at' => new \MongoDB\BSON\UTCDateTime(),
	    'vars' => [ $name => ($cfg['runs'] ?? 'each') === 'batch' ? [ 'messages' => [ $m ], 'count' => 1 ] : $m ] ], (string)$node['wfid']);
	$exe->save();
	return [ 'executions' => [ $exe ], 'message' => "Run with the newest failed message: {$m['iflow']}, {$m['messageGuid']}" ];
    }
}
