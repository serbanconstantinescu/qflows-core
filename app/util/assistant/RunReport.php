<?php

/*
    CLD: 2026-12-27T19:00:00+02:00: what the Assistant gets of a failed run to say why it failed (tool explain_execution: util\assistant\Tools; the Explain button of the Executions panel): the step
    that failed with its settings as they were in that run, the variables it uses (shortened; the others by name), its credentials by name and state, the log's last lines, whether
    the step has changed since, whether the run can be continued, the workflow's other recent runs. The Assistant's only: not a tool of the MCP server or of the AI steps.
    Secrets are left out, as from an AI step's trace: the values of settings and headers named like one, what looks like one in a text, the values of the project's
    credentials wherever they turn up (an error often repeats the request). A secret with no such sign (e.g. typed in a Code step) cannot be caught
*/

namespace util\assistant;

use models\AuditLog;
use util\agent\Tracer;

class RunReport {
    //characters of a text, items of a list, levels of a value, characters of a variable (as JSON); lines of the log; earlier runs looked at
    const TEXT = 500;
    const SETTING = 4000;
    const ITEMS = 5;
    const DEPTH = 6;
    const VALUE = 3000;
    const LINES = 40;
    const RUNS = 50;

    private $secrets = [];

    //the report on execution $id of project $project, read as the signed-in user (Workflow::read); \ErrorException: none, or it did not fail
    public static function of($id, $project) {
	$om = \V::app()->om;
	$exe = \util\Validator::rule('oid', (string)$id) ? $om->findOne('WfExecution', [ '_id' => $id, 'aid' => $project->aid, 'project' => $project->_id ]) : null;
	$wf = $exe ? $om->findOne('Workflow', [ '_id' => $exe->wf, 'aid' => $project->aid ]) : null;
	if (!$wf || !\V::app()->user->can('Workflow::read', [ 'object' => $wf ]))
	    throw new \ErrorException("no execution `{$id}` in this project");
	if ((string)$exe->state !== 'error')
	    throw new \ErrorException("this execution did not fail (its state: {$exe->state}): get_execution reads it");
	return (new self())->build($exe, $wf, $project);
    }

    private function build($exe, $wf, $project) {
	$credentials = [];
	foreach(\V::app()->om->find('Credential', [ 'aid' => $project->aid ] + \models\Credential::visibleInQuery($project->_id)) as $c) {
	    $credentials[(string)$c->_id] = $c;
	    $this->secrets += Tracer::secretsOf($c);
	}
	$node = $exe->__nodes[(string)$exe->failed_step] ?? null;
	$config = $node && is_array($node->config) ? $node->config : [];
	$log = [];
	foreach($exe->messages(self::LINES) as $l)
	    $log[] = [ 'time' => \util\Format::date($l['ts'] ?? null, DATE_ATOM) ?: null, 'step' => $this->title($exe, $l['node'] ?? null), 'message' => $this->text($l['message'] ?? '', self::TEXT) ];
	$problem = $exe->continueProblem();
	$now = $problem === null ? $exe->stepsNow($wf) : null;
	return [
	    'execution' => (string)$exe->_id,
	    'workflow' => [ 'id' => (string)$wf->_id, 'name' => (string)$wf->name, 'ran' => is_numeric($exe->version) ? 'published version ' . (int)$exe->version : 'the draft' ],
	    'started_by' => (string)$exe->trigger,
	    'started_at' => \util\Format::date($exe->start_at, DATE_ATOM) ?: null,
	    'failed_at' => \util\Format::date($exe->end_at, DATE_ATOM) ?: null,
	    'error' => $this->text($exe->error, self::SETTING),
	    'failed_step' => $node ? [ 'id' => (string)$node->wfid, 'title' => (string)$node->title, 'type' => (string)$node->fqname, 'settings' => $this->clean($config, self::SETTING),
		'retry' => $node->retry ?: null, 'tries_in_this_run' => $node->tries, 'inside_loop' => $node->parentId ? $this->title($exe, $node->parentId) : null,
		'after' => $this->before($exe, (string)$node->wfid), 'since_then' => $this->since($wf, $node) ] : null,
	    'credentials' => $this->credentialsIn($config, $credentials),
	    'variables' => $this->variables($exe, $config),
	    'log' => $log,
	    'continue' => $problem !== null ? [ 'possible' => false, 'why' => $problem ] : [ 'possible' => true, 'with_the_same_steps' => true, 'with_the_workflow_as_it_is_now' => $exe->continueProblemOn($now) ?? true ],
	    'other_runs' => $this->otherRuns($exe),
	];
    }

    private function title($exe, $wfid) {
	return $wfid === null ? null : (string)(($exe->__nodes[$wfid] ?? null)?->title ?: $wfid);
    }

    //the steps connected to step $wfid
    private function before($exe, $wfid) {
	$from = [];
	foreach($exe->__edges as $e)
	    if ((string)$e->toNode === $wfid)
		$from[(string)$e->fromNode] = $this->title($exe, (string)$e->fromNode);
	return array_values($from);
    }

    //step $node of the run against the draft's
    private function since($wf, $node) {
	foreach((is_array($wf->nodes) ? $wf->nodes : []) as $n)
	    if (!empty($n['isNode']) && (string)$n['wfid'] === (string)$node->wfid)
		return (string)$n['fqname'] === (string)$node->fqname && ($n['config'] ?? []) == ($node->config ?? []) ? 'the draft has it with the same settings' : 'changed in the draft since';
	return 'no longer in the draft';
    }

    //the credentials chosen in $config, by name and state; an expression gives one: only the expression is known
    private function credentialsIn(array $config, array $credentials) {
	$list = [];
	foreach($config as $key => $value) {
	    if (!is_string($value) || $value === '')
		continue;
	    if ($c = $credentials[$value] ?? null)
		$list[] = [ 'setting' => $key, 'name' => (string)$c->name, 'type' => $c::$label, 'status' => (string)$c->status, 'status_message' => $this->text($c->status_message, self::TEXT) ];
	    elseif (stripos($key, 'credential') !== false)
		$list[] = [ 'setting' => $key ] + (\models\wf\WfNode::isExpression($value) ? [ 'given_by' => $this->text($value, self::TEXT) ] : [ 'problem' => 'not a credential this project can use now' ]);
	}
	return $list;
    }

    //the run's variables at its end: those named in $config with their values, the others by name; the project variables it names: whether they exist
    private function variables($exe, array $config) {
	$text = \util\JSON::encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	$used = $others = $project = [];
	foreach((array)$exe->variables as $name => $value) {
	    if (!preg_match('/(?<![\w.$])' . preg_quote((string)$name, '/') . '(?![\w$])/u', $text)) {
		$others[] = (string)$name;
		continue;
	    }
	    $value = preg_match(AuditLog::SECRET_KEYS, (string)$name) && is_string($value) ? AuditLog::REMOVED : $this->clean($value, self::TEXT);
	    $json = \util\JSON::encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	    $used[$name] = mb_strlen($json) > self::VALUE ? mb_substr($json, 0, self::VALUE) . ' … (cut)' : $value;
	}
	$vars = $exe->expressionVariables()[\models\credential\CredentialVariable::EXPRESSION_NAME] ?? [];
	preg_match_all('/(?<![\w.$])' . \models\credential\CredentialVariable::EXPRESSION_NAME . '\.(\w+)/', $text, $m);
	foreach(array_unique($m[1]) as $name)
	    $project[$name] = !array_key_exists($name, (array)$vars) ? 'does not exist' : ((string)\util\Expression::toText($vars[$name]) === '' ? 'empty' : 'has a value');
	return [ 'used_by_the_step' => (object)$used, 'other_names' => array_slice($others, 0, 100), 'project_variables' => (object)$project ];
    }

    //the workflow's runs around this one: a failure that repeats, or a first one
    private function otherRuns($exe) {
	$n = $failed = $same = 0;
	$ok = null;
	foreach(\V::app()->om->find('WfExecution', [ 'wf' => $exe->wf, 'aid' => $exe->aid, 'test_run' => null, 'only_step' => null, '_id' => [ '$lt' => $exe->_id ] ],
	    [ 'sort' => [ '_id' => -1 ], 'limit' => self::RUNS, 'arrays' => true, 'projection' => [ 'state' => 1, 'failed_step' => 1, 'end_at' => 1 ] ]) as $r) {
	    $n++;
	    if (($r['state'] ?? '') === 'end')
		$ok ??= $r['end_at'] ?? null;
	    if (($r['state'] ?? '') === 'error') {
		$failed++;
		$same += (string)($r['failed_step'] ?? '') === (string)$exe->failed_step ? 1 : 0;
	    }
	}
	$later = \V::app()->om->findOne('WfExecution', [ 'wf' => $exe->wf, 'aid' => $exe->aid, 'test_run' => null, 'only_step' => null, 'state' => 'end', '_id' => [ '$gt' => $exe->_id ] ],
	    [ 'arrays' => true, 'projection' => [ '_id' => 1 ] ]);
	return [ 'runs_before_it_looked_at' => $n, 'failed' => $failed, 'failed_at_the_same_step' => $same, 'last_completed_before_it' => $ok ? \util\Format::date($ok, DATE_ATOM) : null,
	    'one_completed_since' => (bool)$later ];
    }

    // ------------------------------------------------------------------------------------

    //$v without secrets, shortened: texts at $max characters, lists at ITEMS
    private function clean($v, $max, $depth = 0) {
	if ($v instanceof \MongoDB\BSON\UTCDateTime)
	    return \util\Format::date($v, DATE_ATOM);
	if ($v instanceof \MongoDB\BSON\ObjectId)
	    return (string)$v;
	if (is_object($v))
	    $v = method_exists($v, 'getArrayCopy') ? $v->getArrayCopy() : get_object_vars($v);
	if (is_string($v))
	    return $this->text($v, $max);
	if (!is_array($v))
	    return $v;
	if ($depth >= self::DEPTH)
	    return '(' . count($v) . ' entries)';
	$list = array_is_list($v);
	$out = [];
	//a header, a query parameter: { name, value }
	$named = !$list && isset($v['name'], $v['value']) && is_string($v['name']) && preg_match(AuditLog::SECRET_KEYS, $v['name']);
	foreach($list && $max !== self::SETTING ? array_slice($v, 0, self::ITEMS) : $v as $k => $x)
	    $out[$k] = is_string($x) && (($named && $k === 'value') || (is_string($k) && preg_match(AuditLog::SECRET_KEYS, $k))) ? self::secretSetting($x) : $this->clean($x, $max, $depth + 1);
	if ($list && count($v) > count($out))
	    $out[] = '… ' . (count($v) - count($out)) . ' more';
	return $out;
    }

    //the value of a setting named like a secret: only its expressions, which tell where it comes from (Bearer {{ vars.token }})
    private static function secretSetting($text) {
	if ($text === '')
	    return '';
	return preg_match('/^\s*(?:(?:Bearer|Basic|Token)\s+)?\{\{[^{}\'"`]*\}\}\s*$/i', $text) ? $text : AuditLog::REMOVED;
    }

    //secrets first, then the cut: half a secret would not be recognized
    private function text($text, $max) {
	$text = Tracer::withoutSecrets((string)$text, $this->secrets);
	return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '… (' . mb_strlen($text) . ' characters)' : $text;
    }
}
