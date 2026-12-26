<?php

/*
    CLD: 2026-12-26T23:30:00+02:00: the project's REST API, version 1: /api/v1/... (router rules + no session: sys\Boot; the paths: ROUTES).
    Authorization: Bearer <token> (models\api\ApiToken, made in the project): the call acts as the token's user, in the token's project, within the token's scopes and the
    user's permissions. The project's API must be on (Account::apiEnabled; Settings, Account settings, REST API).
    JSON in and out (a file: multipart/form-data in, its bytes out); an error: { error } with a 4xx / 5xx status:
	400 a body that cannot be read, 401 no valid token, 403 not allowed (the API off, a scope, a permission), 404 not found, 405 method, 409 not possible now (not published, no
	longer running, a limit of the plan), 413 too large, 415 type, 422 wrong values
    A handler returns [ status, data ]; what is wrong is an \ErrorException: its code is the status (0: 422; another one: a PHP error, 500)
*/

namespace controllers;

class ApiController extends \sys\APIController {

    //[ method, path (*: a value, given to the handler), handler, scope (null: any token) ]
    const ROUTES = [
	[ 'get', '', 'info', null ],
	[ 'get', 'workflows', 'workflows', 'read' ],
	[ 'get', 'workflows/*', 'workflow', 'read' ],
	[ 'post', 'workflows/*/runs', 'start', 'run' ],
	[ 'get', 'runs', 'runs', 'read' ],
	[ 'get', 'runs/*', 'runOf', 'read' ],
	[ 'get', 'runs/*/log', 'log', 'read' ],
	[ 'post', 'runs/*/continue', 'continueRun', 'run' ],
	[ 'post', 'runs/*/stop', 'stopRun', 'run' ],
	[ 'get', 'tables', 'tables', 'read' ],
	[ 'get', 'tables/*', 'table', 'read' ],
	[ 'get', 'tables/*/rows', 'rows', 'read' ],
	[ 'post', 'tables/*/query', 'queryRows', 'read' ],
	[ 'post', 'tables/*/rows', 'addRows', 'data' ],
	[ 'get', 'tables/*/rows/*', 'row', 'read' ],
	[ 'patch', 'tables/*/rows/*', 'updateRow', 'data' ],
	[ 'delete', 'tables/*/rows/*', 'deleteRow', 'data' ],
	[ 'get', 'files', 'files', 'read' ],
	[ 'post', 'files', 'upload', 'data' ],
	[ 'get', 'files/*', 'file', 'read' ],
	[ 'get', 'files/*/content', 'content', 'read' ],
	[ 'delete', 'files/*', 'deleteFile', 'data' ],
    ];

    //last_used_at is written at most this often (seconds)
    const TOUCH_EVERY = 60;
    //items of a list at most, by default
    const MAX_LIMIT = 200;
    const LIMIT = 50;
    //log lines of an answer at most
    const MAX_LOG = 1000;
    //states of a run that is not over
    const ACTIVE = [ 'new', 'run', 'sleep' ];
    const STATES = [ 'new', 'run', 'sleep', 'end', 'error', 'cancel' ];

    protected $token = null;
    protected $project = null;

    public function serve($req, $resp) {
	$this->signIn($req, $resp);

	[ $handler, $scope, $args ] = $this->route($req, $resp);
	if ($scope !== null && !$this->token->allows($scope))
	    $this->answer(403, [ 'error' => 'This token does not have the scope `' . $scope . '`' ]);
	foreach($req->query as $name => $value)
	    if (!is_string($value))
		$this->answer(422, [ 'error' => $name . ': one value is expected' ]);
	$this->readBody($req, $handler);

	try {
	    [ $status, $data ] = $this->$handler(...$args);
	} catch (\util\LimitException $e) {
	    [ $status, $data ] = [ 409, [ 'error' => $e->getMessage() ] ];
	} catch (\Throwable $e) {
	    $code = $e instanceof \ErrorException ? (int)$e->getCode() : 500;
	    $status = $code === 0 ? 422 : $code;
	    //not one of ours: a PHP error (its code is the error's level), the database, ...: logged, not told
	    if ($status < 400 || $status >= 500) {
		\V::app()->log->error("API {$handler}: " . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
		[ $status, $message ] = [ 500, 'Internal error' ];
	    } else
		$message = ucfirst($e->getMessage());
	    $data = [ 'error' => $message ];
	}
	$this->answer($status, $data);
    }

    private function answer($status, $data) {
	\V::app()->response->sendJSON($data, true, $status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    //the token: its user signs in for this request only (no session), its project is the current one
    private function signIn($req, $resp) {
	//a browser page of another site
	$origin = (string)($req->headers['origin'] ?? '');
	if ($origin !== '' && strcasecmp((string)parse_url($origin, PHP_URL_HOST), (string)parse_url('//' . $req->httpHost, PHP_URL_HOST)) !== 0)
	    $this->answer(403, [ 'error' => 'Origin not allowed' ]);

	$om = \V::app()->om;
	$token = preg_match('/^Bearer\s+(\S+)$/i', trim((string)($req->headers['authorization'] ?? '')), $m) ? \models\api\ApiToken::findByToken($m[1]) : null;
	$project = $token ? $om->findOne('Project', [ '_id' => $token->project, 'aid' => $token->aid ]) : null;
	$user = $project ? $om->findById('User', $token->user) : null;
	$account = $project ? $om->findById('Account', $token->aid) : null;
	$identity = new \sys\Identity();
	$problem = 'A valid token is required (Authorization: Bearer <token>)';
	if ($token && $token->isExpired())
	    $problem = 'The token has expired';
	elseif ($account && $user && $user->state === 'active' && (string)$user->aid === (string)$token->aid)
	    $problem = null;
	if ($problem !== null) {
	    $resp->addHeader('WWW-Authenticate', 'Bearer realm="qflows API", error="invalid_token"');
	    $this->answer(401, [ 'error' => $problem ]);
	}
	//checked before the sign-in: it would redirect to the sign-in page
	if ($account->state === 'disabled')
	    $this->answer(403, [ 'error' => 'The account is suspended' ]);
	if (!$account->apiEnabled($project->_id))
	    $this->answer(403, [ 'error' => 'The REST API of this project is off (the account\'s owners turn it on in Account settings, REST API)' ]);
	if (!$identity->authenticateById($token->user))
	    $this->answer(401, [ 'error' => 'A valid token is required' ]);
	\V::app()->user->crtProject = $project->_id;
	\V::app()->user->login($identity);

	$this->token = $token;
	$this->project = $project;
	$uid = (string)$user->_id;
	if ((string)$project->owner !== $uid && empty($project->members[$uid]) && !\V::app()->user->can('Project::read', [ 'object' => $project ]))
	    $this->answer(403, [ 'error' => 'The user of this token is no longer a member of the project' ]);

	$used = $token->last_used_at instanceof \MongoDB\BSON\UTCDateTime ? $token->last_used_at->toDateTime()->getTimestamp() : 0;
	if (time() - $used >= self::TOUCH_EVERY)
	    $om->updateMany('ApiToken', [ '_id' => $token->_id ], [ '$set' => [ 'last_used_at' => new \MongoDB\BSON\UTCDateTime() ] ]);
    }

    //the handler of the request: [ handler, scope, the values in the path (decoded) ]
    private function route($req, $resp) {
	$path = trim((string)($req->query['path'] ?? ''), '/');
	$parts = $path === '' ? [] : array_map('rawurldecode', explode('/', $path));
	$allow = [];
	foreach(self::ROUTES as [ $method, $pattern, $handler, $scope ]) {
	    $want = $pattern === '' ? [] : explode('/', $pattern);
	    if (count($want) !== count($parts))
		continue;
	    $args = [];
	    foreach($want as $i => $w) {
		if ($w === '*')
		    $args[] = $parts[$i];
		elseif ($w !== $parts[$i])
		    continue 2;
	    }
	    if ($method === $req->method)
		return [ $handler, $scope, $args ];
	    $allow[] = strtoupper($method);
	}
	if (!$allow)
	    $this->answer(404, [ 'error' => 'No such address in the API' ]);
	$resp->addHeader('Allow', implode(', ', $allow));
	$this->answer(405, [ 'error' => 'Method not allowed: use ' . implode(' or ', $allow) ]);
    }

    //$req->data checked: a JSON object ([] without a body); a file's fields as sent
    private function readBody($req, $handler) {
	if ($handler === 'upload' || in_array($req->method, [ 'get', 'delete' ], true))
	    return;
	if ((int)($req->headers['content-length'] ?? 0) > \data\Constants::MAX_REQUEST_BODY || strlen($req->body()) > \data\Constants::MAX_REQUEST_BODY)
	    $this->answer(413, [ 'error' => 'Request too large' ]);
	if ($req->body() === '' && $req->mediaType !== 'multipart/form-data') {
	    $req->data = [];
	    return;
	}
	if ($req->mediaType !== 'application/json')
	    $this->answer(415, [ 'error' => 'Send JSON (Content-Type: application/json)' ]);
	if ($req->bodyInvalid || !is_array($req->data) || ($req->data && array_is_list($req->data)))
	    $this->answer(400, [ 'error' => 'The body is not a JSON object' ]);
    }

    private function need($permName, $o, $what) {
	if (!\V::app()->user->can($permName, [ 'object' => $o ]))
	    throw new \ErrorException('you may not ' . $what, 403);
    }

    //a whole number of the query or the body, in its limits
    private static function number($value, $default, $min, $max, $name) {
	if ($value === null || $value === '')
	    return $default;
	if (filter_var($value, FILTER_VALIDATE_INT) === false)
	    throw new \ErrorException("{$name}: a whole number is expected");
	return max($min, min($max, (int)$value));
    }

    //[ limit, offset ] of a list
    private static function paging(array $from) {
	return [ self::number($from['limit'] ?? null, self::LIMIT, 1, self::MAX_LIMIT, 'limit'), self::number($from['offset'] ?? null, 0, 0, PHP_INT_MAX, 'offset') ];
    }

    //GET / : what the token is for
    private function info() {
	return [ 200, [ 'version' => \data\Version::NUMBER, 'project' => [ 'id' => (string)$this->project->_id, 'name' => (string)$this->project->name ], 'user' => (string)\V::app()->user->name,
	    'scopes' => array_values((array)$this->token->scopes), 'expires_at' => $this->token->value('expires_at') ] ];
    }

    // ------------------------------------------------------------------------------------
    //workflows

    //workflow $ref (id or name) of the project
    private function findWorkflow($ref, $permName, $what) {
	$ref = trim((string)$ref);
	$wf = $ref === '' ? null : \V::app()->om->findOne('Workflow', [ 'aid' => $this->project->aid, 'project' => $this->project->_id ] + (\util\Validator::rule('oid', $ref) ? [ '_id' => $ref ] : [ 'name' => $ref ]));
	if (!$wf)
	    throw new \ErrorException("no workflow `{$ref}` in this project", 404);
	$this->need($permName, $wf, $what);
	return $wf;
    }

    //{ id, name, status, version, trigger, startable }: startable by the API: published, with a Manual or Called by a workflow trigger
    private static function workflowInfo($wf) {
	$published = $wf->status === \models\Workflow::PUBLISHED;
	$trigger = ($published ? $wf->live_trigger : null) ?: $wf->trigger;
	$type = $trigger['fqname'] ?? null;
	return [ 'id' => (string)$wf->_id, 'name' => (string)$wf->name, 'status' => (string)($wf->status ?: \models\Workflow::DRAFT), 'trigger' => $type,
	    'startable' => $published && in_array($type, [ 'trigger::manual', 'trigger::call' ], true) ];
    }

    private function workflows() {
	[ $limit, $offset ] = self::paging(\V::app()->request->query);
	$om = \V::app()->om;
	$this->need('Workflow::read', $om->create('Workflow', [ 'aid' => $this->project->aid, 'project' => $this->project->_id ]), 'read workflows in this project');
	$query = [ 'aid' => $this->project->aid, 'project' => $this->project->_id ];
	$list = [];
	foreach($om->find('Workflow', $query, [ 'sort' => [ 'name' => 1, '_id' => 1 ], 'limit' => $limit, 'skip' => $offset, 'projection' => [ 'nodes' => 0 ] ]) as $wf)
	    $list[] = self::workflowInfo($wf);
	return [ 200, [ 'workflows' => $list, 'total' => $om->count('Workflow', $query), 'limit' => $limit, 'offset' => $offset ] ];
    }

    //+ the inputs and outputs of its Called by a workflow trigger and its steps, of the published version (else the draft); the steps without their settings (they may hold secrets)
    private function workflow($ref) {
	$wf = $this->findWorkflow($ref, 'Workflow::read', 'read this workflow');
	$live = $wf->liveCopy() ?: $wf;
	$contract = \models\node\NodeTriggerCall::contractOf($live->nodes);
	$steps = [];
	foreach((is_array($live->nodes) ? $live->nodes : []) as $n)
	    if (!empty($n['isNode']))
		$steps[] = [ 'id' => (string)$n['wfid'], 'type' => (string)$n['fqname'], 'title' => (string)($n['title'] ?? '') ];
	return [ 200, self::workflowInfo($wf) + [
	    'version' => $live->runVersion ? (int)$live->runVersion->number : null,
	    'inputs' => $contract ? array_map(fn($i) => [ 'name' => (string)($i['name'] ?? ''), 'type' => (string)($i['type'] ?? 'text'), 'required' => !empty($i['required']),
		'default' => ($i['default'] ?? '') === '' ? null : $i['default'] ], $contract['inputs']) : [],
	    'outputs' => $contract ? $contract['outputs'] : [],
	    'steps' => $steps,
	    'created_at' => $wf->value('created_at'),
	    'updated_at' => $wf->value('updated_at'),
	] ];
    }

    //the published version started: { inputs: { name: value }, wait: seconds (at most WfExecution::WAIT_RESULT) }. A Manual trigger: the inputs are the first variables; a Called by a
    //workflow one: its inputs, checked
    private function start($ref) {
	$data = \V::app()->request->data;
	$wait = self::number($data['wait'] ?? null, 0, 0, \models\wf\WfExecution::WAIT_RESULT, 'wait');
	$wf = $this->findWorkflow($ref, 'Workflow::update', 'run this workflow');
	$live = $wf->liveCopy();
	if (!$live)
	    throw new \ErrorException('the workflow is not published', 409);
	$type = $live->trigger['fqname'] ?? '';
	$inputs = $data['inputs'] ?? [];
	if (!is_array($inputs) || ($inputs && array_is_list($inputs)))
	    throw new \ErrorException('inputs: an object { name: value }');
	if ($type === 'trigger::call') {
	    $declared = [];
	    foreach(\models\node\NodeTriggerCall::contractOf($live->nodes)['inputs'] as $i)
		$declared[(string)($i['name'] ?? '')] = [ 'type' => (string)($i['type'] ?? 'text'), 'required' => !empty($i['required']) ];
	    [ $inputs, $error ] = \util\agent\Tools::workflowInputs($declared, $inputs);
	    if ($error !== null)
		throw new \ErrorException('inputs: ' . $error);
	} elseif ($type === 'trigger::manual')
	    \util\mcp\ServerTools::checkVariables($inputs);
	else
	    throw new \ErrorException('only workflows with a Manual or a Called by a workflow trigger can be started (this one starts by ' . ($type ?: 'nothing') . ')', 409);

	$user = \V::app()->user;
	$exe = \models\wf\WfExecution::startFor($live, 'api', [ 'user' => (string)$user->_id, 'vars' => self::clean($inputs) ], (string)$live->trigger['wfid']);
	$exe->log(null, 'started by ' . (string)$user->name . ' over the REST API (token ' . (string)$this->token->name . ')');
	return $this->queued($exe, $wf, 'execution ' . (string)$exe->_id . ' (REST API, token ' . (string)$this->token->name . ')', $wait);
    }

    //new run $exe of $wf queued, waited for at most $wait seconds: 200 when it is over, else 202
    private function queued($exe, $wf, $details, $wait) {
	$exe->queue();
	\models\AuditLog::record('workflow.run', $wf, $details);
	if ($wait > 0)
	    $exe->waitFor($wait);
	$exe = \V::app()->om->findOne('WfExecution', [ '_id' => $exe->_id, 'aid' => $this->project->aid ]);
	return [ in_array((string)$exe->state, self::ACTIVE, true) ? 202 : 200, $this->runDetails($exe, $wf) ];
    }

    // ------------------------------------------------------------------------------------
    //runs (executions; not those of test runs)

    //[ run $id of the project, its workflow ], when the user has $permName on the workflow
    private function findRun($id, $permName, $what) {
	$om = \V::app()->om;
	$exe = \util\Validator::rule('oid', (string)$id) ? $om->findOne('WfExecution', [ '_id' => $id, 'aid' => $this->project->aid, 'project' => $this->project->_id, 'test_run' => null ]) : null;
	$wf = $exe ? $om->findOne('Workflow', [ '_id' => $exe->wf, 'aid' => $this->project->aid ]) : null;
	if (!$wf)
	    throw new \ErrorException("no run `{$id}` in this project", 404);
	$this->need($permName, $wf, $what);
	return [ $exe, $wf ];
    }

    private static function runInfo($exe, $name) {
	return [ 'id' => (string)$exe->_id, 'workflow' => [ 'id' => (string)$exe->wf, 'name' => (string)$name ], 'state' => (string)$exe->state,
	    'finished' => !in_array((string)$exe->state, self::ACTIVE, true), 'error' => $exe->error ?: null, 'trigger' => (string)$exe->trigger, 'version' => $exe->version,
	    'created_at' => $exe->value('created_at'), 'started_at' => $exe->value('start_at'), 'ended_at' => $exe->value('end_at'),
	    'continues' => $exe->retry_of ?: null, 'continued_by' => $exe->retried_by ?: null ];
    }

    //+ the step that failed, the variables, and the outputs of a workflow that declares them
    private function runDetails($exe, $wf) {
	$variables = $exe->value('variables') ?: [];
	$failed = (string)$exe->failed_step;
	return self::runInfo($exe, $wf->name) + [
	    'failed_step' => $failed === '' ? null : [ 'id' => $failed, 'title' => (string)($exe->__nodes[$failed]->title ?? '') ],
	    'variables' => (object)$variables,
	    'outputs' => (object)\models\node\NodeAppWorkflow::outputsOf($exe),
	];
    }

    //?workflow= (id or name) &state=
    private function runs() {
	$q = \V::app()->request->query;
	[ $limit, $offset ] = self::paging($q);
	$om = \V::app()->om;
	$query = [ 'aid' => $this->project->aid, 'project' => $this->project->_id, 'test_run' => null ];
	if (($q['workflow'] ?? '') !== '')
	    $query['wf'] = $this->findWorkflow($q['workflow'], 'Workflow::read', 'read this workflow')->_id;
	else
	    $this->need('Workflow::read', $om->create('Workflow', [ 'aid' => $this->project->aid, 'project' => $this->project->_id ]), 'read workflows in this project');
	if (($q['state'] ?? '') !== '') {
	    if (!in_array($q['state'], self::STATES, true))
		throw new \ErrorException('state: one of ' . implode(', ', self::STATES));
	    $query['state'] = $q['state'];
	}
	$found = iterator_to_array($om->find('WfExecution', $query, [ 'sort' => [ '_id' => -1 ], 'limit' => $limit, 'skip' => $offset, 'projection' => [ 'nodes' => 0, 'variables' => 0, 'input' => 0, 'tokens' => 0 ] ]), false);
	$names = [];
	foreach($om->find('Workflow', [ 'aid' => $this->project->aid, '_id' => [ '$in' => array_values(array_unique(array_map(fn($e) => $e->wf, $found), SORT_REGULAR)) ] ], [ 'projection' => [ 'name' => 1 ] ]) as $wf)
	    $names[(string)$wf->_id] = (string)$wf->name;
	return [ 200, [ 'runs' => array_map(fn($e) => self::runInfo($e, $names[(string)$e->wf] ?? ''), $found), 'total' => $om->count('WfExecution', $query), 'limit' => $limit, 'offset' => $offset ] ];
    }

    private function runOf($id) {
	return [ 200, $this->runDetails(...$this->findRun($id, 'Workflow::read', 'read this workflow')) ];
    }

    //the log's lines in order, from the first: ?limit= (at most MAX_LOG) &after=<id of the last line read> (to follow a run)
    private function log($id) {
	$q = \V::app()->request->query;
	[ $exe ] = $this->findRun($id, 'Workflow::read', 'read this workflow');
	$limit = self::number($q['limit'] ?? null, self::MAX_LOG, 1, self::MAX_LOG, 'limit');
	$query = [ 'execution' => $exe->_id ];
	$after = $q['after'] ?? '';
	if ($after !== '') {
	    if (!\util\Validator::rule('oid', $after))
		throw new \ErrorException('after: the id of a line');
	    $query['_id'] = [ '$gt' => \V::app()->om->to_oid($after) ];
	}
	$titles = [];
	foreach($exe->__nodes as $wfid => $n)
	    $titles[$wfid] = (string)($n->title ?? '');
	$lines = [];
	foreach(\V::app()->om->find('WfExecutionMessage', $query, [ 'arrays' => true, 'sort' => [ '_id' => 1 ], 'limit' => $limit + 1 ]) as $l) {
	    $step = $l['node'] ?? null;
	    $lines[] = [ 'id' => (string)$l['_id'], 'at' => \util\Format::date($l['ts'] ?? null, DATE_ATOM) ?: null, 'step' => $step === null ? null : [ 'id' => (string)$step, 'title' => $titles[$step] ?? '' ],
		'message' => (string)($l['message'] ?? '') ];
	}
	$more = count($lines) > $limit;
	return [ 200, [ 'state' => (string)$exe->state, 'finished' => !in_array((string)$exe->state, self::ACTIVE, true), 'lines' => array_slice($lines, 0, $limit), 'more' => $more ] ];
    }

    //a failed run continued from the step that failed, as a new run: { steps: `same` (those it had) or `now` (the workflow as it is now), wait }
    private function continueRun($id) {
	$data = \V::app()->request->data;
	$wait = self::number($data['wait'] ?? null, 0, 0, \models\wf\WfExecution::WAIT_RESULT, 'wait');
	$steps = $data['steps'] ?? 'same';
	if (!in_array($steps, [ 'same', 'now' ], true))
	    throw new \ErrorException('steps: `same` or `now`');
	[ $exe, $wf ] = $this->findRun($id, 'Workflow::update', 'run this workflow');
	$now = $steps === 'now' ? $exe->stepsNow($wf) : null;
	if ($now && array_filter($now->issues(), fn($i) => $i['level'] == 'error'))
	    throw new \ErrorException('the workflow has errors (steps\' settings or connections)', 409);
	if (($problem = $exe->continueProblem() ?? ($now ? $exe->continueProblemOn($now) : null)) !== null)
	    throw new \ErrorException($problem, 409);
	$again = $exe->continued($now);
	$again->log(null, 'started by ' . (string)\V::app()->user->name . ' over the REST API (token ' . (string)$this->token->name . '): continues execution ' . (string)$exe->_id
	    . ($now ? ', with the steps of ' . ($now->runVersion ? 'v' . (int)$now->runVersion->number : 'the draft') : ''));
	return $this->queued($again, $wf, 'execution ' . (string)$again->_id . ', continuing ' . (string)$exe->_id . ' (REST API, token ' . (string)$this->token->name . ')', $wait);
    }

    private function stopRun($id) {
	[ $exe, $wf ] = $this->findRun($id, 'Workflow::update', 'stop this workflow');
	if (!$exe->kill((string)\V::app()->user->name . ' over the REST API'))
	    throw new \ErrorException('the run is no longer running', 409);
	\models\AuditLog::record('workflow.execution.kill', $wf, 'execution ' . (string)$exe->_id . ' (REST API, token ' . (string)$this->token->name . ')');
	return [ 200, $this->runDetails(\V::app()->om->findOne('WfExecution', [ '_id' => $exe->_id, 'aid' => $this->project->aid ]), $wf) ];
    }

    // ------------------------------------------------------------------------------------
    //data tables: as the project tools (util\mcp\ServerTools: the permissions, the tables shared with the project)

    private function tool($name, array $args) {
	return \util\mcp\ServerTools::call($name, $args, $this->project);
    }

    private function tables() {
	return [ 200, $this->tool('list_tables', []) ];
    }

    private function table($ref) {
	foreach($this->tool('list_tables', [])['tables'] as $t)
	    if ($t['id'] === $ref || $t['name'] === $ref)
		return [ 200, $t ];
	throw new \ErrorException("no table `{$ref}` in this project", 404);
    }

    //{ conditions: [ { column, operator, value } ], match: `all` / `any`, sort_by, sort_dir, limit, offset }
    private function select($ref, array $from) {
	[ $limit, $offset ] = self::paging($from);
	foreach([ 'match' => [ 'all', 'any' ], 'sort_dir' => [ 'asc', 'desc' ] ] as $key => $values)
	    if (isset($from[$key]) && !in_array($from[$key], $values, true))
		throw new \ErrorException("{$key}: `{$values[0]}` or `{$values[1]}`");
	foreach((array)($from['conditions'] ?? []) as $c)
	    if (!is_array($c) || !is_string($c['column'] ?? null) || $c['column'] === '' || !is_string($c['operator'] ?? 'eq'))
		throw new \ErrorException('conditions: a list of { column, operator, value }');
	if (!is_scalar($from['sort_by'] ?? ''))
	    throw new \ErrorException('sort_by: the key of a column');
	$found = $this->tool('query_table', [ 'table' => $ref, 'limit' => $limit, 'offset' => $offset ] + array_intersect_key($from, array_flip([ 'conditions', 'match', 'sort_by', 'sort_dir' ])));
	return [ 200, [ 'rows' => $found['rows'], 'total' => $found['total'], 'limit' => $limit, 'offset' => $offset ] ];
    }

    //in the address; `conditions` as JSON
    private function rows($ref) {
	$q = \V::app()->request->query;
	if (isset($q['conditions'])) {
	    $q['conditions'] = is_string($q['conditions']) ? json_decode($q['conditions'], true) : null;
	    if (!is_array($q['conditions']))
		throw new \ErrorException('conditions: a JSON list of { column, operator, value }');
	}
	return $this->select($ref, $q);
    }

    //in the body
    private function queryRows($ref) {
	return $this->select($ref, \V::app()->request->data);
    }

    private function row($ref, $id) {
	$rows = \util\Validator::rule('oid', $id) ? $this->tool('query_table', [ 'table' => $ref, 'conditions' => [ [ 'column' => 'id', 'operator' => 'eq', 'value' => $id ] ], 'limit' => 1 ])['rows'] : [];
	if (!$rows)
	    throw new \ErrorException("no row `{$id}` in this table", 404);
	return [ 200, $rows[0] ];
    }

    //{ rows: [ { column: value } ] }: all of them, or none
    private function addRows($ref) {
	return [ 201, $this->tool('insert_rows', [ 'table' => $ref, 'rows' => \V::app()->request->data['rows'] ?? [] ]) ];
    }

    //{ column: value }: the columns given
    private function updateRow($ref, $id) {
	if (!\V::app()->request->data)
	    throw new \ErrorException('give the columns to change: { column: value }');
	return [ 200, $this->tool('update_row', [ 'table' => $ref, 'id' => $id, 'values' => \V::app()->request->data ])['row'] ];
    }

    private function deleteRow($ref, $id) {
	return [ 200, $this->tool('delete_row', [ 'table' => $ref, 'id' => $id ]) ];
    }

    // ------------------------------------------------------------------------------------
    //files

    private function findFile($id, $permName, $what) {
	$file = \util\Validator::rule('oid', (string)$id) ? \V::app()->om->findOne('File', [ '_id' => $id, 'metadata.aid' => $this->project->aid, 'metadata.project' => $this->project->_id ]) : null;
	if (!$file)
	    throw new \ErrorException("no file `{$id}` in this project", 404);
	$this->need($permName, $file, $what);
	return $file;
    }

    private static function fileInfo($file, $folder) {
	return [ 'id' => (string)$file->_id, 'name' => (string)$file->filename, 'folder' => $folder, 'size' => (int)$file->length, 'type' => (string)$file->type, 'created_at' => $file->value('created_at') ];
    }

    //the project's own metadata for the File permissions asked before there is a file
    private function newFile() {
	return \V::app()->om->create('File', [ 'aid' => $this->project->aid, 'metadata' => [ 'aid' => $this->project->aid, 'project' => $this->project->_id ] ]);
    }

    //the newest first: ?folder= (a path; empty: the top level; not given: every folder) &search= (in the name)
    private function files() {
	$q = \V::app()->request->query;
	[ $limit, $offset ] = self::paging($q);
	$this->need('File::read', $this->newFile(), 'read files in this project');
	$om = \V::app()->om;
	$query = [ 'metadata.aid' => $this->project->aid, 'metadata.project' => $this->project->_id ];
	if (isset($q['folder'])) {
	    $path = trim((string)$q['folder'], '/ ');
	    $folder = \models\Folder::at($this->project->aid, $this->project->_id, $path);
	    if ($path !== '' && !$folder)
		throw new \ErrorException("no folder `{$path}` in this project", 404);
	    $query['metadata.folder'] = $folder?->_id;
	}
	if (trim((string)($q['search'] ?? '')) !== '')
	    $query['filename'] = new \MongoDB\BSON\Regex(preg_quote(trim($q['search'])), 'i');
	$list = [];
	//the paths of the folders, once each
	$paths = [ '' => '' ];
	foreach($om->find('File', $query, [ 'sort' => [ '_id' => -1 ], 'limit' => $limit, 'skip' => $offset ]) as $f) {
	    $in = (string)($f->metadata['folder'] ?? '');
	    $list[] = self::fileInfo($f, $paths[$in] ??= $f->folderPath());
	}
	return [ 200, [ 'files' => $list, 'total' => $om->count('File', $query), 'limit' => $limit, 'offset' => $offset ] ];
    }

    private function file($id) {
	$file = $this->findFile($id, 'File::read', 'read this file');
	return [ 200, self::fileInfo($file, $file->folderPath()) ];
    }

    //the bytes, streamed as an attachment (FileController::content)
    private function content($id) {
	$file = $this->findFile($id, 'File::read', 'read this file');
	$name = (string)$file->filename;
	$stream = \models\File::_bucket()->openDownloadStream($file->_id);
	header('Content-Type: ' . (\models\File::CONTENT_TYPES[$file->extension()] ?? 'application/octet-stream'));
	header('Content-Length: ' . (int)$file->length);
	header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
	header('X-Content-Type-Options: nosniff');
	header('Cache-Control: no-store');
	fpassthru($stream);
	exit(0);
    }

    //multipart/form-data: `file`, `folder` (a path, made when missing); as the Files page's upload: it starts the project's File upload workflows
    private function upload() {
	$req = \V::app()->request;
	$this->need('File::create', $this->newFile(), 'add files to this project');
	$file = $req->files['file'] ?? null;
	$code = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
	//larger than post_max_size: PHP drops the whole body
	if (in_array($code, [ UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ], true) || (!$req->files && !$req->data && (int)($req->headers['content-length'] ?? 0) > \data\Constants::MAX_REQUEST_BODY))
	    throw new \ErrorException('the file is too large (at most ' . ini_get('upload_max_filesize') . 'B)', 413);
	if ($code === UPLOAD_ERR_NO_FILE)
	    throw new \ErrorException('send the file as `file` (multipart/form-data)');
	if ($code !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']))
	    throw new \ErrorException('the file was not received whole', 400);
	if (!\models\File::isAllowedName($file['name']))
	    throw new \ErrorException('files of this type are not allowed', 415);
	$folder = $req->data['folder'] ?? '';
	if (!is_string($folder))
	    throw new \ErrorException('folder: a path');
	try {
	    $id = \models\File::createFromStream($file['name'], fopen($file['tmp_name'], 'rb'), [ 'folder' => $folder, 'metadata' => [ 'project' => $this->project->_id, 'owner' => \V::app()->user->_id,
		'aid' => $this->project->aid, 'created_at' => new \MongoDB\BSON\UTCDateTime() ] ]);
	} catch (\RuntimeException $e) {
	    //a path that cannot be a folder's (Folder::resolve); not the database's exceptions, which extend it
	    if (get_class($e) !== \RuntimeException::class)
		throw $e;
	    throw new \ErrorException($e->getMessage());
	}
	\models\node\NodeTriggerFile::uploaded($id);
	$file = \V::app()->om->findById('File', $id);
	return [ 201, self::fileInfo($file, $file->folderPath()) ];
    }

    private function deleteFile($id) {
	$this->findFile($id, 'File::delete', 'delete this file')->delete();
	return [ 200, [ 'deleted' => 1 ] ];
    }
}
