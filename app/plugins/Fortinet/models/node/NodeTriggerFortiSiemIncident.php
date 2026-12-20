<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: FortiSIEM incident - starts the workflow on new FortiSIEM incidents of a severity and worse, rule types, a text, organizations. It reads the incidents
    (POST pub/incident, FortiSIEM 6.3+) on its schedule (models\wf\WfSchedule, every 2 minutes by default; util\Scheduler runs runScheduled), oldest first; nothing has to be set up
    in FortiSIEM (for FortiSIEM calling qflows instead: the FortiSIEM notification trigger). Incident ids grow: what it has read is kept in models\TriggerState, locked during a check:
	{ floor, lastId, since (ms) }
	floor   the newest incident id at the first check (of the last 30 days): older incidents never start runs
	lastId  the newest incident started (or skipped as not matching)
	since   when the last check began: each check reads the incidents last seen from LAG before it
    The variable: the incident (NodeAppFsmIncidents::shaped), or { incidents, count } per check; at most MAX_RUNS per check (the others: the next check)
*/

namespace plugins\Fortinet\models\node;

class NodeTriggerFortiSiemIncident extends \models\wf\WfNode {
    //static data/structure
    public static $type = 'trigger';
    public static $name = 'fortisiem-incident';
    public static $label = 'FortiSIEM incident';
    public static $icon = 'bi-shield-shaded';
    public static $inputs = 0;
    public static $outputs = 1;
    public static $scheduled = true;

    const RUNS = [ 'each' => 'One run per incident', 'batch' => 'One run per check with incidents' ];
    const STATUSES = [ 'active' => 'Active', 'all' => 'Active or cleared' ];
    const MAX_RUNS = 200;
    const LAG = 300000;
    const FIRST = 30 * 86400000;
    const TIMEOUT = 60;
    const MAX_PAGES = 10;

    public static function configSchema() {
	$filters = array_map(function($f) {
	    unset($f['ui']['expression']);
	    return array_replace($f, $f['key'] === 'minSeverity' ? [ 'default' => 5 ] : []);
	}, NodeAppFsmIncidents::filterFields());
	return array_merge([
	    [
		'key' => 'credential',
		'type' => 'select',
		'label' => 'FortiSIEM credential',
		'choices' => NodeAppFortiSiem::credentialChoices(),
		'help' => 'The incidents are read with it',
		'required' => true,
	    ],
	    [
		'key' => 'status',
		'type' => 'select',
		'label' => 'Incidents',
		'required' => true,
		'default' => 'active',
		'choices' => self::STATUSES,
		'help' => 'Active: those cleared before a check do not start runs',
		'ui' => [ 'width' => 6 ],
	    ],
	], $filters, [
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
		'label' => 'Incident variable',
		'required' => true,
		'default' => 'incident',
		'help' => 'e.g. {{ incident.incidentId }}, {{ incident.incidentTitle }}, {{ incident.eventSeverity }}, {{ incident.incidentSrc }}',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'width' => 6, 'variableName' => 'write' ],
	    ],
	], \models\wf\WfSchedule::configSchema([ 'mode' => 'interval', 'every' => 2, 'every_unit' => 'minutes' ]));
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	$error = \models\wf\WfSchedule::validate(is_array($this->config) ? $this->config : []);
	if ($error !== null) {
	    $this->errors('config', $error);
	    $valid = false;
	}
	$id = (string)$this->cfg('credential', '');
	if ($id !== '' && (!$this->workflow || empty(\models\Credential::findFor($this->workflow, $id, 'fortisiem')))) {
	    $this->errors('config', 'FortiSIEM incident: choose a FortiSIEM credential of this project');
	    $valid = false;
	}
	return $valid;
    }

    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? 'incident') : 'incident';
	if (!\util\Validator::isIdentifier($name))
	    return [];
	if (is_array($config) && ($config['runs'] ?? 'each') === 'batch')
	    return [ $name => [ 'type' => 'object', 'info' => '{ incidents, count }', 'fields' => [
		'incidents' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'info' => 'an incident, as FortiSIEM gives it' ] ], 'count' => [ 'type' => 'number' ] ] ] ];
	return [ $name => self::incidentVariable() ];
    }

    //an incident's variable (shared with the FortiSIEM steps' docs and the notification trigger's `incident` field)
    public static function incidentVariable() {
	return [ 'type' => 'object', 'info' => 'the incident, as FortiSIEM gives it', 'fields' => [
	    'incidentId' => [ 'type' => 'number' ], 'incidentTitle' => [ 'type' => 'string' ], 'eventName' => [ 'type' => 'string', 'info' => 'the rule' ],
	    'eventType' => [ 'type' => 'string', 'info' => 'the rule\'s type, e.g. PH_RULE_SNMP_DOWN' ], 'eventSeverity' => [ 'type' => 'number', 'info' => '0 to 10' ],
	    'eventSeverityCat' => [ 'type' => 'string', 'info' => 'HIGH, MEDIUM or LOW' ], 'status' => [ 'type' => 'string', 'info' => 'active, auto cleared, manually cleared, system cleared' ],
	    'incidentSrc' => [ 'type' => 'string', 'info' => 'e.g. srcIpAddr:198.51.100.7,' ], 'incidentTarget' => [ 'type' => 'string', 'info' => 'e.g. hostIpAddr:10.0.0.5, hostName:web01,' ],
	    'customer' => [ 'type' => 'string', 'info' => 'the organization' ], 'count' => [ 'type' => 'number', 'info' => 'how many times it occurred' ],
	    'firstSeen' => [ 'type' => 'string', 'info' => 'ISO 8601' ], 'lastSeen' => [ 'type' => 'string', 'info' => 'ISO 8601' ],
	] ];
    }

    protected static function client($wf, array $cfg, $timeout) {
	$cred = \models\Credential::findFor($wf, (string)($cfg['credential'] ?? ''), 'fortisiem');
	if (!$cred)
	    throw new \Exception('FortiSIEM incident: the credential is no longer available');
	return $cred->client($wf->aid, $timeout);
    }

    public static function runScheduled($wf, array $node, $at) {
	$state = \models\TriggerState::acquire($wf, $node['wfid']);
	if (!$state) {
	    \V::app()->log->info("FortiSIEM incident: workflow {$wf->_id}, step {$node['wfid']}: the previous check is still running, skipped");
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

    //one check: [ the new state data, the executions started ]
    public static function check($wf, array $node, array $data) {
	$cfg = (array)($node['config'] ?? []);
	$fsm = self::client($wf, $cfg, self::TIMEOUT);
	$now = (int)floor(microtime(true) * 1000);
	if (!isset($data['lastId'])) {
	    [ $newest ] = NodeAppFsmIncidents::page($fsm, [], $now - self::FIRST, $now, 0, 1, 'incidentId', true);
	    $floor = (int)($newest[0]['incidentId'] ?? 0);
	    return [ [ 'floor' => $floor, 'lastId' => $floor, 'since' => $now ], [] ];
	}

	$lastId = (int)$data['lastId'];
	$since = (int)($data['since'] ?? $now);
	$match = NodeAppFsmIncidents::matcher($cfg);
	$filters = NodeAppFsmIncidents::statusFilter($cfg['status'] ?? 'active');
	$new = [];
	$cut = false;
	for($p = 0, $start = 0; $p < self::MAX_PAGES && !$cut; $p++, $start += NodeAppFsmIncidents::PAGE) {
	    [ $list, $total ] = NodeAppFsmIncidents::page($fsm, $filters, $since - self::LAG, $now, $start, NodeAppFsmIncidents::PAGE, 'incidentId', false);
	    foreach($list as $i) {
		$id = (int)($i['incidentId'] ?? 0);
		if ($id <= $lastId)
		    continue;
		if (count($new) >= self::MAX_RUNS) {
		    $cut = true;
		    break;
		}
		$lastId = $id;
		if ($match($i))
		    $new[] = NodeAppFsmIncidents::shaped($i);
	    }
	    if (count($list) < NodeAppFsmIncidents::PAGE || ($total !== null && $start + count($list) >= $total))
		break;
	}

	$name = \util\Validator::isIdentifier((string)($cfg['variable'] ?? '')) ? (string)$cfg['variable'] : 'incident';
	$values = !$new ? [] : (($cfg['runs'] ?? 'each') === 'batch' ? [ [ 'incidents' => $new, 'count' => count($new) ] ] : $new);
	$started = [];
	foreach($values as $v) {
	    $exe = \models\wf\WfExecution::startFor($wf, 'fortisiem-incident', [ 'started_at' => new \MongoDB\BSON\UTCDateTime(), 'vars' => [ $name => $v ] ], $node['wfid']);
	    $exe->log($node['wfid'], isset($v['incidents']) ? 'FortiSIEM: ' . \util\Format::plural($v['count'], 'incident') : 'FortiSIEM incident ' . NodeAppFsmIncidents::describe($v));
	    $exe->queue();
	    $started[] = $exe;
	}
	//cut: the next check reads the same window again from lastId
	return [ [ 'floor' => (int)($data['floor'] ?? 0), 'lastId' => $lastId, 'since' => $cut ? $since : $now ], $started ];
    }

    //Run in the designer: one run with the newest matching incident of the last 30 days; the trigger's state is not changed
    public static function startNow($wf, array $node) {
	$cfg = (array)($node['config'] ?? []);
	$now = (int)floor(microtime(true) * 1000);
	try {
	    [ $list ] = NodeAppFsmIncidents::page(self::client($wf, $cfg, 30), NodeAppFsmIncidents::statusFilter($cfg['status'] ?? 'active'), $now - self::FIRST, $now, 0, NodeAppFsmIncidents::PAGE, 'incidentId', true);
	} catch (\Throwable $e) {
	    return [ 'executions' => [], 'message' => 'FortiSIEM incident: ' . $e->getMessage() ];
	}
	$hits = array_values(array_filter($list, NodeAppFsmIncidents::matcher($cfg)));
	if (!$hits)
	    return [ 'executions' => [], 'message' => 'FortiSIEM incident: no incident of the last 30 days matches' ];
	$name = \util\Validator::isIdentifier((string)($cfg['variable'] ?? '')) ? (string)$cfg['variable'] : 'incident';
	$one = NodeAppFsmIncidents::shaped($hits[0]);
	$value = ($cfg['runs'] ?? 'each') === 'batch' ? [ 'incidents' => [ $one ], 'count' => 1 ] : $one;
	$exe = \models\wf\WfExecution::startFor($wf, 'fortisiem-incident', [ 'started_at' => new \MongoDB\BSON\UTCDateTime(), 'vars' => [ $name => $value ] ], (string)$node['wfid']);
	$exe->save();
	return [ 'executions' => [ $exe ], 'message' => 'Run with the newest matching incident: ' . NodeAppFsmIncidents::describe($one) ];
    }
}
