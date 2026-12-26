<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Workflow failed - a failed run of a published workflow of the project (or of the chosen ones) starts this workflow, e.g. to tell a channel or open a
    ticket. The hook execution:stopped (runStopped) starts it, in a job of its own.
    Not for: runs of a draft, tests, a workflow another one runs and waits for (that one fails, or goes on by its error output), and the runs started from this trigger with all they
    run themselves: a failing alert never starts another one
*/

namespace models\node;

class NodeTriggerFailure extends \models\wf\WfNode {
    public static $type = 'trigger';
    public static $name = 'failure';
    public static $label = 'Workflow failed';
    public static $icon = 'bi-exclamation-octagon';
    public static $inputs = 0;
    public static $outputs = 1;

    //At most once: seconds, per failing workflow
    const EVERY = [ '0' => 'For each failed run', '300' => 'Once in 5 minutes per workflow', '900' => 'Once in 15 minutes per workflow', '3600' => 'Once an hour per workflow', '86400' => 'Once a day per workflow' ];

    public static function configSchema() {
	return [
	    [
		'key' => 'workflows',
		'type' => 'select',
		'multiple' => true,
		'label' => 'Workflows',
		'default' => [],
		'choices' => self::workflowChoices(),
		'help' => 'Empty: every workflow of the project. Only the runs of a published version count, not those of a draft',
		'ui' => [ 'width' => 12 ],
	    ],
	    [
		'key' => 'every',
		'type' => 'select',
		'label' => 'Start',
		'required' => true,
		'default' => '0',
		'choices' => self::EVERY,
		'help' => 'The failures between two starts are counted in failure.more',
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Variable',
		'required' => true,
		'default' => 'failure',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'variableName' => 'write', 'width' => 6 ],
	    ],
	];
    }

    //the workflows of the current project, for the designer
    protected static function workflowChoices() {
	if (\V::app()->config('app.mode') != 'web' || \V::app()->user->isGuest || empty(\V::app()->user->crtProject))
	    return [];
	$account = \V::app()->config('rt.account')->_id ?? null;
	$project = \V::app()->user->crtProject;
	return self::rememberedChoices("failure:{$account}:{$project}", function() use ($account, $project) {
	    $list = [];
	    foreach(\V::app()->om->find('Workflow', [ 'aid' => $account, 'project' => \V::app()->om->to_oid($project) ], [ 'arrays' => true, 'sort' => [ 'name' => 1 ], 'projection' => [ 'name' => 1 ] ]) as $w)
		$list[(string)$w['_id']] = (string)$w['name'];
	    return $list;
	});
    }

    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? 'failure') : 'failure';
	return \util\Validator::isIdentifier($name) ? [ $name => [ 'type' => 'object', 'info' => 'the failed run', 'fields' => [
	    'workflow' => [ 'type' => 'object', 'info' => 'the workflow that failed', 'fields' => [ 'id' => [ 'type' => 'string' ], 'name' => [ 'type' => 'string' ] ] ],
	    'error' => [ 'type' => 'string', 'info' => 'the error' ],
	    'step' => [ 'type' => 'string', 'info' => 'the step that failed; null when the run ended for another reason' ],
	    'execution' => [ 'type' => 'string', 'info' => 'the id of the run' ],
	    'url' => [ 'type' => 'string', 'info' => 'opens the run in the designer' ],
	    'trigger' => [ 'type' => 'string', 'info' => 'what started it, e.g. webhook' ],
	    'version' => [ 'type' => 'number', 'info' => 'the published version it ran' ],
	    'started_at' => [ 'type' => 'string' ],
	    'failed_at' => [ 'type' => 'string' ],
	    'more' => [ 'type' => 'number', 'info' => 'the failures of this workflow since the last start, not told' ],
	] ] ] : [];
    }

    //the failed run $exe as the variable; its steps may not be read ($exe of WfExecution::endLost)
    private static function valueOf($exe, $wf, $more = 0) {
	$step = (string)$exe->failed_step;
	$iso = fn($t) => $t instanceof \MongoDB\BSON\UTCDateTime ? $t->toDateTime()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(DATE_ATOM) : null;
	return [
	    'workflow' => [ 'id' => (string)$wf->_id, 'name' => (string)$wf->name ],
	    'error' => (string)($exe->error ?: 'The run ended with an error'),
	    'step' => $step !== '' ? (string)($exe->__nodes[$step]->title ?? $step) : null,
	    'execution' => (string)$exe->_id,
	    'url' => \V::app()->createAbsoluteUrl('/workflow/index', [ 'id' => $wf->_id, 'execution' => $exe->_id ]),
	    'trigger' => (string)$exe->trigger,
	    'version' => is_numeric($exe->version) ? (int)$exe->version : null,
	    'started_at' => $iso($exe->start_at),
	    'failed_at' => $iso($exe->end_at) ?? date(DATE_ATOM),
	    'more' => (int)$more,
	];
    }

    //hook execution:stopped
    public static function runStopped($exe) {
	if ((string)$exe->state !== 'error' || !empty($exe->test_run) || !is_numeric($exe->version) || !empty($exe->input['caller']['wait']) || self::fromAlert($exe))
	    return;
	$om = \V::app()->om;
	$alerts = $om->find('Workflow', [ 'aid' => $exe->aid, 'project' => $exe->project, 'status' => \models\Workflow::PUBLISHED, 'live_trigger.fqname' => 'trigger::failure', '_id' => [ '$ne' => $exe->wf ] ]);
	$failed = null;
	foreach($alerts as $wf) {
	    //one that cannot start does not stop the others, nor the run's own end
	    try {
		$failed ??= $om->findOne('Workflow', [ '_id' => $exe->wf, 'aid' => $exe->aid ], [ 'projection' => [ 'nodes' => 0 ] ]);
		$live = $failed ? $wf->liveCopy() : null;
		$node = null;
		foreach(($live && is_array($live->nodes) ? $live->nodes : []) as $n)
		    if (($n['wfid'] ?? null) === ($live->trigger['wfid'] ?? ''))
			$node = $n;
		$cfg = is_array($node['config'] ?? null) ? $node['config'] : [];
		$chosen = array_filter(array_map('strval', (array)($cfg['workflows'] ?? [])));
		if (!$node || ($chosen && !in_array((string)$exe->wf, $chosen, true)))
		    continue;
		$more = self::turn($wf, (string)$node['wfid'], (string)$exe->wf, (int)($cfg['every'] ?? 0));
		if ($more === null)
		    continue;
		$variable = \util\Validator::isIdentifier((string)($cfg['variable'] ?? '')) ? (string)$cfg['variable'] : 'failure';
		$run = \models\wf\WfExecution::startFor($live, 'failure', [ 'failed' => (string)$exe->_id, 'vars' => [ $variable => self::valueOf($exe, $failed, $more) ] ], $node['wfid']);
		$run->log($node['wfid'], "{$failed->name} failed: execution {$exe->_id}");
		$run->queue();
	    } catch (\Throwable $e) {
		\models\Job::reportError("Workflow failed trigger of workflow {$wf->_id}", $e);
	    }
	}
    }

    //whether run $exe was started by this trigger, or by a run that was (Run a workflow, an AI step's tool: input.caller), at any depth
    private static function fromAlert($exe) {
	for ($i = 0; $exe && $i <= NodeAppWorkflow::MAX_DEPTH; $i++) {
	    if ((string)$exe->trigger === 'failure')
		return true;
	    $caller = (string)($exe->input['caller']['execution'] ?? '');
	    $exe = \util\Validator::rule('oid', $caller) ? \V::app()->om->findOne('WfExecution', [ '_id' => $caller, 'aid' => $exe->aid ], [ 'projection' => [ '_id' => 1, 'aid' => 1, 'trigger' => 1, 'input' => 1 ] ]) : null;
	}
	return false;
    }

    //whether step $node of $wf may start for a failure of workflow $failed (Start: at most once in $every s): the failures not told since the last start, null: not now (counted).
    //Kept in models\TriggerState, taken by one process only
    private static function turn($wf, $node, $failed, $every) {
	if ($every <= 0)
	    return 0;
	$om = \V::app()->om;
	$key = [ 'wf' => $wf->_id, 'node' => $node ];
	$at = "data.failed.{$failed}.at";
	$more = "data.failed.{$failed}.more";
	try {
	    $om->findOneAndUpdate('TriggerState', $key, [ '$setOnInsert' => [ 'aid' => $wf->aid, 'project' => $wf->project, 'data' => (object)[], 'locked_until' => null, 'created_at' => new \MongoDB\BSON\UTCDateTime() ] ],
		[ 'upsert' => true, 'projection' => [ '_id' => 1 ] ]);
	} catch (\MongoDB\Driver\Exception\ServerException $e) {
	    if ($e->getCode() != 11000)
		throw $e;
	}
	$before = $om->findOneAndUpdate('TriggerState', $key + [ '$or' => [ [ $at => [ '$lte' => time() - $every ] ], [ $at => null ] ] ], [ '$set' => [ $at => time(), $more => 0 ] ],
	    [ 'arrays' => true, 'returnDocument' => 'before', 'projection' => [ 'data' => 1 ] ]);
	if (!$before) {
	    $om->updateOne('TriggerState', $key, [ '$inc' => [ $more => 1 ] ]);
	    return null;
	}
	return (int)($before['data']['failed'][$failed]['more'] ?? 0);
    }

    //Run in the designer: the project's last failed run of a published workflow
    public static function startNow($wf, array $node) {
	$om = \V::app()->om;
	$chosen = array_filter(array_map('strval', (array)($node['config']['workflows'] ?? [])));
	$last = $om->findOne('WfExecution', [ 'aid' => $wf->aid, 'project' => $wf->project, 'state' => 'error', 'version' => [ '$ne' => null ], 'test_run' => null, 'trigger' => [ '$ne' => 'failure' ],
	    'wf' => $chosen ? [ '$in' => array_map(fn($id) => $om->to_oid($id), array_values($chosen)) ] : [ '$ne' => $wf->_id ] ], [ 'sort' => [ '_id' => -1 ] ]);
	$failed = $last ? $om->findOne('Workflow', [ '_id' => $last->wf, 'aid' => $wf->aid ], [ 'projection' => [ 'nodes' => 0 ] ]) : null;
	if (!$failed)
	    return [ 'executions' => [], 'message' => \V::t('No published workflow of this project has failed yet: nothing to start with') ];
	$name = \util\Validator::isIdentifier((string)($node['config']['variable'] ?? '')) ? (string)$node['config']['variable'] : 'failure';
	$exe = \models\wf\WfExecution::startFor($wf, 'manual', [ 'user' => (string)\V::app()->user->_id, 'vars' => [ $name => self::valueOf($last, $failed) ] ], (string)$node['wfid']);
	$exe->save();
	return [ 'executions' => [ $exe ], 'message' => null ];
    }
}
