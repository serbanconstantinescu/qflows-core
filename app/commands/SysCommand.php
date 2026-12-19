<?php

namespace commands;

/*
    run as the app's user, in app/commands (or app/v from the app's folder).

    SysCommand.sh: the audit and runs from the shell.

    setup, only while app.env is missing (app/v.php: get_setup_console_config; the other actions need the app's settings)
	../v sys::checks      the prerequisites (util\Setup::checks); exits with 1 when a required one fails
	../v sys::validate    checks the answers (JSON on stdin, as sys::install) and the database, installs nothing; exits with 1 when one is not valid
	../v sys::install     reads the answers as JSON on stdin (no secret in the arguments):
            {
        	"server": { base_url, mongo_uri, mongo_db, smtp_host, smtp_port, smtp_secure, smtp_username, smtp_password, mail_from },
                "owner": { account_name, username, email, firstname, lastname, password }
            }
        checks them as the browser's forms (models\setup\ServerForm, AccountForm), then the prerequisites and the database (it must have no account),
        and installs (util\Setup::install: the indexes, the account and its owner, app.env); exits with 1 when something fails

    CLD: 2026-12-13T12:00:00+02:00: before and after the setup
	../v sys::plugins     the plugins shipped in the core's repository (util\Setup::PLUGINS) that plugins.json does not name, added to it with their default entry
			      (util\Setup::listPlugins); install.sh (installing and updating) and the Docker image's start run it; exits with 1 when plugins.json cannot be read or written

    once set up (app.env exists)
	../v sys::indexes     creates the indexes every model declares (static $indexes of its class, plugins' models included); creating an index that exists does nothing,
			      so it can be run again (e.g. after an update); the indexes are made by ObjectManager::createIndexes (shared with util\Setup::install); exits
			      with 1 when one fails
	../v sys::migrate [--dry-run] [--list]     the data migrations this version needs and this database has not had (util\Migrations: those of
			      versions up to data\Version::NUMBER, without a record in models\Migration), oldest first, each recorded once done; --dry-run says what each
			      would change and records nothing; --list shows every migration and when it ran. Stops at the first that fails (exit 1); run it again once
			      fixed. install.sh runs it after sys::indexes
	../v sys::audit [--account=<id>]     checks the audit log's seal (models\AuditLog::verify): changed or forged entries, missing ones, entries without a MAC; every account,
			      or one; exits with 1 when a problem is found
	../v sys::run --id=<workflow id>     starts an execution of the workflow (its draft) and runs it; not when its connections or steps' settings have errors
	../v sys::resume --id=<execution id> runs a sleeping execution again (e.g. after a Wait)
	../v sys::draftDiff --id=<workflow id>  where the draft differs from the published version (as "draft changed" compares them: not the steps' places, not
			      the order of keys); reads only
	../v sys::deleteExecutions [--yes]   every execution deleted with its values (also the GridFS bucket of before 0.99.991), the execution log, the AI steps' traces,
			      the jobs starting or resuming one; open tasks cancelled. Without --yes: the counts only. Stop the daemon first
*/
class SysCommand extends \sys\BaseController {

    // ------------------------------------------------------------------------------------
    //setup

    public function checks($req = null, $resp = null) {
	$this->setupOnly();
	exit($this->printChecks() ? 0 : 1);
    }

    public function validate($req = null, $resp = null) {
	$this->setupOnly();
	$answers = $this->answers();
	$problem = \util\Setup::database($answers[0]);
	if ($problem)
	    $this->fail("{$problem[0]}: {$problem[1]}");
	echo "answers: OK\n";
	exit(0);
    }

    public function install($req = null, $resp = null) {
	$this->setupOnly();
	[ $server, $owner ] = $this->answers();

	if (!$this->printChecks())
	    $this->fail('a required prerequisite is missing (above)');

	$problem = \util\Setup::database($server);
	if ($problem)
	    $this->fail("{$problem[0]}: {$problem[1]}");

	$user = \util\Setup::install($server, $owner, $error);
	if (!$user)
	    $this->fail((string)$error);
	echo "set up: account {$owner['account_name']}, owner {$user->username} ({$user->email}); app.env written\n";
	exit(0);
    }

    //CLD: 2026-12-13T12:00:00+02:00: also before the setup (install.sh lists the plugins first)
    public function plugins($req = null, $resp = null) {
	$added = \util\Setup::listPlugins(\util\Setup::PLUGINS, $error, $replaced);
	if ($added === null)
	    $this->fail((string)$error);
	//CLD: 2026-12-13T12:00:00+02:00: a plugin split into others (util\Setup::SPLIT) said with its successors
	foreach($replaced as $old => $successors)
	    echo "plugins.json: {$old} replaced by " . ($successors ? implode(', ', $successors) : 'the plugins already named') . "\n";
	echo ($added ? 'plugins.json: ' . implode(', ', $added) . ' added' : 'plugins.json: every plugin of the app is named') . "\n";
    }

    //only once the app is set up (sys::install creates them itself)
    public function indexes($req = null, $resp = null) {
	if (\V::app()->config('app.setup'))
	    $this->fail('the app is not set up yet (app.env is missing): sys::install creates the indexes');
	$failed = 0;
	$collections = [];
	foreach(\V::app()->om->createIndexes() as $r) {
	    $collections[strtok($r['label'], ' ')] = true;
	    if ($r['error'] === null) {
		echo "ok    {$r['label']} ({$r['name']})\n";
	    } else {
		$failed++;
		echo "FAIL  {$r['label']}: {$r['error']}\n";
	    }
	}
	echo count($collections) . " collections" . ($failed ? ", {$failed} failed" : '') . "\n";
	if ($failed)
	    exit(1);
    }

    //the data migrations (util\Migrations), as sys::indexes only once the app is set up
    public function migrate($req = null, $resp = null) {
	if (\V::app()->config('app.setup'))
	    $this->fail('the app is not set up yet (app.env is missing)');
	$params = $req->params ?? [];
	if (isset($params['list'])) {
	    $applied = \util\Migrations::applied();
	    foreach(\util\Migrations::LIST as $m) {
		$at = $applied[$m['id']] ?? null;
		echo str_pad($m['version'], 10) . str_pad($m['id'], 24) . ($at instanceof \MongoDB\BSON\UTCDateTime ? 'run ' . $at->toDateTime()->format('Y-m-d H:i') : 'not run') . "  {$m['label']}\n";
	    }
	    exit(0);
	}
	$dryRun = isset($params['dry-run']);
	$pending = \util\Migrations::pending();
	if (!$pending) {
	    echo 'no migration to run (version ' . \data\Version::NUMBER . ")\n";
	    exit(0);
	}
	foreach($pending as $m) {
	    try {
		$summary = \util\Migrations::run($m, $dryRun);
		if (!$dryRun)
		    \util\Migrations::record($m, $summary);
	    } catch (\Throwable $e) {
		echo "FAIL  {$m['version']} {$m['id']}: " . $e->getMessage() . "\n";
		echo "the migrations after it were not run; fix it and run sys::migrate again\n";
		exit(1);
	    }
	    echo ($dryRun ? 'dry   ' : 'ok    ') . "{$m['version']} {$m['id']} ({$m['label']}): {$summary}\n";
	}
	exit(0);
    }

    //the answers on stdin, checked as the browser's forms: [ the server's values, the owner ] (util\Setup::install's arguments); stops when they are not valid
    private function answers() {
	$input = json_decode((string)file_get_contents('php://stdin'), true);
	if (!is_array($input) || !is_array($input['server'] ?? null) || !is_array($input['owner'] ?? null))
	    $this->fail('the answers are missing: JSON { "server": {...}, "owner": {...} } on stdin');
	$owner = $input['owner'];

	$server = \models\setup\ServerForm::create();
	$server->assign($input['server']);
	$account = \models\setup\AccountForm::create();
	$account->assign([ 'account_name' => $owner['account_name'] ?? '', 'username' => $owner['username'] ?? '', 'email' => $owner['email'] ?? '',
	    'firstname' => $owner['firstname'] ?? '', 'lastname' => $owner['lastname'] ?? '',
	    'new_password' => $owner['password'] ?? '', 'cfm_password' => $owner['password'] ?? '' ]);
	$problems = [];
	foreach ([ $server, $account ] as $form) {
	    if (!$form->validates()) {
		foreach ($form->errors() as $field => $messages)
		    $problems[] = "{$field}: " . implode('; ', (array)$messages);
	    }
	}
	if ($problems)
	    $this->fail("the answers are not valid:\n  " . implode("\n  ", $problems));

	return [ $server->values(), [ 'account_name' => $account->account_name, 'username' => $account->username, 'email' => $account->email,
	    'firstname' => $account->firstname, 'lastname' => $account->lastname, 'password' => $account->new_password ] ];
    }

    //only while app.env is missing
    private function setupOnly() {
	if (!\V::app()->config('app.setup'))
	    $this->fail('the app is already set up (app.env exists)');
    }

    //prints the checks that fail (required: !, recommended: -); true when every required one passes
    private function printChecks() {
	//not the request's HTTPS: there is no request here
	$checks = array_values(array_filter(\util\Setup::checks(), fn($c) => $c['name'] !== 'HTTPS'));
	foreach ($checks as $c) {
	    if (!$c['ok'])
		echo ($c['required'] ? '! ' : '- ') . "{$c['name']}: {$c['value']} (needed for: {$c['need']})\n";
	}
	$ready = \util\Setup::ready($checks);
	echo $ready ? "prerequisites: OK\n" : "prerequisites: a required one is missing (!)\n";
	return $ready;
    }

    private function fail($message) {
	fwrite(STDERR, "sys: {$message}\n");
	exit(1);
    }

    // ------------------------------------------------------------------------------------
    //the audit log

    public function audit($req = null, $resp = null) {
	$id = $req->params['account'] ?? null;
	$accounts = \V::app()->om->find('Account');
	if ($id) {
	    $acct = \util\Validator::rule('oid', (string)$id) ? \V::app()->om->findById('Account', $id) : null;
	    if (!$acct) {
		echo "account not found: {$id}\n";
		exit(1);
	    }
	    $accounts = [ $acct ];
	}

	$problems = 0;
	foreach($accounts as $acct) {
	    $r = \models\AuditLog::verify($acct->_id);
	    echo "account {$acct->_id}" . ((string)$acct->name !== '' ? " ({$acct->name})" : '') . ": {$r['entries']} sealed entries, numbers "
		. ($r['pruned'] + 1) . " to {$r['last']}" . ($r['pruned'] ? " (up to {$r['pruned']} removed by the retention)" : '')
		. ($r['unsealed'] ? ", {$r['unsealed']} from before the seal" : '') . ': ' . (empty($r['problems']) ? 'OK' : count($r['problems']) . ' problem(s)') . "\n";
	    foreach($r['problems'] as $p)
		echo "  - {$p}\n";
	    $problems += count($r['problems']);
	}
	exit($problems ? 1 : 0);
    }

    // ------------------------------------------------------------------------------------
    //workflows

    public function run($req = null, $resp = null) {
	$wf = $this->findOrExit('Workflow', $req->params['id'] ?? null);
	$this->setAccount($wf->aid);

	//do not run a workflow whose connections or steps' settings have errors (warnings are printed; a draft may be saved with them)
	$issues = $wf->issues();
	foreach($issues as $i)
	    echo $i['level'] . ': ' . $i['message'] . ($i['node'] ? " [{$i['node']}]" : '') . "\n";
	if (array_filter($issues, fn($i) => $i['level'] == 'error')) {
	    echo "not started: fix the errors first\n";
	    exit(1);
	}

	//started from the console
	$exe = \models\wf\WfExecution::startFor($wf, 'console');
	$exe->save();
	echo "execution " . $exe->_id . " of workflow `" . $wf->name . "`\n";

	$exe->run();
	$this->report($exe);
    }

    public function resume($req = null, $resp = null) {
	$exe = $this->findOrExit('WfExecution', $req->params['id'] ?? null);
	$this->setAccount($exe->aid);

	if (!$exe->canRun()) {
	    echo "execution " . $exe->_id . " is `" . $exe->state . "`: nothing to run\n";
	    exit(1);
	}

	$exe->run();
	$this->report($exe);
    }

    //CLD: 2026-12-12T12:00:00Z: every execution deleted, with what goes with them: their variables (collection execution_values), their logs (execution_messages), (the GridFS bucket of the versions before
    //0.99.991), the execution log, the AI steps' traces, the daemon's jobs that would start or resume one; the open tasks of the workflows cancelled. Without --yes: the counts
    //only. Through the collections (deleteMany, drop: no model hooks, no audit entries). Run it with the daemon stopped (a running execution would save itself again)
    public function deleteExecutions($req = null, $resp = null) {
	$yes = isset($req->params['yes']);
	$db = \V::app()->mongo->selectDatabase(\models\wf\WfExecution::_database());
	$names = iterator_to_array($db->listCollectionNames(), false);
	$jobs = [ 'job_spec' => [ '$in' => [ '\\util\\Scheduler::start', '\\util\\Scheduler::resume' ] ] ];
	$plan = [
	    [ \models\wf\WfExecution::_collection(), [], 'executions' ],
	    [ \models\wf\WfExecutionValue::_collection(), [], 'their variables' ],
	    [ \models\wf\WfExecutionMessage::_collection(), [], 'their log lines' ],
	    [ 'execution_values.files', null, 'their values in GridFS (files)' ],
	    [ 'execution_values.chunks', null, 'their values in GridFS (chunks)' ],
	    [ \models\ExecutionLog::_collection(), [], 'execution log entries' ],
	    [ \models\agent\AgentTrace::_collection(), [], 'AI step traces' ],
	    [ \models\Job::_collection(), $jobs, 'daemon jobs starting or resuming an execution' ],
	];
	$open = [ 'state' => 'open' ];
	foreach($plan as [ $coll, $query, $label ]) {
	    $n = in_array($coll, $names, true) ? $db->selectCollection($coll)->countDocuments($query ?? []) : 0;
	    echo str_pad((string)$n, 10, ' ', STR_PAD_LEFT) . "  {$label} ({$coll})\n";
	}
	$tasks = in_array(\models\wf\WfTask::_collection(), $names, true) ? $db->selectCollection(\models\wf\WfTask::_collection())->countDocuments($open) : 0;
	echo str_pad((string)$tasks, 10, ' ', STR_PAD_LEFT) . "  open tasks, cancelled (" . \models\wf\WfTask::_collection() . ")\n";
	if (!$yes) {
	    echo "nothing deleted: run it again with --yes (with the daemon stopped)\n";
	    exit(1);
	}
	foreach($plan as [ $coll, $query, $label ]) {
	    if (!in_array($coll, $names, true))
		continue;
	    if ($query === null)
		$db->dropCollection($coll);
	    else
		$db->selectCollection($coll)->deleteMany($query);
	}
	if ($tasks)
	    $db->selectCollection(\models\wf\WfTask::_collection())->updateMany($open, [ '$set' => [ 'state' => 'cancelled' ] ]);
	echo "deleted\n";
    }

    //CLD: 2026-11-30T21:30:00Z: where a workflow's draft differs from its published version, as Workflow::draftMatches compares them (canonicalNodes: not where the steps are,
    //not the order of keys): each differing place (step title, path) with both values. Reads only
    public function draftDiff($req = null, $resp = null) {
	$wf = $this->findOrExit('Workflow', $req->params['id'] ?? null);
	$this->setAccount($wf->aid);
	$version = $wf->publishedVersion();
	echo "workflow `{$wf->name}` (app " . \data\Version::NUMBER . ")\n";
	if (!$version) {
	    echo "not published: nothing to compare\n";
	    exit(0);
	}
	$draft = \models\Workflow::canonicalNodes($wf->nodes);
	$published = \models\Workflow::canonicalNodes($version->nodes);
	echo "published: v" . (int)$version->number . "; draft " . ($wf->draftMatches($version) ? 'matches it' : 'differs') . "\n";
	$show = fn($v) => mb_substr(\util\JSON::encode($v), 0, 120);
	$lines = [];
	$walk = function($a, $b, $path) use (&$walk, &$lines, $show) {
	    if (is_array($a) && is_array($b)) {
		foreach(array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
		    if (!array_key_exists($k, $b))
			$lines[] = "{$path}.{$k}: only in the draft: " . $show($a[$k]);
		    elseif (!array_key_exists($k, $a))
			$lines[] = "{$path}.{$k}: only in the published version: " . $show($b[$k]);
		    else
			$walk($a[$k], $b[$k], "{$path}.{$k}");
		}
	    } elseif ($a !== $b) {
		$lines[] = "{$path}: draft " . $show($a) . ' (' . get_debug_type($a) . '), published ' . $show($b) . ' (' . get_debug_type($b) . ')';
	    }
	};
	foreach(array_unique(array_merge(array_keys($draft), array_keys($published))) as $id) {
	    $title = (string)($draft[$id]['title'] ?? $published[$id]['title'] ?? '');
	    $label = $title !== '' ? "`{$title}` ({$id})" : (string)$id;
	    if (!isset($published[$id]))
		$lines[] = "{$label}: only in the draft";
	    elseif (!isset($draft[$id]))
		$lines[] = "{$label}: only in the published version";
	    else
		$walk($draft[$id], $published[$id], $label);
	}
	foreach(array_slice($lines, 0, 50) as $l)
	    echo "  {$l}\n";
	if (count($lines) > 50)
	    echo '  ... and ' . (count($lines) - 50) . " more\n";
    }

    private function findOrExit($objectName, $id) {
	if (empty($id) || !\util\Validator::rule('oid', (string)$id)) {
	    echo "usage: --id=<{$objectName} id>\n";
	    exit(1);
	}
	$o = \V::app()->om->findById($objectName, (string)$id);
	if (empty($o)) {
	    echo "{$objectName} {$id} not found\n";
	    exit(1);
	}
	return $o;
    }

    //nodes read objects of the account (e.g. Field_object choices)
    private function setAccount($aid) {
	\V::app()->var('rt.account', \V::app()->om->findById('Account', $aid));
    }

    private function report($exe) {
	echo "state: " . $exe->state . ($exe->error ? " (" . $exe->error . ")" : "") . "\n";
	if ($exe->state == 'sleep' && $exe->wake_at)
	    echo "wake at: " . $exe->wake_at->toDateTime()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s') . "\n";

	echo "variables: " . json_encode($exe->variables, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
	echo "log:\n";
	foreach($exe->messages() as $entry) {
	    $node = $entry['node'] ?? null;
	    $title = ($node && isset($exe->__nodes[$node])) ? (string)$exe->__nodes[$node] : '-';
	    echo "  [{$title}] " . $entry['message'] . "\n";
	}
    }
}
