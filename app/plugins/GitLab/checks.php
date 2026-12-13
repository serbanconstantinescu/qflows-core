<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the GitLab plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method
    of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->startServer()), against the fake server in tests/, so the core is checked without this
    plugin
*/

return [
    //CLD: 2026-11-26T00:00:00+02:00: GitLab against a fake API (tests/GitLabTestServer.php; plugins\GitLab\util\GitLab::$testing: its address): values (projects, iids, GitLab's errors,
    //the webhook's secret token), the credential (a token and its scopes, a wrong one, the form), a 429 waited for, Issues (create with assignees and a milestone looked up,
    //list, update, comment, comments without system notes, labels, close), Merge Requests (list, get, changes, create as a draft into the default branch, approve, reviewers,
    //merge; conflicts said), Repository (read text and into a project file, write a new and an existing file, the tree, a branch, a release and an uploaded asset), Pipelines
    //(run with variables followed to the end, list failed, jobs, a log without its colors, retry, cancel), the API step, the AI tools, the event trigger (webhook values and
    //filters, each delivery once; polling: issues, merge requests merged, pipelines finished; the address's refusals)
    'gitlab' => function() {
	$G = \plugins\GitLab\util\GitLab::class;
	$TG = \plugins\GitLab\models\node\NodeTriggerGitLab::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$thrown = function(\Closure $f) {
	    try {
		$f();
		return 'no error';
	    } catch (\Throwable $x) {
		return $x->getMessage();
	    }
	};
	$this->check('gitlab: values: iids (#, !, an address, an item), GitLab\'s errors (a field\'s, a text), the secret token (right, wrong)', [
	    [ 12, 9, 3 ], [ 'HTTP status 400: title can\'t be blank', 'HTTP status 404: 404 Project Not Found: not found, or the token may not see it' ], [ true, false ] ], [
	    [ $G::iid('!12'), $G::iid('https://gitlab.com/a/b/-/merge_requests/9'), $G::iid([ 'iid' => 3 ]) ],
	    [ $G::message([ 'message' => [ 'title' => [ 'can\'t be blank' ] ] ], 400), $G::message([ 'message' => '404 Project Not Found' ], 404) ], [ $G::verify('s3cret', 's3cret'), $G::verify('x', 's3cret') ] ]);

	$dir = sys_get_temp_dir() . '/qflows-check-gitlab-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('gitlab', '../../plugins/GitLab/tests/GitLabTestServer.php', $dir, [ 'GITLAB_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$G::$testing = "http://127.0.0.1:{$port}";
	\plugins\GitLab\models\node\NodeAppGitLabPipelines::$poll = 0.05;
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$db = fn() => json_decode((string)@file_get_contents("{$dir}/db.json"), true);
	$creds = [];
	$files = [];
	$wfs = [];
	$started = [];
	try {
	    $make = function(array $over) use ($om, &$creds) {
		$c = $om->create('CredentialGitLab', $over + [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: GitLab ' . uniqid() ]);
		if (!$c->validates() || !$c->save()) {
		    $this->fail('gitlab: the credential was not saved: ' . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		return $om->findById('CredentialGitLab', (string)$c->_id);
	    };
	    $tok = $make([ 'token' => 'glpat-check', 'defaultProject' => 'acme/web' ]);
	    $wrong = $make([ 'token' => 'nope' ]);
	    if (!$tok || !$wrong)
		return;
	    $bad = $om->create('CredentialGitLab', [ 'name' => 'x', 'baseUrl' => 'http://gitlab.local', 'defaultProject' => 'noslash' ]);
	    $bad->validates();
	    file_put_contents("{$dir}/throttle.json", '1');
	    $this->check('gitlab: the form (an address over https, a token, group/project); Test: the user and the token\'s scopes (after a 429\'s wait); a wrong token said', [
		[ 'baseUrl', 'token', 'defaultProject' ], 'connected to ' . \util\Http::shown($G::$testing) . ' as qbot (scopes: api)', 'HTTP status 401: 401 Unauthorized: the token is refused (wrong, expired or revoked)' ], [
		array_values(array_intersect([ 'baseUrl', 'token', 'defaultProject' ], array_keys((array)$bad->errors()))), $tok->test(), $thrown(fn() => $wrong->test()) ]);

	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $tok, $requests) {
		$requests();
		$exe = $this->runFlow("gitlab {$fq}", [ $n('m', 'trigger::manual'), $n('s', $fq, $cfg + [ 'credential' => (string)$tok->_id, 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 's'), $e('e2', 's', 'err', 1) ], $vars);
		return [ $exe, $requests() ];
	    };
	    $sent = fn($list, $method, $suffix) => array_values(array_filter($list, fn($r) => $r['method'] === $method && str_ends_with($r['path'], $suffix)))[0]['body'] ?? null;

	    //Issues
	    $I = 'app::gitlab-issues';
	    [ $i1, $sentI ] = $step($I, [ 'operation' => 'create', 'title' => 'Printer {{ floor }} down', 'labels' => 'bug, urgent', 'assignees' => '{{ who }}', 'milestone' => 'Sprint 1', 'due' => '2026-12-31',
		'variable' => 'x' ], [ 'floor' => 3, 'who' => [ 'ana', '@dan' ] ]);
	    $num = (int)($i1?->getVariable('x')['number'] ?? 0);
	    [ $i2, ] = $step($I, [ 'operation' => 'create', 'title' => 'x', 'assignees' => 'nobody', 'variable' => 'x' ]);
	    [ $i3, ] = $step($I, [ 'operation' => 'list', 'search' => 'printer', 'variable' => 'x' ]);
	    [ $i4, ] = $step($I, [ 'operation' => 'comment', 'number' => "#{$num}", 'comment' => 'On it', 'variable' => 'x' ]);
	    [ $i5, ] = $step($I, [ 'operation' => 'comments', 'number' => $num, 'variable' => 'x' ]);
	    [ $i6, ] = $step($I, [ 'operation' => 'addLabels', 'number' => $num, 'labels' => 'printer', 'variable' => 'x' ]);
	    [ $i7, ] = $step($I, [ 'operation' => 'removeLabel', 'number' => $num, 'label' => 'urgent', 'variable' => 'x' ]);
	    [ $i8, ] = $step($I, [ 'operation' => 'close', 'number' => $num, 'comment' => 'Duplicate', 'variable' => 'x' ]);
	    $this->check('gitlab: Issues create (labels joined, assignees\' IDs and the milestone\'s looked up, a due date), an unknown assignee: error; list by a search; comment, the comments '
		. '(system notes left out), add and remove labels, close with a comment', [
		[ 'bug,urgent', [ 11, 12 ], 55, '2026-12-31', 'acme/web', [ 'ana', 'dan' ] ], 'error', [ $num, 1 ], 'On it', [ 'On it' ], [ 'bug', 'urgent', 'printer' ], [ 'bug', 'printer' ], [ 'closed', 2 ] ], [
		[ $sent($sentI, 'POST', '/issues')['labels'] ?? null, $sent($sentI, 'POST', '/issues')['assignee_ids'] ?? null, $sent($sentI, 'POST', '/issues')['milestone_id'] ?? null,
		    $sent($sentI, 'POST', '/issues')['due_date'] ?? null, $i1?->getVariable('x')['project'] ?? null, $i1?->getVariable('x')['assignees'] ?? null ], $i2?->getVariable('route'),
		array_column($i3?->getVariable('x')['items'] ?? [], 'number'), $i4?->getVariable('x')['body'] ?? null, array_column($i5?->getVariable('x')['items'] ?? [], 'body'),
		$i6?->getVariable('x')['labels'] ?? null, $i7?->getVariable('x')['labels'] ?? null, [ $i8?->getVariable('x')['state'] ?? null, $i8?->getVariable('x')['comments'] ?? null ] ]);

	    //Merge requests
	    $M = 'app::gitlab-merge-requests';
	    [ $m1, ] = $step($M, [ 'operation' => 'list', 'variable' => 'x' ]);
	    [ $m2, ] = $step($M, [ 'operation' => 'get', 'number' => '!4', 'variable' => 'x' ]);
	    [ $m3, ] = $step($M, [ 'operation' => 'changes', 'number' => 3, 'variable' => 'x' ]);
	    [ $m4, $sentM ] = $step($M, [ 'operation' => 'create', 'source' => 'wip', 'title' => 'More work', 'draft' => true, 'squash' => true, 'variable' => 'x' ]);
	    [ $m5, ] = $step($M, [ 'operation' => 'approve', 'number' => 3, 'variable' => 'x' ]);
	    [ $m6, ] = $step($M, [ 'operation' => 'reviewers', 'number' => 3, 'people' => 'ana', 'variable' => 'x' ]);
	    [ $m7, ] = $step($M, [ 'operation' => 'merge', 'number' => 4, 'variable' => 'x' ]);
	    [ $m8, $sentMg ] = $step($M, [ 'operation' => 'merge', 'number' => 3, 'squash' => true, 'removeSource' => true, 'message' => 'Fix printer', 'variable' => 'x' ]);
	    $this->check('gitlab: Merge Requests list (newest first), get (conflicts), changes (added / modified), create a draft into the default branch, approve, reviewers by username, merge: '
		. 'conflicts said, squash merged (the squashed commit\'s message, the source branch removed)', [
		[ 4, 3 ], [ true, 'conflict' ], [ 'modified', 'added' ], [ 'main', 'Draft: More work', true ], [ true, [ 'qbot' ] ], [ 'ana' ], [ 'error', '!4 cannot be merged: Branch cannot be merged' ],
		[ 'merged', true, 'Fix printer', true ] ], [
		array_column($m1?->getVariable('x')['items'] ?? [], 'number'), [ $m2?->getVariable('x')['conflicts'] ?? null, $m2?->getVariable('x')['mergeStatus'] ?? null ],
		array_column($m3?->getVariable('x')['items'] ?? [], 'status'), [ $sent($sentM, 'POST', '/merge_requests')['target_branch'] ?? null, $m4?->getVariable('x')['title'] ?? null, $m4?->getVariable('x')['draft'] ?? null ],
		[ $m5?->getVariable('x')['approved'] ?? null, $m5?->getVariable('x')['approvedBy'] ?? null ], $m6?->getVariable('x')['reviewers'] ?? null,
		[ $m7?->getVariable('route'), preg_replace('/^.*merge: /', '', (string)self::logLine($m7, 'GitLab Merge Requests merge: ')) ],
		[ $m8?->getVariable('x')['state'] ?? null, $sent($sentMg, 'PUT', '/merge')['squash'] ?? null, $sent($sentMg, 'PUT', '/merge')['squash_commit_message'] ?? null, $sent($sentMg, 'PUT', '/merge')['should_remove_source_branch'] ?? null ] ]);

	    //Repository
	    $R = 'app::gitlab-repository';
	    [ $r1, ] = $step($R, [ 'operation' => 'getFile', 'path' => 'data.json', 'variable' => 'x' ]);
	    [ $r2, ] = $step($R, [ 'operation' => 'getFile', 'path' => 'docs/a.md', 'as' => 'file', 'variable' => 'x' ]);
	    if ($r2?->getVariable('x')['id'] ?? null)
		$files[] = $r2->getVariable('x')['id'];
	    $savedFile = ($r2?->getVariable('x')['id'] ?? null) ? $om->findOne('File', [ '_id' => $r2->getVariable('x')['id'] ]) : null;
	    [ $r3, ] = $step($R, [ 'operation' => 'putFile', 'path' => 'notes/today.md', 'content' => '# {{ day }}', 'variable' => 'x' ], [ 'day' => 'Tuesday' ]);
	    $written = $db()['files']['notes/today.md'] ?? null;
	    [ $r4, $sentU ] = $step($R, [ 'operation' => 'putFile', 'path' => 'README.md', 'content' => '# Web 2', 'message' => 'Docs: the title', 'branch' => 'main', 'variable' => 'x' ]);
	    [ $r5, ] = $step($R, [ 'operation' => 'listFolder', 'path' => '', 'variable' => 'x' ]);
	    [ $r6, ] = $step($R, [ 'operation' => 'createBranch', 'branch' => 'release/1.1', 'ref' => 'main', 'variable' => 'x' ]);
	    [ $r7, ] = $step($R, [ 'operation' => 'createRelease', 'tag' => 'v1.1.0', 'target' => 'release/1.1', 'notes' => 'Highlights', 'variable' => 'x' ]);
	    $asset = \models\File::createFromString('dist.zip', 'PK zip', [ 'metadata' => [ 'project' => $this->project->_id, 'aid' => $this->account->_id, 'owner' => null, 'source' => 'check', 'created_at' => new \MongoDB\BSON\UTCDateTime() ] ]);
	    $files[] = $asset;
	    [ $r8, ] = $step($R, [ 'operation' => 'uploadAsset', 'tag' => 'v1.1.0', 'sourceFile' => (string)$asset, 'variable' => 'x' ]);
	    [ $r9, ] = $step($R, [ 'operation' => 'deleteFile', 'path' => 'notes/today.md', 'variable' => 'x' ]);
	    $this->check('gitlab: Repository read a JSON file as text, a file into a project file; write a new file on the default branch, update one (whether it exists asked first, the message); '
		. 'the top folder; a branch; a release; an asset (uploaded, then linked); delete a file', [
		[ '{"n": 1}' ], [ 'a.md', 'A doc' ], [ true, '# Tuesday' ], [ false, 'Docs: the title', '# Web 2' ], [ 'README.md', 'docs', 'data.json', 'notes' ], str_repeat('c', 40), 'v1.1.0',
		[ 'dist.zip', $G::$testing . '/-/project/7/uploads/abc/dist.zip', 'PK zip' ], true ], [
		[ $r1?->getVariable('x') ], [ $r2?->getVariable('x')['filename'] ?? null, $savedFile ? stream_get_contents(\models\File::_bucket()->openDownloadStream($savedFile->_id)) : null ],
		[ $r3?->getVariable('x')['created'] ?? null, $written ],
		[ $r4?->getVariable('x')['created'] ?? null, $sent($sentU, 'PUT', '/README.md')['commit_message'] ?? null, $db()['files']['README.md'] ?? null ],
		array_column($r5?->getVariable('x')['items'] ?? [], 'name'), $db()['branches']['release/1.1'] ?? null, $r7?->getVariable('x')['tag'] ?? null,
		[ $r8?->getVariable('x')['name'] ?? null, $r8?->getVariable('x')['url'] ?? null, base64_decode((string)($db()['uploads'][0]['content'] ?? '')) ], !isset($db()['files']['notes/today.md']) ]);

	    //Pipelines, API, tools
	    $P = 'app::gitlab-pipelines';
	    [ $p1, $sentP ] = $step($P, [ 'operation' => 'run', 'ref' => 'main', 'variables' => '{"ENVIRONMENT": "staging", "DRY": true}', 'variable' => 'x' ]);
	    [ $p2, ] = $step($P, [ 'operation' => 'pipelines', 'status' => 'failed', 'variable' => 'x' ]);
	    [ $p3, ] = $step($P, [ 'operation' => 'jobs', 'pipelineId' => 'https://gitlab.com/acme/web/-/pipelines/900', 'variable' => 'x' ]);
	    [ $p4, ] = $step($P, [ 'operation' => 'log', 'jobId' => 6001, 'lines' => 3, 'variable' => 'x' ]);
	    [ $p5, ] = $step($P, [ 'operation' => 'retry', 'pipelineId' => 900, 'variable' => 'x' ]);
	    [ $p6, ] = $step($P, [ 'operation' => 'cancel', 'pipelineId' => 900, 'variable' => 'x' ]);
	    [ $p7, ] = $step($P, [ 'operation' => 'run', 'ref' => 'nope', 'variable' => 'x' ]);
	    [ $api, ] = $step('app::gitlab-api', [ 'operation' => 'request', 'method' => 'GET', 'path' => '/projects/{project}/repository/branches', 'query' => '{"per_page": 2}', 'variable' => 'z' ]);
	    $ops = \util\agent\Tools::operations('gitlab');
	    $this->check('gitlab: Pipelines: run with variables (as texts), followed to the end; failed ones; jobs of one by address; the log\'s last lines without colors and sections; retry; cancel; '
		. 'a ref GitLab refuses: error. API: {project} filled in, the next page. As AI tools', [
		[ [ [ 'key' => 'ENVIRONMENT', 'value' => 'staging', 'variable_type' => 'env_var' ], [ 'key' => 'DRY', 'value' => 'true', 'variable_type' => 'env_var' ] ], 'success', true ], [ 900 ], 'script_failure',
		"ok 1\nnot ok 2 - boom\nERROR: Job failed", 'pending', 'canceled', 'error', [ 200, 2, true ], [ true, false, true, false ] ], [
		[ $sent($sentP, 'POST', '/pipeline')['variables'] ?? null, $p1?->getVariable('x')['status'] ?? null, $p1?->getVariable('x')['finished'] ?? null ],
		array_column($p2?->getVariable('x')['items'] ?? [], 'id'), $p3?->getVariable('x')['items'][0]['failureReason'] ?? null, $p4?->getVariable('x')['text'] ?? null,
		$p5?->getVariable('x')['status'] ?? null, $p6?->getVariable('x')['status'] ?? null, $p7?->getVariable('route'),
		[ $api?->getVariable('z')['status'] ?? null, count($api?->getVariable('z')['data'] ?? []), str_contains((string)($api?->getVariable('z')['next'] ?? ''), 'page=2') ],
		[ $ops['gitlab_issues_create']['writes'] ?? null, $ops['gitlab_issues_list']['writes'] ?? null, $ops['gitlab_merge_requests_merge']['writes'] ?? null, $ops['gitlab_repository_get_file']['writes'] ?? null ] ]);

	    //the event trigger: webhook values and filters
	    $cfgHook = [ 'receive' => 'webhook', 'events' => [ 'merge_request', 'push', 'pipeline' ], 'actions' => 'open, merge, failed', 'branches' => 'main, release/*', 'project' => 'acme/web' ];
	    $mrOpen = $TG::valueOf([ 'object_kind' => 'merge_request', 'user' => [ 'username' => 'dan' ], 'project' => [ 'path_with_namespace' => 'acme/web' ], 'object_attributes' => [ 'iid' => 9, 'title' => 'X',
		'action' => 'open', 'state' => 'opened', 'source_branch' => 'f', 'target_branch' => 'main', 'url' => 'https://gitlab.com/acme/web/-/merge_requests/9', 'last_commit' => [ 'id' => 'abc' ] ] ], 'u1');
	    $mrUpdate = $TG::valueOf([ 'object_kind' => 'merge_request', 'project' => [ 'path_with_namespace' => 'acme/web' ], 'object_attributes' => [ 'iid' => 9, 'action' => 'update' ] ]);
	    $push = $TG::valueOf([ 'object_kind' => 'push', 'ref' => 'refs/heads/release/1.1', 'checkout_sha' => 'def', 'total_commits_count' => 2, 'user_username' => 'ana', 'project' => [ 'path_with_namespace' => 'acme/web' ] ]);
	    $pipeFailed = $TG::valueOf([ 'object_kind' => 'pipeline', 'project' => [ 'path_with_namespace' => 'acme/web' ], 'object_attributes' => [ 'id' => 950, 'ref' => 'main', 'status' => 'failed', 'tag' => false, 'sha' => 's1' ] ]);
	    $pipeOther = $TG::valueOf([ 'object_kind' => 'pipeline', 'project' => [ 'path_with_namespace' => 'acme/web' ], 'object_attributes' => [ 'id' => 951, 'ref' => 'wip', 'status' => 'failed', 'tag' => false ] ]);
	    $issue = $TG::valueOf([ 'object_kind' => 'issue', 'project' => [ 'path_with_namespace' => 'acme/web' ], 'object_attributes' => [ 'iid' => 1, 'action' => 'open' ] ]);
	    $wf = $this->workflow('gitlab hook', [ $n('t', 'trigger::gitlab', $TG::initConfig() + $cfgHook), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ gitlab.title }}' ]), $e('e1', 't', 's') ]);
	    $hookValid = $wf->validates();
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $this->check('gitlab: event: webhook values (a merge request opened; a push: its branch, commits, user; a pipeline: its status as the action); the filters (actions, branches, events); '
		. 'each delivery once; the step valid; not scheduled', [
		[ [ 'merge_request', 'open', 9, 'dan', 'f', 'main', 'abc', 'u1' ], [ 'release/1.1', 2, 'ana', 'def' ], [ 'failed', 'main' ] ], [ true, false, true, true, false, false ], [ false, true ], true, false ], [
		[ [ $mrOpen['event'], $mrOpen['action'], $mrOpen['number'], $mrOpen['user'], $mrOpen['source'], $mrOpen['target'], $mrOpen['sha'], $mrOpen['delivery'] ],
		    [ $push['branch'] ?? null, $push['commits'] ?? null, $push['user'] ?? null, $push['sha'] ?? null ], [ $pipeFailed['action'] ?? null, $pipeFailed['branch'] ?? null ] ],
		[ $TG::wanted($cfgHook, $mrOpen), $TG::wanted($cfgHook, $mrUpdate), $TG::wanted($cfgHook, $push), $TG::wanted($cfgHook, $pipeFailed), $TG::wanted($cfgHook, $pipeOther), $TG::wanted($cfgHook, $issue) ],
		[ $TG::seenDelivery($wf, 't', 'u-1'), $TG::seenDelivery($wf, 't', 'u-1') ], $hookValid, $TG::matches($cfgHook + [ 'mode' => 'interval', 'every' => 5, 'every_unit' => 'minutes' ], new \DateTimeImmutable()) ]);

	    //the event trigger: polling
	    $save = fn($x) => $x->save();
	    $pw = $this->workflow('gitlab poll', [ $n('t', 'trigger::gitlab', $TG::initConfig() + [ 'receive' => 'poll', 'credential' => (string)$tok->_id, 'polls' => [ 'issues', 'merged', 'pipelines' ],
		'mode' => 'interval', 'every' => 5, 'every_unit' => 'minutes' ]), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ gitlab.title }}' ]), $e('e1', 't', 's') ]);
	    $this->check('gitlab: event: polling is valid', true, $pw->validates());
	    $pw->save();
	    $this->created[] = $pw->_id;
	    $wfs[] = $pw;
	    $pnode = $pw->nodes['t'];
	    [ $s0, $none ] = $TG::check($pw, $pnode, [], $save);
	    $s0['since'] = '2026-11-01T12:00:00Z';
	    [ $s1, $first ] = $TG::check($pw, $pnode, $s0, $save);
	    [ , $again ] = $TG::check($pw, $pnode, $s1 + [ 'since' => '2026-11-01T12:00:00Z' ], $save);
	    $started = array_merge($started, $first, $again);
	    $got = array_map(fn($x) => [ $x->getVariable('gitlab')['event'] ?? null, $x->getVariable('gitlab')['action'] ?? null, $x->getVariable('gitlab')['number'] ?? $x->getVariable('gitlab')['status'] ?? null ], $first);
	    $this->check('gitlab: event: polling: the first check only notes the time; then the issues opened since, the merge request merged, the pipelines finished; checked again: none (seen)', [
		[], true, true, true, [] ], [ $none, in_array([ 'issue', 'opened', $num ], $got, true), in_array([ 'merge_request', 'merged', 3 ], $got, true), in_array([ 'pipeline', 'success', 'success' ], $got, true), $again ]);

	    //the address
	    $init = $TG::initConfig();
	    $ev = $this->workflow('gitlab events', [ $n('t', 'trigger::gitlab', $init + $cfgHook), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ gitlab.title }}' ]), $e('e1', 't', 's') ]);
	    $ev->save();
	    $this->created[] = $ev->_id;
	    $wfs[] = $ev;
	    $version = $om->create('WfVersion', [ 'aid' => $ev->aid, 'project' => $ev->project, 'wf' => $ev->_id, 'number' => 1, 'name' => (string)$ev->name, 'nodes' => $ev->nodes ]);
	    $version->save();
	    $ev->version = $version->_id;
	    $ev->status = \models\Workflow::PUBLISHED;
	    $ev->save();
	    $host = (string)parse_url($init['url'], PHP_URL_HOST);
	    $post = function($body, $secret, $method = 'POST', $uuid = 'g-1') use ($init, $host) {
		$ch = curl_init($init['url']);
		curl_setopt_array($ch, [ CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
		    CURLOPT_HTTPHEADER => [ 'Content-Type: application/json', 'X-Gitlab-Event: Merge Request Hook', "X-Gitlab-Token: {$secret}", "X-Gitlab-Event-UUID: {$uuid}" ],
		    CURLOPT_RESOLVE => [ "{$host}:443:127.0.0.1" ], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0 ]);
		$answer = json_decode((string)curl_exec($ch), true);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return [ $status, $answer ];
	    };
	    [ $status ] = $post('', $init['secret'], 'GET');
	    if ($status === 0) {
		echo "  skipped: the event trigger's address (this installation's web server cannot be reached from here)\n";
	    } else {
		$mrBody = json_encode([ 'object_kind' => 'merge_request', 'project' => [ 'path_with_namespace' => 'acme/web' ], 'object_attributes' => [ 'iid' => 9, 'title' => 'From the hook', 'action' => 'open' ] ]);
		[ $wrongSecret ] = $post($mrBody, 'wrong');
		[ $okStatus, $accepted ] = $post($mrBody, $init['secret'], 'POST', 'g-9');
		[ , $dup ] = $post($mrBody, $init['secret'], 'POST', 'g-9');
		[ , $ignored ] = $post(json_encode([ 'object_kind' => 'issue', 'project' => [ 'path_with_namespace' => 'acme/web' ], 'object_attributes' => [ 'iid' => 1, 'action' => 'open' ] ]), $init['secret'], 'POST', 'g-10');
		$runs = iterator_to_array($om->find('WfExecution', [ 'wf' => $ev->_id, 'trigger' => 'gitlab' ]), false);
		$started = array_merge($started, $runs);
		$this->check('gitlab: event: the address: a GET refused, a wrong secret token refused; a merge request opened: one run (the same delivery again: duplicate; an event not chosen: ignored)', [
		    405, 401, 200, 'accepted', 'duplicate', 'ignored', [ 'From the hook' ] ], [
		    $status, $wrongSecret, $okStatus, $accepted['state'] ?? null, $dup['state'] ?? null, $ignored['state'] ?? null, array_map(fn($x) => $x->getVariable('gitlab')['title'] ?? null, $runs) ]);
	    }
	} finally {
	    $G::$testing = null;
	    \plugins\GitLab\models\node\NodeAppGitLabPipelines::$poll = 5;
	    foreach($started as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf) {
		\models\TriggerState::beforeWorkflowDelete($wf);
		foreach($om->find('WfVersion', [ 'wf' => $wf->_id ]) as $v)
		    $v->delete();
	    }
	    foreach($files as $f)
		$om->findOne('File', [ '_id' => $f ])?->delete();
	    foreach($creds as $c)
		$c->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
