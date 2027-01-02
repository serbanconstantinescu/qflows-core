<?php

namespace models\wf;

/*
    CLD: 2026-12-13T18:00:00Z: a run of a workflow: tokens on the steps, moved one pass at a time (advance: each step's receive()/execute(), see WfNode; the output ports
    followed per connection), Merge joins, Loop passes, Wait sleeps; its variables (WfExecutionValue) and log lines (WfExecutionMessage) are records of their own
*/

class WfExecution extends \sys\BaseModel {
    protected static $collection = 'executions';

    public static $indexes = [
	[ [ 'wf' => 1, '_id' => -1 ], [] ],
	[ [ 'state' => 1, 'wake_at' => 1 ], [] ],
	//the workflows a run started and waits for (Run a workflow; kill cancels them)
	[ [ 'input.caller.execution' => 1 ], [ 'sparse' => true ] ],
	//the runs of the conversations with agents, past the retention (models\agent\AgentConversation::prune)
	[ [ 'aid' => 1, 'input.conversation' => 1, 'end_at' => 1 ], [ 'sparse' => true ] ],
    ];


    //node executions allowed per run() call: \data\Constants::RUN_MAX_STEPS
    //CLD: 2026-12-12T12:00:00Z: a running execution is saved after each pass (run()): its progress shows (the step about to run), a restart repeats at most the pass that was
    //running. A pass that took SAVE_SLOW s or more (a call to a server, a file) is saved at once; quicker ones at most SAVE_RATE times a second (a loop of quick steps: a restart
    //may repeat those since the last save)
    const SAVE_SLOW = 0.02;
    const SAVE_RATE = 5;
    //a web request waiting for the result of a queued execution (waitFor): at most WAIT_RESULT s, checked every WAIT_POLL ms
    const WAIT_RESULT = 30;
    const WAIT_POLL = 250;

    //CLD: 2026-12-26T12:00:00+02:00: a step's next try (Retry on failure) due within this many seconds is waited for in the worker; a later one sleeps, as a Wait (the daemon wakes the sleeping ones once a minute)
    const RETRY_WAIT = 30;

    //CLD: 2026-12-12T12:00:00Z: the log's last lines shown (the Executions panel, get_execution); all are kept (WfExecutionMessage)
    const MAX_LOG = 500;
    //CLD: 2026-12-12T12:00:00Z: a variable larger than this (bytes, as BSON) fails the run (save(): the value replaced by a note); its record holds it (a document is at most 16 MB)
    const VALUE_MAX = 15728640;

    //runtime objects, keyed by wfid
    public $__nodes = [];
    public $__edges = [];
    //a test case running (util\agent\EvalContext; test_run says it is one): never saved
    public $__test = null;

    //CLD: 2026-12-12T12:00:00Z: what was saved, to write only what changed (=== : immediate for an array not written since): the variables (`v:<name>` => value, their
    //records) and the steps (`n:<wfid>` => the step's data); the steps saved by the save going on (taken as saved once the document is written); whether the variables
    //are read yet (loadValues); a variable larger than VALUE_MAX met by the save going on: [ name, bytes ] (save())
    private $saved = [];
    private $savingSteps = null;
    private $varsPending = false;
    private $tooLarge = null;
    //CLD: 2026-12-12T12:00:00Z: the log's lines made by this object (log()), in order (WfExecutionMessage::line); how many of them are written
    public $logged = [];
    private $logSaved = 0;

    //node executions in the current run()
    private $steps = 0;
    //step executions in the current pass of each active loop (loop wfid => count; reset when a pass starts)
    private $passSteps = [];

    public function _init() {
	parent::_init();

	//the step classes only (WfNode::nodeClasses; WfNode::getAll() builds every step's definition and config form: ~2 s for the Overview's executions)
	$nodeClasses = \models\wf\WfNode::nodeClasses();

	if (!is_array($this->tokens))
	    $this->tokens = [];
	if (!is_array($this->nodes))
	    $this->nodes = [];
	if (!is_array($this->variables))
	    $this->variables = [];

	//build nodes and edges; the designer saves a list or a map, the key is always the element's wfid
	foreach($this->nodes as $data) {
	    $wfid = $data['wfid'] ?? null;
	    if (empty($wfid))
		continue;

	    if (!empty($data['isNode'])) {
		$objectName = $nodeClasses[$data['fqname'] ?? ''] ?? null;
		if (empty($objectName))
		    continue; //unknown node type: it will never receive a token (and fails the run if it does)
		$this->__nodes[$wfid] = \V::app()->om->create($objectName, $data);
	    } elseif (!empty($data['isEdge'])) {
		$this->__edges[$wfid] = \V::app()->om->create('WfEdge', $data);
	    }
	}
    }

    //an execution of workflow $wf, ready to run (not saved): $trigger (manual, webhook, ...) and $input (what started it, e.g. the webhook request; top-level simple
    //values of $input['vars'] become the first variables); $startNode: wfid of the trigger step that started it; only that step gets a token (default: all trigger steps)
    //CLD: 2026-12-01T12:00:00Z: $id: the execution's id when it was named beforehand (a scheduled run: util\Scheduler::tick), null = a new one
    public static function startFor($wf, $trigger = 'manual', $input = null, $startNode = null, $id = null) {
	$data = [
	    'aid' => $wf->aid,
	    'project' => $wf->project,
	    'wf' => $wf->_id,
	    'nodes' => is_array($wf->nodes) ? array_values($wf->nodes) : [],
	    'trigger' => $trigger,
	    'input' => $input,
	    //the published version it runs (a Workflow::forVersion copy), null = the draft (designer Run, sys::run)
	    'version' => $wf->runVersion ? (int)$wf->runVersion->number : null,
	];
	//CLD: 2026-12-05T12:00:00+02:00: it starts at $startNode, by default at the trigger of $wf (Workflow.trigger, set when saved: a forVersion copy's is its version's)
	$startNode ??= $wf->trigger['wfid'] ?? null;
	if ($startNode !== null)
	    $data['tokens'] = [ [ 'node' => (string)$startNode, 'edge' => null ] ];
	if ($id !== null)
	    $data['_id'] = \V::app()->om->to_oid($id);
	$exe = \V::app()->om->create('WfExecution', $data);
	foreach((is_array($input['vars'] ?? null) ? $input['vars'] : []) as $name => $value)
	    $exe->setVariable($name, $value);
	return $exe;
    }

    //every way of deleting an execution comes here; the data of other features (e.g. its AI steps' traces) goes in execution:before-delete
    //the traces through the hook (sys\Boot), as workflow:before-delete: the execution does not call the agent models
    public function beforeDelete() {
	parent::beforeDelete();
	\V::app()->hooks->applyHook('execution:before-delete', [ $this ]);
	//CLD: 2026-12-12T12:00:00Z: its variables' records and its log's lines (by `execution`, not from the fields read: a find may have projected them out, e.g. Workflow::beforeDelete)
	WfExecutionValue::removeFor($this->_id);
	WfExecutionMessage::removeFor($this->_id);
    }

    //CLD: 2026-12-12T12:00:00Z: the variables are records of their own (WfExecutionValue), read when used (getVariable, setVariable, expressionVariables, `variables`); the
    //steps are in the document. What was read is kept as saved
    public function afterFind() {
	parent::afterFind();
	if (empty($this->_data['_id']))
	    return;
	$this->varsPending = true;
	//a step's data can depend on the execution (as in beforeSave; a connection has none)
	foreach($this->__nodes as $wfid => $node) {
	    $node->exec = $this;
	    $this->saved['n:' . $wfid] = $node->data();
	}
	foreach($this->__edges as $wfid => $edge)
	    $this->saved['n:' . $wfid] = $edge->data();
    }

    //the variables, when not read yet (their records: one query)
    public function loadValues() {
	if (!$this->varsPending)
	    return;
	$this->varsPending = false;
	$vars = [];
	foreach(WfExecutionValue::records($this->_id) as [ $key, $v ]) {
	    $vars[substr($key, 2)] = $v;
	    $this->saved[$key] = $v;
	}
	//the empty ones _init set are not changes (a save would write them over the records)
	unset($this->_updated['variables']);
	$this->loadValue('variables', $vars);
    }

    //the variables are read when used (loadValues), also before they are set
    public function &__get($name) {
	if ($name === 'variables')
	    $this->loadValues();
	return parent::__get($name);
    }

    public function __set($name, $value = null) {
	if ($name === 'variables')
	    $this->loadValues();
	parent::__set($name, $value);
    }

    //CLD: 2026-12-12T12:00:00Z: the document written: the variables that changed as their records, whole (written first, one bulk write; a removed variable's record deleted),
    //not in the document; the steps that changed, each as nodes.<wfid> (an execution saved before; else, or a wfid not usable in a path, the whole map), taken as saved
    //once the document is written (saveStored). The bulk write failed or a variable is larger than VALUE_MAX: \ErrorException, nothing taken as saved
    public function storageDocument(array $doc) {
	$doc = parent::storageDocument($doc);
	$records = $savedVars = $removed = [];
	$this->savingSteps = null;

	$vars = array_key_exists('variables', $doc) && !$this->varsPending ? (is_array($doc['variables']) ? $doc['variables'] : []) : null;
	unset($doc['variables']);
	foreach($vars ?? [] as $name => $v) {
	    $key = 'v:' . $name;
	    if (array_key_exists($key, $this->saved) && $this->saved[$key] === $v)
		continue;
	    //measured as BSON (an array; a string by its length), that BSON written
	    $bson = is_array($v) ? \MongoDB\BSON\Document::fromPHP([ 'v' => $v ]) : null;
	    $bytes = $bson ? strlen((string)$bson) : (is_string($v) ? strlen($v) : 0);
	    if ($bytes > self::VALUE_MAX) {
		$this->tooLarge = [ (string)$name, $bytes ];
		throw new \ErrorException('a variable larger than ' . self::VALUE_MAX . ' bytes');
	    }
	    $records[] = [ 'replaceOne' => [ [ 'execution' => $this->_id, 'key' => $key ], [ 'execution' => $this->_id, 'aid' => $this->aid, 'key' => $key,
		'v' => $bson ? $bson->get('v') : $v ], [ 'upsert' => true ] ] ];
	    $savedVars[$key] = $v;
	}
	foreach($vars === null ? [] : array_keys($this->saved) as $key) {
	    if ($key[0] === 'v' && !array_key_exists(substr($key, 2), $vars)) {
		$records[] = [ 'deleteOne' => [ [ 'execution' => $this->_id, 'key' => $key ] ] ];
		$removed[] = $key;
	    }
	}

	if (array_key_exists('nodes', $doc) && is_array($doc['nodes'])) {
	    $changed = $saving = [];
	    foreach($doc['nodes'] as $wfid => $n) {
		if (!array_key_exists('n:' . $wfid, $this->saved) || $this->saved['n:' . $wfid] !== $n)
		    $changed[$wfid] = $saving['n:' . $wfid] = $n;
	    }
	    //by path unless a step saved before is gone (the whole map then)
	    $gone = array_filter(array_keys($this->saved), fn($k) => $k[0] === 'n' && !array_key_exists(substr($k, 2), $doc['nodes']));
	    $paths = $this->exists() && !$gone && !array_filter(array_keys($changed), fn($w) => !preg_match('/^[^.$][^.]*$/', (string)$w));
	    if ($paths) {
		unset($doc['nodes']);
		foreach($changed as $wfid => $n)
		    $doc['nodes.' . $wfid] = $n;
	    }
	    $this->savingSteps = $saving;
	}

	if ($records)
	    WfExecutionValue::bulk($records);
	$this->saved = array_merge(array_diff_key($this->saved, array_flip($removed)), $savedVars);
	return $doc;
    }

    //a new execution (not saved) of workflow $wf's draft with the inputs of this finished one: the same trigger, input and first variables, so a change of the steps (e.g. a prompt)
    //can be compared. Not the raw message of an Email trigger (the end of a run removes it, this run must not take the original's) and not a wait on the workflow that called it (it must not resume
    //that one again). \ErrorException when it has not finished, or the trigger is another one now: the inputs would not fit
    public function again($wf) {
	if ($this->canRun())
	    throw new \ErrorException('the execution has not finished');
	//run again outside a test, its tools and steps would really act
	if (!empty($this->test_run))
	    throw new \ErrorException('this execution is a test: run the tests again');
	if (!empty($this->only_step))
	    throw new \ErrorException('only one step was run: run that step again');
	$trigger = \models\Workflow::triggerOf($this->nodes);
	$now = $wf->trigger;
	if (empty($now) || ($now['fqname'] ?? '') !== ($trigger['fqname'] ?? ''))
	    throw new \ErrorException('the workflow\'s trigger is not the one this execution started from: its inputs would not fit');
	$input = is_array($this->input) ? $this->input : [];
	unset($input['raw_file']);
	if (isset($input['caller']) && is_array($input['caller']))
	    $input['caller']['wait'] = false;
	$exe = self::startFor($wf, (string)$this->trigger, $input, (string)$now['wfid']);
	$exe->rerun_of = (string)$this->_id;
	return $exe;
    }

    // ------------------------------------------------------------------------------------
    //CLD: 2026-12-26T12:00:00+02:00: a failed run continued, and one step alone. The tokens of a failed run are what was left to do (advance): the step that failed first, the steps beside it not
    //run yet, those the finished ones led to; so nothing that finished runs twice

    //why this run cannot be continued from where it failed; null: it can
    public function continueProblem() {
	if ($this->state !== 'error')
	    return 'only a run that failed can be continued';
	if (!empty($this->test_run))
	    return 'this execution is a test: run the tests again';
	if (!empty($this->only_step))
	    return 'only one step was run: run it again';
	if (!empty($this->value_lost))
	    return 'a variable was too large to keep: run it again from the start';
	if (!$this->tokens && !array_filter($this->__nodes, fn($n) => !empty($n->active)))
	    return 'it is not known where it stopped: run it again from the start';
	return null;
    }

    //its workflow $wf as it is now: for a run of a published version, the version published since; else the draft
    public function stepsNow($wf) {
	$active = is_numeric($this->version) && $wf->status === \models\Workflow::PUBLISHED ? $wf->publishedVersion() : null;
	return $active && (int)$active->number !== (int)$this->version ? $wf->forVersion($active) : $wf;
    }

    //why this run cannot be continued with the steps of $wf (a draft, or a forVersion copy): a step it goes on at is gone, of another type or in another loop; null: it can
    public function continueProblemOn($wf) {
	$now = [];
	foreach((is_array($wf->nodes) ? $wf->nodes : []) as $n)
	    if (!empty($n['isNode']))
		$now[(string)($n['wfid'] ?? '')] = $n;
	$at = array_map(fn($t) => (string)($t['node'] ?? ''), $this->tokens);
	foreach($this->__nodes as $wfid => $n)
	    if (!empty($n->active))
		$at[] = (string)$wfid;
	foreach(array_unique($at) as $wfid) {
	    $was = $this->__nodes[$wfid] ?? null;
	    $title = '`' . (string)($was->title ?? $wfid) . '`';
	    if (!isset($now[$wfid]))
		return "the step {$title} is no longer in the workflow";
	    if (!$was || (string)$was->fqname !== (string)($now[$wfid]['fqname'] ?? '') || (string)$was->parentId !== (string)($now[$wfid]['parentId'] ?? ''))
		return "the step {$title} is not the same one now";
	}
	return null;
    }

    //a new execution (saved, not queued) that goes on where this failed one stopped, with its variables: the steps it had, or those of $wf (a draft, or a forVersion copy).
    //What this one still held (open tasks, an AI step's saved conversation, a workflow it waits for) goes to the new one. \ErrorException when it cannot be continued
    public function continued($wf = null) {
	$problem = $this->continueProblem() ?? ($wf ? $this->continueProblemOn($wf) : null);
	if ($problem !== null)
	    throw new \ErrorException($problem);
	$this->loadValues();
	$id = new \MongoDB\BSON\ObjectId();

	//each step as this run left it; on other steps: their definition, this run's state (steps of the same type)
	$nodes = [];
	foreach($this->__nodes + $this->__edges as $wfid => $n)
	    $nodes[$wfid] = $n->data();
	if ($wf) {
	    $was = $nodes;
	    $nodes = [];
	    foreach((is_array($wf->nodes) ? $wf->nodes : []) as $n) {
		$old = $was[$n['wfid']] ?? [];
		if (!empty($n['isEdge']) || ($old['fqname'] ?? null) === ($n['fqname'] ?? null))
		    $n += array_diff_key($old, array_flip(!empty($n['isEdge']) ? [ 'fromNode', 'fromPort', 'toNode', 'toPort' ] : WfNode::DEFINITION));
		$nodes[$n['wfid']] = $n;
	    }
	}
	foreach($nodes as $wfid => &$n) {
	    if (empty($n['isNode']))
		continue;
	    //a Merge: the connections it waits for that are gone do not count
	    if (!empty($n['arrived']))
		$n['arrived'] = array_values(array_filter((array)$n['arrived'], fn($e) => isset($nodes[$e])));
	    //the failed step anew, its tries too; a loop doing its passes goes on with them
	    if (($n['state'] ?? '') === 'fail') {
		$n['state'] = !empty($n['active']) ? 'wait' : 'ready';
		unset($n['tries'], $n['retry_at'], $n['start_at'], $n['end_at']);
	    }
	    self::takeOver($n, (string)$this->_id, $id, $this->aid);
	}
	unset($n);

	$input = is_array($this->input) ? $this->input : [];
	if (isset($input['caller']) && is_array($input['caller']))
	    $input['caller']['wait'] = false;
	$exe = \V::app()->om->create('WfExecution', [
	    '_id' => $id,
	    'aid' => $this->aid,
	    'project' => $this->project,
	    'wf' => $this->wf,
	    'nodes' => array_values($nodes),
	    'trigger' => $this->trigger,
	    'input' => $input,
	    'version' => $wf ? ($wf->runVersion ? (int)$wf->runVersion->number : null) : $this->version,
	    'tokens' => array_map(fn($t) => [ 'node' => (string)$t['node'], 'edge' => isset($t['edge'], $nodes[$t['edge']]) ? $t['edge'] : null ], array_values($this->tokens)),
	    'retry_of' => (string)$this->_id,
	]);
	foreach($this->variables as $name => $value)
	    $exe->setVariable($name, $value);
	$exe->save();
	\V::app()->om->updateOne('WfExecution', [ '_id' => $this->_id, 'aid' => $this->aid ], [ '$set' => [ 'retried_by' => (string)$id ] ]);
	return $exe;
    }

    //what step $n (its data) of execution $from waits for, given to execution $to: a task (Human task, an AI step's approval) of that execution; one that another continued run took
    //is not waited for by two: the step starts anew. A workflow it runs reports to $to
    private static function takeOver(array &$n, $from, $to, $aid) {
	$task = (string)($n['task'] ?? $n['agentWait']['task'] ?? '');
	if ($task !== '' && \util\Validator::rule('oid', $task)) {
	    $taken = \V::app()->om->updateOne('WfTask', [ '_id' => $task, 'aid' => $aid, 'execution' => \V::app()->om->to_oid($from) ], [ '$set' => [ 'execution' => $to ] ]);
	    if (!$taken)
		unset($n['task'], $n['agentWait'], $n['resume_at']);
	    elseif (!empty($n['agentWait']['file']))
		\V::app()->om->updateOne('RunFile', [ '_id' => $n['agentWait']['file'], 'metadata.aid' => $aid, 'metadata.execution' => $from ], [ '$set' => [ 'metadata.execution' => (string)$to ] ]);
	}
	if (!empty($n['child']))
	    \V::app()->om->updateOne('WfExecution', [ '_id' => $n['child'], 'aid' => $aid, 'input.caller.execution' => $from ], [ '$set' => [ 'input.caller.execution' => (string)$to ] ]);
    }

    //a new execution (not saved) of step $wfid of $wf's draft alone, with the variables and input of the earlier run $from (null: none). A step inside a loop: at the first item of
    //the loop's list, when the variables give one
    public static function forStep($wf, $wfid, $from = null) {
	$input = $from && is_array($from->input) ? $from->input : [];
	unset($input['raw_file'], $input['vars'], $input['conversation']);
	if (isset($input['caller']) && is_array($input['caller']))
	    $input['caller']['wait'] = false;
	$exe = self::startFor($wf, 'step', $input, $wfid);
	$exe->only_step = (string)$wfid;
	foreach($from ? $from->variables : [] as $name => $value)
	    $exe->setVariable($name, $value);
	$loop = $exe->loopOf($wfid);
	if ($loop) {
	    try {
		$items = \util\Expression::render((string)$loop->cfg('list', ''), $exe->expressionVariables(), 'value');
	    } catch (\Exception $e) {
		$items = null;
	    }
	    if (is_array($items) && $items && array_is_list($items)) {
		$exe->setVariable((string)$loop->cfg('itemVariable', 'item'), $items[0]);
		$exe->setVariable((string)$loop->cfg('indexVariable', 'index'), 0);
	    }
	}
	return $exe;
    }

    public function beforeSave() {
	parent::beforeSave();
	//nodes and edges back into `nodes`, with their runtime state
	$nodes = [];
	foreach($this->__nodes as $wfid => $node) {
	    //CLD: 2026-11-22T00:00:00Z: a step's data can depend on the execution (models\node\NodeCoreLoop::data: without its list), also one saved without running
	    $node->exec = $this;
	    $nodes[$wfid] = $node->data();
	}
	foreach($this->__edges as $wfid => $edge)
	    $nodes[$wfid] = $edge->data();
	//CLD: 2026-11-30T12:00:00Z: changed when not === the saved steps (immediate for each step not written since), not through __set: its serialize of all the steps' data (a Loop's
	//results, large step fields) cost on every save
	if ($nodes !== ($this->_data['nodes'] ?? null) || $nodes !== ($this->_odata['nodes'] ?? null)) {
	    $this->_data['nodes'] = $nodes;
	    if ($this->_trackChanges)
		$this->_updated['nodes'] = $nodes;
	}
    }

    //CLD: 2026-12-12T12:00:00Z: the execution's document holds its state, tokens, input and steps (its variables are records: storageDocument); one still too large
    //to save (MongoDB: 16 MB at most: a huge input, many steps' settings) fails with the size, so that the failed state is saved (not a run left `run` with the daemon's error).
    //$options['filter']: what the document must match too (BaseModel::save; run(): not killed meanwhile), false when it does not. A variable larger than VALUE_MAX fails
    //the run, the value replaced by a note
    public function save($options = []) {
	$this->tooLarge = null;
	try {
	    return $this->saveStored($options);
	} catch (\ErrorException $e) {
	    if ($this->tooLarge === null && !preg_match('/too large|larger than|BSONObj size/i', $e->getMessage()))
		throw $e;
	}
	if ($this->tooLarge !== null) {
	    [ $name, $bytes ] = $this->tooLarge;
	    $size = number_format($bytes / 1048576, 1) . ' MB, at most ' . number_format(self::VALUE_MAX / 1048576) . ' MB';
	    $this->setVariable($name, '(removed: ' . $size . ')');
	    $this->value_lost = true;
	    $this->fail(null, 'the variable `' . $name . '` is too large (' . $size . ')');
	    return $this->save($options);
	}
	$size = preg_match('/(?:Document is|size:?) (\d+)/i', $e->getMessage(), $m) ? ' (' . number_format((int)$m[1] / 1048576, 1) . ' MB)' : '';
	$this->fail(null, 'the execution\'s data is too large to save' . $size . ': its input and steps are at most 16 MB');
	return $this->saveStored($options);
    }

    //a save (the log's new lines first); the project's open pages told
    private function saveStored($options) {
	//CLD: 2026-12-12T12:00:00Z: its id before the first save: its variables' records and its log's lines name their execution (`execution`)
	if (empty($this->_data['_id']))
	    $this->_data['_id'] = new \MongoDB\BSON\ObjectId();
	$writing = count($this->logged);
	WfExecutionMessage::insert(array_map(fn($l) => $l + [ 'execution' => $this->_id, 'aid' => $this->aid ], array_slice($this->logged, $this->logSaved)));
	$this->logSaved = $writing;
	$ok = parent::save($options);
	//CLD: 2026-12-12T12:00:00Z: the steps written: taken as saved (not written: the next save writes them again)
	if ($ok === true && $this->savingSteps)
	    $this->saved = array_merge($this->saved, $this->savingSteps);
	$this->savingSteps = null;
	//CLD: 2026-11-28T10:00:00Z: the project's open pages told (the designer's Executions panel and canvas: app.wfexecutions, at most once a LIVE_MIN ms; the Overview, not of a test);
	//with the events its steps held back (util\Daemon::push $every, e.g. a data table written in a loop)
	\util\Daemon::flush();
	if ($ok === true)
	    \util\Daemon::push('execution::changed', [ 'aid' => $this->aid, 'project' => $this->project ], [ 'wf' => (string)$this->wf, 'execution' => (string)$this->_id, 'state' => (string)$this->state, 'test' => !empty($this->test_run) ]);
	return $ok;
    }

    public function getSchema() {
	$fields = [
	    //workflow
	    [
		'key' => 'wf',
		'type' => 'object',
		'object' => 'Workflow',
		'label' => 'Workflow',
		'help' => false,
	    ],
	    //project (of the workflow)
	    [
		'key' => 'project',
		'type' => 'object',
		'object' => 'Project',
		'label' => 'Project',
		'help' => false,
	    ],
	    //nodes: snapshot of the workflow's nodes and edges, with their runtime state, keyed by wfid
	    [
		'key' => 'nodes',
		'type' => 'array',
		'label' => 'Nodes',
		'help' => false,
	    ],
	    //tokens: [ [ node => wfid, edge => wfid of the edge it came through | null ], ... ]
	    [
		'key' => 'tokens',
		'type' => 'array',
		'label' => 'Tokens',
		'help' => false,
	    ],
	    //how the execution was started: manual, webhook, ...
	    [
		'key' => 'trigger',
		'type' => 'text',
		'label' => 'Trigger',
		'help' => false,
		'default' => 'manual',
	    ],
	    //CLD: 2026-12-13T10:00:00Z: the log's lines made so far (log(): at most WfExecutionMessage::LINES_MAX kept)
	    [
		'key' => 'log_n',
		'type' => 'number',
		'label' => 'Log lines',
		'help' => false,
	    ],
	    //number of the published version it ran; empty: the draft
	    [
		'key' => 'version',
		'type' => 'number',
		'label' => 'Version',
		'help' => false,
	    ],
	    //what started it (e.g. the webhook request: method, query, body, ...)
	    [
		'key' => 'input',
		'type' => 'array',
		'label' => 'Input',
		'help' => false,
	    ],
	    //the execution whose inputs it ran again with (again())
	    [
		'key' => 'rerun_of',
		'type' => 'text',
		'label' => 'Run again of',
		'help' => false,
	    ],
	    //CLD: 2026-12-26T12:00:00+02:00: the failed execution it goes on from (continued()), and on that one the execution that did
	    [
		'key' => 'retry_of',
		'type' => 'text',
		'label' => 'Retry of',
		'help' => false,
	    ],
	    [
		'key' => 'retried_by',
		'type' => 'text',
		'label' => 'Retried by',
		'help' => false,
	    ],
	    //CLD: 2026-12-26T12:00:00+02:00: the step (wfid) that failed; the only step it runs (forStep); a variable was too large and is not kept: it cannot be continued
	    [
		'key' => 'failed_step',
		'type' => 'text',
		'label' => 'Failed step',
		'help' => false,
	    ],
	    [
		'key' => 'only_step',
		'type' => 'text',
		'label' => 'Only step',
		'help' => false,
	    ],
	    [
		'key' => 'value_lost',
		'type' => 'checkbox',
		'label' => 'Variable not kept',
		'help' => false,
	    ],
	    //the test run it belongs to (models\wf\WfTestRun): not listed with the workflow's executions
	    [
		'key' => 'test_run',
		'type' => 'text',
		'label' => 'Test run',
		'help' => false,
	    ],
	    //variables set by the nodes (Set), read by others (If)
	    [
		'key' => 'variables',
		'type' => 'array',
		'label' => 'Variables',
		'help' => false,
	    ],
	    //state
	    [
		'key' => 'state',
		'type' => 'select',
		'label' => 'State',
		'default' => 'new',
		'choices' => [
		    'new' => 'New',
		    'run' => 'Run',
		    'end' => 'Completed',
		    'cancel' => 'Cancel',
		    'error' => 'Error',
		    'sleep' => 'Sleep',
		]
	    ],
	    //error message when state = error
	    [
		'key' => 'error',
		'type' => 'text',
		'label' => 'Error',
		'help' => false,
	    ],
	    //when a sleeping execution should be resumed (earliest Wait)
	    [
		'key' => 'wake_at',
		'type' => 'datetime',
		'label' => 'Wake at',
	    ],
	    //start_at
	    [
		'key' => 'start_at',
		'type' => 'datetime',
		'label' => 'Start at',
	    ],
	    //end_at
	    [
		'key' => 'end_at',
		'type' => 'datetime',
		'label' => 'End at',
	    ],
	];
	return array_merge($fields, $this->getSystemSchema());
    }

    //---------------------------------------------------------------------------------------------------------------
    //variables and log (used by the nodes)

    //the names expressions see: the execution's variables and `vars` = the project variables (credentials of type Variable; loaded once per run, never saved with the
    //execution: a resumed run sees their current values)
    private $projectVars = null;

    //CLD: 2026-11-22T12:00:00Z: the variables are read and written here without the model's change check (BaseModel::__get / __set compare the whole array,
    //serialized: ~20-40 ms per call with a list of 13000 items, three calls per loop pass); a write marks them changed, the save writes them. Always an array once
    //read (_init, loadValues)
    //the project variables are credentials of type Variable (models\credential\CredentialVariable)
    public function expressionVariables() {
	$this->loadValues();
	if ($this->projectVars === null)
	    $this->projectVars = \models\credential\CredentialVariable::expressionValues($this->aid, $this->project);
	return array_merge($this->_data['variables'] ?? [], [ \models\credential\CredentialVariable::EXPRESSION_NAME => $this->projectVars ]);
    }

    public function getVariable($name, $default = null) {
	$this->loadValues();
	$vars = $this->_data['variables'] ?? [];
	return array_key_exists($name, $vars) ? $vars[$name] : $default;
    }

    public function setVariable($name, $value) {
	//CLD: 2026-12-12T12:00:00Z: the others read first (a save writes the variables it holds)
	$this->loadValues();
	$vars = $this->_data['variables'] ?? [];
	$vars[$name] = $value;
	$this->_data['variables'] = $vars;
	if ($this->_trackChanges)
	    $this->_updated['variables'] = $vars;
    }

    //CLD: 2026-12-13T10:00:00Z: a line of the log (WfExecutionMessage): kept in memory, written by the next save (saveStored); past LINES_MAX lines, one saying so,
    //then none
    public function log($nodeId, $message) {
	$n = (int)$this->log_n;
	if ($n > WfExecutionMessage::LINES_MAX)
	    return;
	$this->log_n = $n + 1;
	$this->logged[] = $n < WfExecutionMessage::LINES_MAX ? WfExecutionMessage::line($nodeId, $message)
	    : WfExecutionMessage::line(null, 'the log is full (' . number_format(WfExecutionMessage::LINES_MAX) . ' lines): the later lines are not kept');
    }

    //CLD: 2026-12-12T12:00:00Z: the log: the lines written (WfExecutionMessage) and those not written yet, in order: [ [ ts, node, message ], ... ]; $last: only the last
    //ones; $total: set to the count of all
    public function messages($last = null, &$total = null) {
	$saved = $this->exists() ? WfExecutionMessage::lines($this->_id, $last, $total) : [];
	$total = ($total ?? count($saved)) + count($this->logged) - $this->logSaved;
	foreach(array_slice($this->logged, $this->logSaved) as $l)
	    $saved[] = [ 'ts' => $l['ts'], 'node' => $l['node'], 'message' => $l['message'] ];
	return $last !== null ? array_slice($saved, -(int)$last) : $saved;
    }

    //---------------------------------------------------------------------------------------------------------------
    //running

    public function canRun() {
	return in_array($this->state, [ 'new', 'run', 'sleep' ]);
    }

    //run until the execution ends, fails, or only sleeping tokens are left; saves the execution. Runs in the daemon (or the console) only: the web requests queue
    //their executions (queue). The execution log: changes made while running are recorded there (ExecutionLog::$execution, also when a user clicked Run), with
    //execution.start (a new execution; saved first, so the entry has its id) and how the run stopped (end / error / sleep)
    public function run() {
	//CLD: 2026-12-12T12:00:00Z: the variables (their records), for the steps
	$this->loadValues();
	$outer = [ \models\ExecutionLog::$execution, \models\ExecutionLog::$step ];
	\models\ExecutionLog::$execution = $this;
	\models\ExecutionLog::$step = null;
	try {
	    //CLD: 2026-11-30T23:45:00Z: a sleeping one is running from now on in the database (in memory it stays `sleep` for its first pass: the steps read it): a crash of its
	    //worker ends it (DaemonCommand::reap_job), a daemon restart continues it (DaemonCommand::continueInterrupted), as any running one
	    if ($this->state == 'sleep' && $this->exists()) {
		if (\V::app()->om->updateOne('WfExecution', [ '_id' => $this->_id, 'aid' => $this->aid, 'state' => 'sleep' ], [ '$set' => [ 'state' => 'run' ] ]))
		    $this->_odata['state'] = 'run';
	    }

	    //CLD: 2026-12-13T18:00:00Z: a new one saved as running at once (the execution log's entry then has its id), then after each pass (SAVE_SLOW, SAVE_RATE)
	    if ($this->state == 'new') {
		$this->state = 'run';
		if (empty($this->start_at))
		    $this->start_at = new \MongoDB\BSON\UTCDateTime();
		$this->save();
		\models\ExecutionLog::record('execution.start', null, 'trigger: ' . $this->trigger . ($this->version ? ', v' . (int)$this->version : ', draft'));
	    } elseif ($this->state == 'sleep') {
		//CLD: 2026-11-12T12:00:00+02:00: a sleeping run continues: logged with the step it slept at (and the loop item) and how late it woke, so a run that sleeps as
		//planned (a resume after each sleep) can be told from one that is stuck (a sleep without a resume)
		\models\ExecutionLog::$step = $this->sleepingSteps();
		$due = $this->wake_at instanceof \MongoDB\BSON\UTCDateTime ? (int)floor((int)(string)$this->wake_at / 1000) : null;
		\models\ExecutionLog::record('execution.resume', null, $this->sleepingAt() . ($due !== null ? ', due ' . \util\Format::datetime($this->wake_at)
		    . (time() - $due > 0 ? ', ' . (time() - $due) . ' s late' : '') : ''));
		\models\ExecutionLog::$step = null;
	    }

	    //the times of the latest saves (SAVE_RATE)
	    $recent = [ microtime(true) ];

	    $this->steps = 0;
	    while ($this->canRun()) {
		$began = microtime(true);
		$progress = $this->advance();
		if (!$progress) {
		    //CLD: 2026-12-26T12:00:00+02:00: only a step's next try is waited for, and it is due soon
		    if ($this->state === 'sleep' && $this->waitForRetry())
			continue;
		    break;
		}
		if ($this->state != 'run')
		    continue;
		$now = microtime(true);
		$recent = array_values(array_filter($recent, fn($t) => $now - $t < 1));
		if ($now - $began < self::SAVE_SLOW && count($recent) >= self::SAVE_RATE)
		    continue;
		//killed meanwhile (kill(), another process): stops here, not saved over (would undo the kill)
		if (!$this->saveRunning())
		    return $this->state;
		$recent[] = microtime(true);
		//CLD: 2026-11-22T00:00:00Z: failed by save() (too large to save): no more steps
		if (!$this->canRun())
		    break;
	    }
	    //as above
	    if (!$this->saveRunning())
		return $this->state;

	    \models\ExecutionLog::$step = null;
	    switch($this->state) {
		case 'end':
		    \models\ExecutionLog::record('execution.end', null, $this->steps . ' steps');
		    //plugins act on a completed run (e.g. the Email inbound trigger deletes the raw message)
		    \V::app()->hooks->applyHook('execution:end', [ $this ]);
		    break;
		case 'error':
		    \models\ExecutionLog::record('execution.error', null, (string)$this->error);
		    break;
		case 'sleep':
		    //util\Format::datetime (the account's format; the daemon: app.format.datetime)
		    //CLD: 2026-11-12T12:00:00+02:00: with the step(s) sleeping and, inside a loop, the item (sleepingAt): which of the loop's sleeps this is
		    $wake = \util\Format::datetime($this->wake_at) ?: 'unknown';
		    \models\ExecutionLog::$step = $this->sleepingSteps();
		    \models\ExecutionLog::record('execution.sleep', null, $this->sleepingAt() . ', waiting until ' . $wake);
		    \models\ExecutionLog::$step = null;
		    break;
	    }
	    //ended or failed: the workflow waiting for it (Run a workflow) is resumed
	    if (in_array($this->state, [ 'end', 'error' ], true)) {
		$this->notifyCaller();
		//the hook of a run that stopped however it ended (models\agent\AgentConversation::afterRun)
		\V::app()->hooks->applyHook('execution:stopped', [ $this ]);
	    }
	} finally {
	    [ \models\ExecutionLog::$execution, \models\ExecutionLog::$step ] = $outer;
	}
	return $this->state;
    }

    //kill a running (or waiting) execution: `cancel` in the database (a targeted update: the process running it may save meanwhile; it stops at its next
    //pass, see saveRunning()), its daemon jobs removed (not run / queued again) and the worker running one stopped (util\Daemon::kill). $by: who killed it (the log). False when it no longer runs
    public function kill($by = null) {
	$message = 'killed' . ($by ? ' by ' . $by : '');
	if (!$this->markStopped('cancel', $message, [ 'new', 'run', 'sleep' ]))
	    return false;

	$query = [ 'job_data.exe' => (string)$this->_id, 'job_spec' => [ '$in' => [ '\\util\\Scheduler::start', '\\util\\Scheduler::resume' ] ], 'state' => [ '$in' => [ 'new', 'run' ] ] ];
	foreach(\V::app()->om->find('Job', $query, [ 'arrays' => true, 'projection' => [ '_id' => 1, 'state' => 1 ] ]) as $job) {
	    //removed first: the daemon does not queue it again when its worker is stopped
	    \V::app()->om->deleteOne('Job', [ '_id' => $job['_id'] ]);
	    if ($job['state'] === 'run')
		\util\Daemon::kill((string)$job['_id']);
	}

	//its open tasks (Human task, an AI step's approval) are cancelled; an AI step's saved conversation is removed
	//CLD: 2026-11-28T10:00:00Z: some cancelled: the open pages of the account told (My tasks, its badge, the Overview)
	if (\V::app()->om->updateMany('WfTask', [ 'aid' => $this->aid, 'execution' => $this->_id, 'state' => 'open' ], [ '$set' => [ 'state' => 'cancelled' ] ]) > 0)
	    \util\Daemon::push('tasks::changed', [ 'aid' => $this->aid ], [ 'project' => (string)$this->project ]);
	\models\node\NodeAppAi::dropSaved($this);
	//its traces end
	\models\agent\AgentTrace::stopOpen($this);

	//the workflows it waits for (Run a workflow) are cancelled too; the workflow waiting for it is resumed (its step: cancelled)
	foreach(\V::app()->om->find('WfExecution', [ 'aid' => $this->aid, 'input.caller.execution' => (string)$this->_id, 'input.caller.wait' => true,
	    'state' => [ '$in' => [ 'new', 'run', 'sleep' ] ] ]) as $child)
	    $child->kill('the calling workflow was cancelled');
	$this->notifyCaller();
	//as a run that stops by itself
	\V::app()->hooks->applyHook('execution:stopped', [ $this ]);
	return true;
    }

    //a workflow started by a Run a workflow step that waits for it has ended (end, error, cancel): the caller, when it is paused, is queued to
    //continue (its step reads the result). A caller still running (this workflow ran nested in it, or it is busy elsewhere) reads it itself
    public function notifyCaller() {
	$caller = is_array($this->input) ? ($this->input['caller'] ?? null) : null;
	if (!is_array($caller) || empty($caller['wait']) || empty($caller['execution']) || !\util\Validator::rule('oid', (string)$caller['execution']))
	    return;
	$parent = \V::app()->om->findOne('WfExecution', [ '_id' => $caller['execution'], 'aid' => $this->aid, 'state' => 'sleep' ]);
	if ($parent)
	    $parent->queue('the workflow it waits for has ended (execution ' . (string)$this->_id . ')');
    }

    //CLD: 2026-11-30T23:45:00Z: executions $ids, still new or running, end as error with $reason: their worker crashed (DaemonCommand::reap_job: the job's own) or they cannot
    //go on after a daemon restart (continueInterrupted), as a run that fails by itself (the workflow waiting for one is resumed, the execution:stopped hook); the workflows they
    //run nested and still running (input.caller.execution: Run a workflow, the AI steps' tools, in the same worker) end with them. Returns how many ended
    public static function endLost(array $ids, $reason) {
	if (!$ids)
	    return 0;
	$query = [ '_id' => [ '$in' => array_map(fn($id) => \V::app()->om->to_oid($id), array_values($ids)) ], 'state' => [ '$in' => [ 'new', 'run' ] ] ];
	$ended = 0;
	foreach(\V::app()->om->find('WfExecution', $query, [ 'projection' => [ '_id' => 1, 'aid' => 1, 'project' => 1, 'wf' => 1, 'trigger' => 1, 'input' => 1, 'version' => 1, 'state' => 1,
	    'rerun_of' => 1, 'test_run' => 1 ] ]) as $exe) {
	    if (!$exe->markStopped('error', (string)$reason, [ 'new', 'run' ]))
		continue;
	    $ended++;
	    \models\agent\AgentTrace::stopOpen($exe);
	    $exe->notifyCaller();
	    \V::app()->hooks->applyHook('execution:stopped', [ $exe ]);
	}
	//the nested ones (a level down at a time: their own nested ones next)
	$nested = array_map(fn($e) => (string)$e->_id, iterator_to_array(\V::app()->om->find('WfExecution', [ 'input.caller.execution' => [ '$in' => array_map('strval', array_values($ids)) ],
	    'state' => [ '$in' => [ 'new', 'run' ] ] ], [ 'projection' => [ '_id' => 1 ] ]), false));
	return $ended + self::endLost($nested, $reason);
    }

    //CLD: 2026-12-13T18:00:00Z: stopped from outside (kill: cancel; endLost: error) when still in one of the states $from in the database (a targeted update: the process
    //running it may save meanwhile; it stops at its next pass, see saveRunning()): ended with $message (its log's line: `error: ` before it for an error), the project's
    //open pages told (app.wfexecutions), the execution log's execution.<state> entry. False when it was no longer in $from
    private function markStopped($state, $message, array $from) {
	$n = \V::app()->om->updateOne('WfExecution', [ '_id' => $this->_id, 'aid' => $this->aid, 'state' => [ '$in' => $from ] ],
	    [ '$set' => [ 'state' => $state, 'error' => (string)$message, 'end_at' => new \MongoDB\BSON\UTCDateTime(), 'wake_at' => null ] ]);
	if (!$n)
	    return false;
	WfExecutionMessage::insert([ WfExecutionMessage::line(null, ($state === 'error' ? 'error: ' : '') . $message) + [ 'execution' => $this->_id, 'aid' => $this->aid ] ]);
	$this->state = $state;
	$this->error = (string)$message;
	\util\Daemon::push('execution::changed', [ 'aid' => $this->aid, 'project' => $this->project ], [ 'wf' => (string)$this->wf, 'execution' => (string)$this->_id, 'state' => $state, 'test' => !empty($this->test_run) ]);
	$outer = \models\ExecutionLog::$execution;
	\models\ExecutionLog::$execution = $this;
	\models\ExecutionLog::record('execution.' . $state, null, (string)$message);
	\models\ExecutionLog::$execution = $outer;
	return true;
    }

    //CLD: 2026-12-12T12:00:00Z: saved unless killed meanwhile (state `cancel` in the database: then also here, false), in the save's own write (BaseModel::save filter)
    private function saveRunning() {
	if ($this->save([ 'filter' => [ 'state' => [ '$ne' => 'cancel' ] ] ]) !== false)
	    return true;
	$this->state = 'cancel';
	return false;
    }

    //---------------------------------------------------------------------------------------------------------------
    //hand the run to the daemon (saved first): every execution started by a web request (designer Run, Webhook, Form, Human task, MCP run_workflow) is queued here;
    //Job::submit wakes the daemon (NEWJOB on its socket), so an idle worker starts it at once; $reason: the log message
    //CLD: 2026-11-25T10:00:00+02:00: logged only with a reason (a plain queue adds no "queued for the daemon" line to the execution log)
    public function queue($reason = null) {
	if ($reason !== null)
	    $this->log(null, $reason);
	$this->save();
	\models\Job::submit('\util\Scheduler::start', [ 'exe' => (string)$this->_id ], [
	    'aid' => $this->aid,
	    'project' => $this->project,
	    'delete_on_done' => true,
	]);
    }

    //wait (at most $seconds) for the daemon to run this queued execution until it stops (end, error, cancel, sleep); reloaded from the database.
    //Returns its state, or `queued` when it still runs (or waits for a worker) after $seconds. For the callers that answer with the result (Webhook "when finished", MCP run_workflow)
    public function waitFor($seconds) {
	$until = microtime(true) + $seconds;
	do {
	    usleep(self::WAIT_POLL * 1000);
	    $fresh = \V::app()->om->findOne('WfExecution', [ '_id' => $this->_id, 'aid' => $this->aid, 'state' => [ '$nin' => [ 'new', 'run' ] ] ]);
	    if ($fresh) {
		foreach([ 'state', 'error', 'variables', 'version', 'end_at' ] as $k)
		    $this->$k = $fresh->$k;
		return $this->state;
	    }
	} while (microtime(true) < $until);
	return 'queued';
    }

    //one pass over the current tokens (run(): a running execution, its variables read); true if any node completed (more work may follow)
    private function advance() {
	$pending = $this->tokens;
	$tokens = [];
	$progress = false;
	//loops whose pass was given up in this pass over the tokens (a step inside failed, the loop skips the item): their other tokens are dropped
	$aborted = [];

	foreach($pending as $at => $token) {
	    $nodeId = $token['node'] ?? null;
	    $node = $this->__nodes[$nodeId] ?? null;
	    //CLD: 2026-12-26T12:00:00+02:00: a failure leaves what is left to do as the tokens (continued())
	    $left = fn() => array_merge([ $token ], array_values(array_filter(array_slice($pending, $at + 1), fn($t) => !in_array((string)$this->loopOf($t['node'] ?? null)?->wfid, $aborted, true))), $tokens);
	    if (empty($node))
		return $this->fail($nodeId, 'node not found or of an unknown type', $left());
	    if ($aborted && in_array((string)$this->loopOf($nodeId)?->wfid, $aborted, true))
		continue;

	    //inside a loop: counted for its pass (not for the run)
	    $loop = $this->loopOf($nodeId);
	    if (!empty($loop->active)) {
		$this->passSteps[$loop->wfid] = ($this->passSteps[$loop->wfid] ?? 0) + 1;
		if ($this->passSteps[$loop->wfid] > \data\Constants::RUN_MAX_STEPS)
		    return $this->fail($nodeId, 'too many steps in one pass of the loop `' . ($loop->title ?? $loop->wfid) . '` (endless cycle?)', $left());
	    } elseif (++$this->steps > \data\Constants::RUN_MAX_STEPS) {
		return $this->fail($nodeId, 'too many steps (endless loop?)', $left());
	    }

	    $node->exec = $this;
	    //the step making changes now (execution log)
	    \models\ExecutionLog::$step = (string)($node->title ?? $nodeId);
	    //CLD: 2026-12-26T12:00:00+02:00: Retry on failure: its next try is not due yet; a step that would continue on its error output does so only after its last try
	    $retry = $this->retryOf($node);
	    if ($node->retry_at instanceof \MongoDB\BSON\UTCDateTime && (int)(string)$node->retry_at > (int)(microtime(true) * 1000)) {
		$tokens[] = $token;
		continue;
	    }
	    $more = $retry !== null && (int)$node->tries + 1 < $retry['tries'];
	    $config = $more && $node->cfg('onError') === 'output' ? $node->config : null;
	    try {
		if ($config !== null)
		    $node->config = array_merge($config, [ 'onError' => 'fail' ]);
		try {
		    $result = $this->standIn($node) ?? $node->receive($token['edge'] ?? null);
		} finally {
		    if ($config !== null)
			$node->config = $config;
		}
		if ($result !== WfNode::SLEEP && $node->tries !== null)
		    $node->tries = $node->retry_at = null;
	    } catch (\Throwable $e) {
		if ($more) {
		    $node->tries = (int)$node->tries + 1;
		    $node->retry_at = $retry['wait'] ? new \MongoDB\BSON\UTCDateTime((int)(microtime(true) * 1000) + $retry['wait'] * 1000) : null;
		    $node->state = 'sleep';
		    $this->log($nodeId, 'try ' . $node->tries . ' of ' . $retry['tries'] . ' failed: ' . $e->getMessage() . '; again ' . ($retry['wait'] ? 'in ' . $retry['wait'] . ' s' : 'now'));
		    $progress = $progress || !$retry['wait'];
		    $tokens[] = $token;
		    continue;
		}
		if ($node->tries !== null)
		    $node->tries = $node->retry_at = null;
		$node->state = 'fail';
		//inside a loop that skips failed items: the pass ends, the workflow goes on
		if (!empty($loop->active) && $loop->cfg('onError', 'stop') === 'skip') {
		    $this->abortPass($loop, (string)($node->title ?? $nodeId), $e->getMessage());
		    $aborted[] = (string)$loop->wfid;
		    $tokens = array_values(array_filter($tokens, fn($t) => (string)$this->loopOf($t['node'])?->wfid !== (string)$loop->wfid));
		    $progress = true;
		    continue;
		}
		return $this->fail($nodeId, $e->getMessage(), $left());
	    }

	    if ($result === WfNode::SLEEP) {
		$tokens[] = $token; //try again later
		continue;
	    }
	    if (!is_array($result))
		continue;           //taken, nothing continues (e.g. Merge waiting for other inputs)

	    $progress = true;
	    $tokens = array_merge($tokens, $this->tokensFrom($nodeId, $result));
	}

	//loops: a pass ends when nothing runs inside the loop any more; the next one starts, or the loop continues on its output
	$tokens = $this->stepLoops($tokens, $progress);
	if ($this->state === 'error') {
	    $this->tokens = $tokens;
	    return false;
	}

	//nothing else can arrive: release Merge nodes still waiting for inputs (e.g. If -> two branches -> Merge); those inside a loop were released when its pass ended
	if (empty($tokens) && ($tokens = $this->releaseMerges(null)))
	    $progress = true;

	$this->tokens = $tokens;

	if (empty($tokens)) {
	    $this->state = 'end';
	    $this->end_at = new \MongoDB\BSON\UTCDateTime();
	    $this->wake_at = null;
	    $this->log(null, 'completed');
	} elseif (!$progress) {
	    //only sleeping tokens left
	    $this->state = 'sleep';
	    $this->wake_at = $this->earliestWake();
	} else {
	    $this->state = 'run';
	}
	return $progress;
    }

    //the active loops whose pass is over (no token inside, after releasing the Merge steps waiting inside): next() starts the next pass (a token for the loop's start step)
    //or ends the loop (tokens on its output); a failing next() fails the execution
    //CLD: 2026-12-13T16:00:00Z: the loops with a token inside found once: the tokens added here are inside the loop stepped or on its output, at the top level (loopOf)
    private function stepLoops(array $tokens, &$progress) {
	$loops = array_filter($this->__nodes, fn($n) => !empty($n->active) && method_exists($n, 'next'));
	$busy = [];
	foreach($tokens as $t)
	    $busy[(string)$this->loopOf($t['node'])?->wfid] = true;
	foreach($loops as $id => $loop) {
	    $id = (string)$id;
	    if (isset($busy[$id]))
		continue;

	    //Merge steps waiting inside: nothing else arrives in this pass
	    if ($released = $this->releaseMerges($id)) {
		$tokens = array_merge($tokens, $released);
		$progress = true;
		continue;
	    }

	    $loop->exec = $this;
	    \models\ExecutionLog::$step = (string)($loop->title ?? $id);
	    $this->passSteps[$id] = 0;
	    try {
		$result = $loop->next();
		$start = $this->innerStart($id);
		//an empty loop: its passes do nothing
		while ($result === 'enter' && $start === null)
		    $result = $loop->next();
	    } catch (\Throwable $e) {
		//CLD: 2026-12-26T12:00:00+02:00: still active: a run continued from here calls next() again
		$loop->state = 'fail';
		$this->fail($id, $e->getMessage());
		return $tokens;
	    }
	    $progress = true;
	    if ($result === 'enter')
		$tokens[] = [ 'node' => $start, 'edge' => null ];
	    elseif (is_array($result))
		$tokens = array_merge($tokens, $this->tokensFrom($id, $result));
	}
	return $tokens;
    }

    //the start step of a loop's passes: the step inside it (not a note) without an incoming connection; null for an empty loop (validateFlow requires exactly one)
    private function innerStart($loopId) {
	foreach($this->__nodes as $wfid => $n) {
	    if ((string)($n->parentId ?? '') === (string)$loopId && !$n::$isNote && !$this->incomingEdges($wfid))
		return (string)$wfid;
	}
	return null;
    }

    //CLD: 2026-12-13T16:00:00Z: the Loop step $nodeId is in (its parent, when that is a Loop; active or not), null at the top level. Loops are never nested and connections
    //stay on their level (Workflow::validateFlow): a step's parent is its only loop, and the engine relies on both
    private function loopOf($nodeId) {
	$parent = $this->__nodes[(string)($this->__nodes[(string)$nodeId]->parentId ?? '')] ?? null;
	return $parent !== null && method_exists($parent, 'next') ? $parent : null;
    }

    //CLD: 2026-12-13T16:00:00Z: the Merge steps waiting at a level (inside loop $loopId; null: the top level) released, nothing else arriving there: the tokens they give
    private function releaseMerges($loopId) {
	$tokens = [];
	foreach($this->__nodes as $wfid => $n) {
	    if ($n->state == 'wait' && method_exists($n, 'release') && (string)$this->loopOf($wfid)?->wfid === (string)$loopId) {
		$n->exec = $this;
		$result = $n->release();
		if (is_array($result))
		    $tokens = array_merge($tokens, $this->tokensFrom($wfid, $result));
	    }
	}
	return $tokens;
    }

    //gives up the current pass of $loop: the failure listed by the loop, the steps inside reset (waiting Merge, sleeping Wait)
    private function abortPass($loop, $stepTitle, $message) {
	$loop->exec = $this;
	$loop->skip($stepTitle, $message);
	foreach($this->__nodes as $wfid => $n) {
	    if ((string)$this->loopOf($wfid)?->wfid !== (string)$loop->wfid)
		continue;
	    if (in_array($n->state, [ 'wait', 'sleep' ], true))
		$n->state = 'ready';
	    if (!empty($n->arrived))
		$n->arrived = [];
	    if (!empty($n->resume_at))
		$n->resume_at = null;
	    if ($n->tries !== null)
		$n->tries = $n->retry_at = null;
	}
    }

    //CLD: 2026-12-26T12:00:00+02:00: Retry on failure of step $node: [ tries (the first one too), wait: seconds between them ]; null: off, or a step without it. A test does not wait
    private function retryOf($node) {
	$retry = $node->retry;
	if (!is_array($retry) || !$node::canRetry())
	    return null;
	$tries = min(WfNode::RETRY_TRIES, (int)($retry['tries'] ?? 0));
	return $tries < 2 ? null : [ 'tries' => $tries, 'wait' => empty($this->test_run) ? max(0, min(WfNode::RETRY_WAIT, (int)($retry['wait'] ?? 0))) : 0 ];
    }

    //CLD: 2026-12-26T12:00:00+02:00: the output ports of a step that does not run: switched off (its first output, no variable), or with a pinned result in a run of the draft (its variables and
    //outputs; a trigger's only when Run started it: $input['pinned']); null: it runs. The step run alone (forStep) always runs
    private function standIn($node) {
	if ((string)$this->only_step === (string)$node->wfid)
	    return null;
	$ports = $node->outputPorts();
	if (!empty($node->disabled) && $node::canDisable()) {
	    $node->state = 'skip';
	    $node->runs = (int)$node->runs + 1;
	    $this->log($node->wfid, 'switched off: passed over');
	    return array_slice($ports, 0, 1);
	}
	$pinned = $node->pinned;
	if (!is_array($pinned) || is_numeric($this->version) || !empty($this->test_run) || !$node::canPin() || ($node::$type === 'trigger' && empty($this->input['pinned'])))
	    return null;
	foreach((array)($pinned['variables'] ?? []) as $name => $value)
	    if (\util\Validator::isIdentifier((string)$name))
		$this->setVariable((string)$name, $value);
	$node->start_at = $node->end_at = new \MongoDB\BSON\UTCDateTime();
	$node->state = 'done';
	$node->runs = (int)$node->runs + 1;
	$this->log($node->wfid, 'pinned result used, the step did not run');
	return array_values(array_intersect($ports, [ (int)($pinned['port'] ?? 0) ])) ?: array_slice($ports, 0, 1);
    }

    //CLD: 2026-12-26T12:00:00+02:00: waits in the worker for the run's next wake when that is a step's next try within RETRY_WAIT s (saved first, as running); false: it sleeps
    private function waitForRetry() {
	$due = $this->wake_at instanceof \MongoDB\BSON\UTCDateTime ? (int)(string)$this->wake_at : null;
	$retries = array_filter($this->__nodes, fn($n) => $n->state === 'sleep' && $n->retry_at instanceof \MongoDB\BSON\UTCDateTime && (int)(string)$n->retry_at === $due);
	$ms = $due === null ? 0 : $due - (int)(microtime(true) * 1000);
	if (!$retries || $ms > self::RETRY_WAIT * 1000)
	    return false;
	$this->state = 'run';
	$this->wake_at = null;
	if ($this->saveRunning() && $ms > 0)
	    usleep($ms * 1000);
	return true;
    }

    //tokens for the edges leaving $nodeId on the given output ports
    //each edge taken is marked passed (state, passed_at: the latest time): the designer shows the connections the execution went through
    private function tokensFrom($nodeId, array $ports) {
	$tokens = [];
	//CLD: 2026-12-26T12:00:00+02:00: the only step of the run (forStep): nothing after it
	if ((string)$this->only_step !== '' && (string)$this->only_step === (string)$nodeId)
	    return $tokens;
	foreach($this->__edges as $edgeId => $edge) {
	    if ($edge->fromNode == $nodeId && in_array((int)$edge->fromPort, $ports, true)) {
		$tokens[] = [ 'node' => $edge->toNode, 'edge' => $edgeId ];
		$edge->state = 'passed';
		$edge->passed_at = new \MongoDB\BSON\UTCDateTime();
	    }
	}
	return $tokens;
    }

    //incoming edges of a node (used by Merge)
    public function incomingEdges($nodeId) {
	$edges = [];
	foreach($this->__edges as $edgeId => $edge) {
	    if ($edge->toNode == $nodeId)
		$edges[] = $edgeId;
	}
	return $edges;
    }

    //CLD: 2026-11-12T12:00:00+02:00: the titles of the steps the run sleeps at (the execution log's step)
    private function sleepingSteps() {
	$titles = [];
	foreach($this->__nodes as $wfid => $node) {
	    if ($node->state == 'sleep')
		$titles[] = (string)($node->title ?? $wfid);
	}
	return $titles ? implode(', ', $titles) : null;
    }

    //CLD: 2026-11-12T12:00:00+02:00: where the run sleeps, for the execution log: each sleeping step, inside a loop with its item, e.g. "Wait 30s (loop `Files`, item 3 of 10)"
    private function sleepingAt() {
	$at = [];
	foreach($this->__nodes as $wfid => $node) {
	    if ($node->state != 'sleep')
		continue;
	    $loop = $this->loopOf($wfid);
	    $at[] = (string)($node->title ?? $wfid) . (!empty($loop->active) ? ' (loop `' . ($loop->title ?? $loop->wfid) . '`, item ' . ((int)$loop->index + 1) . ' of '
		. (is_array($loop->items) ? count($loop->items) : 0) . ')' : '');
	}
	return $at ? 'at ' . implode(', ', $at) : 'sleeping';
    }

    private function earliestWake() {
	$earliest = null;
	foreach($this->__nodes as $node) {
	    //the step's next try, else its own time
	    $at = $node->retry_at ?? $node->resume_at;
	    if ($node->state == 'sleep' && $at instanceof \MongoDB\BSON\UTCDateTime && ($earliest === null || (int)(string)$at < (int)(string)$earliest))
		$earliest = $at;
	}
	return $earliest;
    }

    //CLD: 2026-12-26T12:00:00+02:00: $left: the tokens left to do (advance), null: as they are
    private function fail($nodeId, $message, ?array $left = null) {
	$this->state = 'error';
	$this->failed_step = $nodeId;
	if ($left !== null)
	    $this->tokens = $left;
	$this->error = (string)$message;
	$this->end_at = new \MongoDB\BSON\UTCDateTime();
	$this->log($nodeId, 'error: ' . $message);
	return false;
    }
}
