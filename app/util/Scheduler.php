<?php

/*
    the daemon's scheduling of workflows (hooked on daemon:tick in sys\Boot; the work runs as jobs, models\Job):
	tick($ts)        master, each minute: the published workflows whose trigger is a scheduled step (Workflow.live_trigger; scheduledTypes: the step types with
	                 `scheduled`, e.g. Schedule, the polling triggers) and matches the minute (the step class's matches: models\wf\WfSchedule::matches unless it overrides it, app.timezone) get a job run(), once per minute;
	                 a step that starts one execution ($scheduledOne: Schedule) gets its id named in the job (`exe`): it runs in that job
	wake($ts)        master: the sleeping executions whose wake_at has come (any trigger, drafts too) get a job resume()
	run($data)       worker: the scheduled step's work (its class's runScheduled, with the named execution id), on the workflow's published version
	resume($data)    worker: a sleeping execution continued
	start($data)     worker: an execution started by a web request (WfExecution::queue)
    A job whose workflow, step or execution changed meanwhile (deleted, unpublished, resumed, cancelled) is skipped. Suspended accounts get no jobs (a run() queued before is skipped).
*/

namespace util;

class Scheduler {

    //daemon:tick handler (master process): $ts is the tick time; the jobs queued
    public static function tick($ts) {
	$tz = new \DateTimeZone(\V::app()->config('app.timezone') ?: date_default_timezone_get());
	$utc = $ts instanceof \MongoDB\BSON\UTCDateTime ? $ts->toDateTime() : new \DateTimeImmutable();
	//the minute being ticked, local time (seconds dropped)
	$t = \DateTimeImmutable::createFromInterface($utc)->setTimezone($tz);
	$t = $t->setTime((int)$t->format('G'), (int)$t->format('i'), 0);
	$minuteKey = $t->format('YmdHi');

	$types = self::scheduledTypes();
	if (empty($types))
	    return 0;

	//CLD: 2026-12-01T12:00:00Z: only the workflows whose published trigger is scheduled (Workflow.live_trigger), and only their versions' steps
	$queued = 0;
	$wfs = [];
	foreach(\V::app()->om->find('Workflow', [ 'status' => \models\Workflow::PUBLISHED, 'version' => [ '$ne' => null ], 'live_trigger.fqname' => [ '$in' => array_keys($types) ] ],
	    [ 'projection' => [ 'aid' => 1, 'project' => 1, 'name' => 1, 'version' => 1, 'live_trigger' => 1 ] ]) as $w)
	    $wfs[] = [ '_id' => $w->_id, 'aid' => $w->aid, 'project' => $w->project, 'name' => $w->name, 'version' => $w->version, 'trigger' => $w->live_trigger ];
	$versionNodes = [];
	if ($wfs) {
	    foreach(\V::app()->om->find('WfVersion', [ '_id' => [ '$in' => array_column($wfs, 'version') ] ], [ 'projection' => [ 'nodes' => 1 ] ]) as $v)
		$versionNodes[(string)$v->_id] = is_array($v->nodes) ? $v->nodes : [];
	}
	foreach($wfs as $wf) {
	    //not for a suspended account
	    if (\models\Account::isSuspended($wf['aid'] ?? null))
		continue;
	    $node = null;
	    foreach($versionNodes[(string)$wf['version']] ?? [] as $n)
		if (($n['wfid'] ?? null) === $wf['trigger']['wfid'])
		    $node = $n;
	    if ($node === null)
		continue;
	    $cfg = is_array($node['config'] ?? null) ? $node['config'] : [];
	    //CLD: 2026-12-05T12:00:00+02:00: the step's class decides (matches(): WfNode's default is WfSchedule's; never when it does not poll, e.g. Slack receiving events)
	    if (!$types[$node['fqname']]::matches($cfg, $t))
		continue;

	    $data = [
		'wf' => (string)$wf['_id'],
		'node' => (string)$node['wfid'],
		'at' => $t->format(DATE_ATOM),
	    ];
	    //CLD: 2026-12-01T12:00:00Z: one execution, named here: the job runs it, a crash of its worker ends it (DaemonCommand::executionsOf reads `exe`)
	    if ($types[$node['fqname']]::$scheduledOne)
		$data['exe'] = (string)new \MongoDB\BSON\ObjectId();
	    $id = \models\Job::submit('\util\Scheduler::run', $data, [
		'aid' => $wf['aid'] ?? null,
		'project' => $wf['project'] ?? null,
		'key' => 'schedule:' . $wf['_id'] . ':' . $node['wfid'] . ':' . $minuteKey,
		'delete_on_done' => true,
		'notify' => false,
	    ]);
	    if ($id !== null) {
		$queued++;
		\V::app()->log->info("Scheduler: {$t->format('Y-m-d H:i')}: workflow `" . ($wf['name'] ?? '') . "` ({$wf['_id']}), step {$node['wfid']} ({$node['fqname']})");
	    }
	}
	return $queued;
    }

    //daemon:tick handler (master process): queue the sleeping executions whose wake_at has come (any trigger, drafts too)
    public static function wake($ts) {
	$now = $ts instanceof \MongoDB\BSON\UTCDateTime ? $ts : new \MongoDB\BSON\UTCDateTime();

	$queued = 0;
	foreach(\V::app()->om->find('WfExecution', [ 'state' => 'sleep', 'wake_at' => [ '$lte' => $now ] ], [ 'projection' => [ 'aid' => 1, 'project' => 1, 'wake_at' => 1 ] ]) as $exe) {
	    //a suspended account's executions keep sleeping (woken after it is reactivated)
	    if (\models\Account::isSuspended($exe->aid))
		continue;
	    $id = \models\Job::submit('\util\Scheduler::resume', [
		'exe' => (string)$exe->_id,
	    ], [
		'aid' => $exe->aid,
		'project' => $exe->project,
		'key' => 'wake:' . $exe->_id . ':' . (string)$exe->wake_at,
		'delete_on_done' => true,
		'notify' => false,
	    ]);
	    if ($id !== null) {
		$queued++;
		\V::app()->log->info("Scheduler: wake execution {$exe->_id}");
	    }
	}
	return $queued;
    }

    //Job handler (worker): continue a sleeping execution; skipped when it is no longer sleeping (resumed or cancelled meanwhile)
    public static function resume($data) {
	$exe = \V::app()->om->findOne('WfExecution', [ '_id' => \V::app()->om->to_oid($data->exe ?? null), 'aid' => $data->aid ?? null ]);
	if (empty($exe) || $exe->state != 'sleep') {
	    \V::app()->log->info('Scheduler: execution ' . ($data->exe ?? '?') . ' is no longer sleeping, skipped');
	    return;
	}
	$exe->run();
    }

    //Job handler (worker): run an execution started by a web request (WfExecution::queue); skipped when it can no longer run (cancelled meanwhile)
    public static function start($data) {
	$exe = \V::app()->om->findOne('WfExecution', [ '_id' => \V::app()->om->to_oid($data->exe ?? null), 'aid' => $data->aid ?? null ]);
	if (empty($exe) || !$exe->canRun()) {
	    \V::app()->log->info('Scheduler: execution ' . ($data->exe ?? '?') . ' can no longer run, skipped');
	    return;
	}
	$exe->run();
    }

    //scheduled step types: [ fqname => class ]
    public static function scheduledTypes() {
	$types = [];
	foreach(\models\wf\WfNode::getAll() as $fqname => $def) {
	    if (!empty($def['scheduled']))
		$types[$fqname] = \V::app()->om->getObjectClass($def['objectName']);
	}
	return $types;
    }

    //Job handler (worker): the scheduled step's work, done by the step's class (runScheduled) on the published version; the step must still be its trigger,
    //of a scheduled type
    public static function run($data) {
	$wf = \V::app()->om->findOne('Workflow', [ '_id' => \V::app()->om->to_oid($data->wf ?? null), 'aid' => $data->aid ?? null ]);
	//deleted after the job was queued: skipped
	if (empty($wf)) {
	    \V::app()->log->info('Scheduler: workflow ' . ($data->wf ?? '?') . ' no longer exists, skipped');
	    return;
	}
	$wf = $wf->liveCopy();
	if (empty($wf)) {
	    \V::app()->log->info("Scheduler: workflow {$data->wf} is not published, skipped");
	    return;
	}

	$types = self::scheduledTypes();
	$node = null;
	if (($wf->trigger['wfid'] ?? null) === ($data->node ?? null) && isset($types[$wf->trigger['fqname']])) {
	    foreach(is_array($wf->nodes) ? $wf->nodes : [] as $n)
		if (($n['wfid'] ?? null) === $data->node)
		    $node = $n;
	}
	if (empty($node)) {
	    \V::app()->log->info("Scheduler: workflow {$wf->_id}: step {$data->node} is no longer a scheduled step, skipped");
	    return;
	}

	//CLD: 2026-12-05T12:00:00+02:00: a job queued before its account was suspended (tick skips them from then on), or by a vendor's notification (the Microsoft plugin's triggers/entra.php)
	if (\models\Account::isSuspended($wf->aid)) {
	    \V::app()->log->info("Scheduler: workflow {$wf->_id}: the account is suspended, skipped");
	    return;
	}

	$class = $types[$node['fqname']];
	if ($class::$scheduledOne)
	    $class::runScheduled($wf, $node, (string)($data->at ?? ''), $data->exe ?? null);
	else
	    $class::runScheduled($wf, $node, (string)($data->at ?? ''));
    }
}
