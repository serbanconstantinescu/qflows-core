<?php

/*
    the changes of the stored data that a version of the app needs (a function renamed in the expressions, a setting moved, ...), run once per
    database by `../v sys::migrate` (SysCommand::migrate; install.sh runs it after the indexes, before the restart). Each migration has an id, the app's version that needs
    it and a method of this class; one is run when the app's version (data\Version::NUMBER) has reached its version and the database has no record of it (models\Migration),
    oldest version first; a failure stops the ones after it. A migration can be run again (it only changes what still needs it), so a failure is fixed and the command run again.
    A new database (sys::install) has nothing to migrate: the migrations run there change nothing and are recorded.

    Migrations::pending()                  those to run: [ [ id, version, label, method ], ... ]
    Migrations::run($m, $dryRun)           runs one: its summary (what it changed, or would change); \RuntimeException on a failure
    Migrations::record($m, $summary)       notes it as done

    Adding one: an entry in LIST (the version of the commit that needs it) and its method, which returns a summary
*/

namespace util;

class Migrations {
    const LIST = [
	[ 'id' => 'markdown2html', 'version' => '0.99.820', 'label' => 'the expression function markdown() renamed markdown2html()', 'method' => 'markdown2html' ],
	//the users' UI fields into User prefs
	[ 'id' => 'userPrefs', 'version' => '0.99.839', 'label' => 'the users\' last_project, sidebar_width, sidebar_collapsed, hide_advanced_steps moved into prefs', 'method' => 'userPrefs' ],
	//CLD: 2026-11-13T10:00:00Z: the users without a personal project (invited, or added to a project before their first sign-in) get one
	[ 'id' => 'personalProjects', 'version' => '0.99.868', 'label' => 'a personal project for each user who has none', 'method' => 'personalProjects' ],
	//CLD: 2026-11-29T12:00:00+02:00: the collections of the installation's MCP servers renamed (models\mcp\McpServerAccess, McpServerSlot)
	[ 'id' => 'mcpServerCollections', 'version' => '0.99.985', 'label' => 'collections toolserver_access, toolserver_slots renamed mcpserver_access, mcpserver_slots', 'method' => 'mcpServerCollections' ],
	//CLD: 2026-11-29T15:00:00+02:00: the vendor triggers' addresses moved under /trigger/ (controllers\TriggerController)
	[ 'id' => 'triggerAddresses', 'version' => '0.99.987', 'label' => 'the vendor triggers\' addresses /<vendor>/<token> moved to /trigger/<vendor>/<token>', 'method' => 'triggerAddresses' ],
	//CLD: 2026-12-01T12:00:00Z: the trigger step on the workflows and versions; the token index (trigger_tokens) replaced by the workflows' live_trigger
	[ 'id' => 'liveTriggers', 'version' => '0.99.995', 'label' => 'the workflows\' trigger and live_trigger, the versions\' trigger set; collection trigger_tokens dropped', 'method' => 'liveTriggers' ],
	//CLD: 2026-12-04T12:00:00+02:00: the accounts' date formats hold the app's instead of empty (models\Account: no "Default" choice)
	[ 'id' => 'accountDateFormats', 'version' => '0.99.1001', 'label' => 'the accounts\' empty date_format / datetime_format set to the app\'s (app.format.date / app.format.datetime)', 'method' => 'accountDateFormats' ],
	//CLD: 2026-12-07T12:00:00+02:00: one Assistant (0.99.1013): the designer's conversations (assistant_chats) and the ProjectChat plugin's (project_conversations) moved into
	//models\assistant\AssistantConversation
	[ 'id' => 'assistantConversations', 'version' => '0.99.1014', 'label' => 'the workflows\' Assistant conversations (assistant_chats) and the project chats (project_conversations) moved to assistant_conversations; the old collections dropped', 'method' => 'assistantConversations' ],
	//CLD: 2026-12-12T12:00:00Z: an execution's variables as records of their own (models\wf\WfExecutionValue), saved after each pass
	[ 'id' => 'executionValues', 'version' => '0.99.1025', 'label' => 'the executions\' variables moved to records in execution_values, the values in parts put together, a running Loop\'s results into its variable; stored_values and the parts dropped', 'method' => 'executionValues' ],
	//CLD: 2026-12-12T12:00:00Z: an execution's log as records of their own (models\wf\WfExecutionMessage), all its lines kept
	[ 'id' => 'executionMessages', 'version' => '0.99.1026', 'label' => 'the executions\' logs moved to execution_messages (a record per line)', 'method' => 'executionMessages' ],
	//CLD: 2026-12-14T10:00:00+02:00: the saved views' Yes / No conditions on a switch / checkbox column saved with an empty value (the grid sent "" for the Yes it showed)
	[ 'id' => 'dataViewBooleans', 'version' => '0.99.1045', 'label' => 'the data tables\' saved views: an empty value of a switch / checkbox column\'s condition set to Yes (true)', 'method' => 'dataViewBooleans' ],
	//CLD: 2026-12-22T12:00:00+02:00: the project's Assistant conversations shared with the people who may change its workflows (models\assistant\AssistantConversation: shared)
	[ 'id' => 'sharedConversations', 'version' => '0.99.1065', 'label' => 'the projects\' Assistant conversations shared, but those of people who may not change the project\'s workflows', 'method' => 'sharedConversations' ],
	//CLD: 2026-12-27T14:24:06+02:00: an LDAP user's old password here is removed when the user is linked (plugins\Ldap\util\Auth::sync); those linked before still had theirs
	[ 'id' => 'ldapPasswords', 'version' => '0.99.1097', 'label' => 'the passwords here of the LDAP users removed (accounts with the LDAP sign-in on)', 'method' => 'ldapPasswords' ],
	//CLD: 2026-12-27T20:36:04+02:00: one app per provider, the installation's (models\credential\CredentialOAuth2): the credentials made with that same app need no Connect
	[ 'id' => 'installationApps', 'version' => '0.99.1099', 'label' => 'the Google / Microsoft credentials with the client ID of the installation\'s app, or never connected, moved to that app', 'method' => 'installationApps' ],
	//CLD: 2026-12-29T12:00:00+02:00: without the MultiTenant plugin the apps are the accounts' (models\OAuthApp), app.env is no longer read for them
	[ 'id' => 'accountOAuthApps', 'version' => '0.99.1100', 'label' => 'the Google / Microsoft apps of app.env copied to the accounts\' settings (OAuth apps), without the MultiTenant plugin', 'method' => 'accountOAuthApps' ],
	//CLD: 2027-01-02T15:00:00Z: the AI steps' conversations waiting for approval are models\RunFile with their account and project (NodeAppAi::blobOf reads no other)
	[ 'id' => 'approvalFiles', 'version' => '0.99.1111', 'label' => 'the AI steps\' conversations waiting for approval given the account and project of their execution', 'method' => 'approvalFiles' ],
    ];

    //the states of an execution that may still run (a Wait, a Human task): it runs from its own copy of the steps
    const ACTIVE_EXECUTIONS = [ 'new', 'run', 'sleep' ];

    public static function pending() {
	$list = array_filter(self::LIST, fn($m) => version_compare(\data\Version::NUMBER, $m['version'], '>='));
	$done = [];
	foreach(\V::app()->om->find('Migration', [ 'name' => [ '$in' => array_column($list, 'id') ] ]) as $r)
	    $done[(string)$r->name] = true;
	$list = array_values(array_filter($list, fn($m) => !isset($done[$m['id']])));
	usort($list, fn($a, $b) => version_compare($a['version'], $b['version']));
	return $list;
    }

    //[ applied: [ id => applied_at ] ] of every migration of LIST
    public static function applied() {
	$done = [];
	foreach(\V::app()->om->find('Migration', []) as $r)
	    $done[(string)$r->name] = $r->applied_at;
	return $done;
    }

    public static function run(array $m, $dryRun = false) {
	if (!method_exists(self::class, $m['method']))
	    throw new \RuntimeException("no method {$m['method']} for migration {$m['id']}");
	return (string)self::{$m['method']}($dryRun);
    }

    public static function record(array $m, $summary) {
	$r = \V::app()->om->create('Migration', [ 'name' => $m['id'], 'version' => $m['version'], 'label' => $m['label'], 'summary' => mb_substr((string)$summary, 0, 1000),
	    'app_version' => \data\Version::NUMBER, 'applied_at' => new \MongoDB\BSON\UTCDateTime() ]);
	if (!$r->save([ 'validate' => false ]))
	    throw new \RuntimeException("migration {$m['id']}: not recorded");
    }

    // ------------------------------------------------------------------------------------
    //helpers

    //the steps (nodes) of the workflows, their published versions and the executions that may still run, each changed by $change(array $node): the node, or null when unchanged.
    //Only the documents that change are written (their nodes only). Returns [ documents changed, steps changed ]
    protected static function eachNode(\Closure $change, $dryRun) {
	$om = \V::app()->om;
	$docs = 0;
	$steps = 0;
	foreach([ [ 'Workflow', [] ], [ 'WfVersion', [] ], [ 'WfExecution', [ 'state' => [ '$in' => self::ACTIVE_EXECUTIONS ] ] ] ] as [ $model, $query ]) {
	    foreach($om->find($model, $query) as $doc) {
		$nodes = self::plain($doc->nodes);
		if (!is_array($nodes))
		    continue;
		$n = 0;
		foreach($nodes as $k => $node) {
		    if (!is_array($node))
			continue;
		    $new = $change($node);
		    if ($new !== null && $new !== $node) {
			$nodes[$k] = $new;
			$n++;
		    }
		}
		if (!$n)
		    continue;
		$docs++;
		$steps += $n;
		if (!$dryRun)
		    $om->updateOne($model, [ '_id' => $doc->_id ], [ '$set' => [ 'nodes' => $nodes ] ]);
	    }
	}
	return [ $docs, $steps ];
    }

    //BSON documents / arrays as PHP arrays, everything else (dates, ids) kept as it is
    protected static function plain($v) {
	if ($v instanceof \MongoDB\Model\BSONDocument || $v instanceof \MongoDB\Model\BSONArray)
	    $v = $v->getArrayCopy();
	if (is_array($v)) {
	    foreach($v as $k => $x)
		$v[$k] = self::plain($x);
	}
	return $v;
    }

    //each text of $v (nested arrays too) through $f
    protected static function mapTexts($v, \Closure $f) {
	if (is_string($v))
	    return $f($v);
	if (is_array($v)) {
	    foreach($v as $k => $x)
		$v[$k] = self::mapTexts($x, $f);
	}
	return $v;
    }

    //a call of function $from renamed $to in J code (not a method: x.markdown(), not part of a name)
    public static function renameCall($code, $from, $to) {
	return preg_replace('/(?<![\w.$])' . preg_quote($from, '/') . '(?=\s*\()/', $to, $code);
    }

    //the same, only inside the {{ }} of a text
    public static function renameCallInTemplates($text, $from, $to) {
	if (!str_contains($text, '{{') || !str_contains($text, $from))
	    return $text;
	return preg_replace_callback('/\{\{.*?\}\}/s', fn($m) => self::renameCall($m[0], $from, $to), $text);
    }

    // ------------------------------------------------------------------------------------
    //the migrations

    //0.99.820: {{ markdown(x) }} is {{ markdown2html(x) }}; in every setting's {{ }}, and anywhere in a Code step's code
    protected static function markdown2html($dryRun) {
	[ $docs, $steps ] = self::eachNode(function(array $node) {
	    if (!isset($node['config']) || !is_array($node['config']))
		return null;
	    $config = $node['config'];
	    if (($node['fqname'] ?? '') === 'app::code' && isset($config['code']) && is_string($config['code']))
		$config['code'] = self::renameCall($config['code'], 'markdown', 'markdown2html');
	    $config = self::mapTexts($config, fn($t) => self::renameCallInTemplates($t, 'markdown', 'markdown2html'));
	    return $config === $node['config'] ? null : [ 'config' => $config ] + $node;
	}, $dryRun);
	return ($dryRun ? 'would change ' : 'changed ') . Format::plural($steps, 'step') . ' in ' . Format::plural($docs, 'workflow, version or execution', 'workflows, versions or executions');
    }

    //0.99.839: a user's last_project, sidebar_width, sidebar_collapsed and hide_advanced_steps are keys of its `prefs` (merged
    //into the ones it may have already; one already in prefs is kept), the old fields removed
    protected static function userPrefs($dryRun) {
	$keys = [ 'last_project', 'sidebar_width', 'sidebar_collapsed', 'hide_advanced_steps' ];
	$coll = \V::app()->mongo->selectCollection(\models\User::_database(), \models\User::_collection());
	$n = 0;
	foreach($coll->find([ '$or' => array_map(fn($k) => [ $k => [ '$exists' => true ] ], $keys) ], [ 'typeMap' => \sys\Mongo::TYPEMAP ]) as $u) {
	    $prefs = (is_array($u['prefs'] ?? null) ? $u['prefs'] : []) + array_filter(array_intersect_key($u, array_flip($keys)), fn($v) => $v !== null);
	    if (!$dryRun)
		$coll->updateOne([ '_id' => $u['_id'] ], [ '$set' => [ 'prefs' => (object)$prefs ], '$unset' => array_fill_keys($keys, '') ]);
	    $n++;
	}
	return ($dryRun ? 'would change ' : 'changed ') . Format::plural($n, 'user');
    }

    //0.99.868: each user of an account without a personal project gets one (named Personal, the user its owner and only member, with its account role), as Boot makes
    //at a sign-in
    protected static function personalProjects($dryRun) {
	$users = \V::app()->mongo->selectCollection(\models\User::_database(), \models\User::_collection());
	$projects = \V::app()->mongo->selectCollection(\models\Project::_database(), \models\Project::_collection());
	$has = [];
	foreach($projects->find([ 'personal' => true ], [ 'projection' => [ 'aid' => 1, 'owner' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]) as $p)
	    $has[$p['aid'] . ':' . $p['owner']] = true;
	$n = 0;
	foreach($users->find([ 'aid' => [ '$ne' => null ] ], [ 'projection' => [ 'aid' => 1, 'role' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]) as $u) {
	    if (isset($has[$u['aid'] . ':' . $u['_id']]))
		continue;
	    if (!$dryRun) {
		$project = \V::app()->om->create('Project', [ 'aid' => $u['aid'], 'name' => 'Personal', 'owner' => $u['_id'], 'personal' => true,
		    'members' => [ (string)$u['_id'] => [ 'role' => $u['role'] ?? null ] ] ]);
		if (!$project->save())
		    throw new \RuntimeException('personalProjects: the project of user ' . $u['_id'] . ' was not saved: ' . json_encode($project->errors()));
	    }
	    $n++;
	}
	return ($dryRun ? 'would make ' : 'made ') . Format::plural($n, 'personal project');
    }

    //0.99.987: the vendor triggers' steps (as they were then: step type => the address's first segment): their address in the config (url; FortiGate's setup, the CLI that
    //makes its webhook) moved from /<vendor>/<token> to /trigger/<vendor>/<token>. Vendors subscribed on publish (Shopify, Yousign, GravityZone, Entra ID) get the new address
    //when the workflow is published again; webhooks made by hand on the vendor's side are changed there
    const TRIGGER_ENDPOINTS = [ 'trigger::shopify' => 'shopify', 'trigger::infobip' => 'infobip', 'trigger::yousign' => 'yousign', 'trigger::slack' => 'slack', 'trigger::s3' => 's3',
	'trigger::github' => 'github', 'trigger::gitlab' => 'gitlab', 'trigger::entra' => 'entra', 'trigger::okta' => 'okta', 'trigger::gravityzone' => 'gravityzone',
	'trigger::fortigate' => 'fortigate', 'trigger::synology-notification' => 'synology' ];

    protected static function triggerAddresses($dryRun) {
	[ $docs, $steps ] = self::eachNode(function(array $node) {
	    $vendor = self::TRIGGER_ENDPOINTS[$node['fqname'] ?? ''] ?? null;
	    if ($vendor === null || !is_array($node['config'] ?? null))
		return null;
	    $node['config'] = self::mapTexts($node['config'], fn($t) => preg_replace('~(?<!/trigger)/' . $vendor . '/(?=[a-f0-9]{32}(?![a-f0-9]))~', "/trigger/{$vendor}/", $t));
	    return $node;
	}, $dryRun);
	return ($dryRun ? 'would change ' : 'changed ') . "{$steps} steps in {$docs} documents (workflows, versions, executions that may still run)";
    }

    //0.99.995: each version's trigger (Workflow::triggerOf), then each workflow's trigger (its draft's) and live_trigger (its published version's: Workflow::liveTriggerOf); written
    //directly (no save: the draft is not changed). A token already published by another workflow is left out (said in the summary). The token index is dropped
    protected static function liveTriggers($dryRun) {
	$om = \V::app()->om;
	$versions = 0;
	foreach($om->find('WfVersion', [ 'trigger' => [ '$exists' => false ] ], [ 'projection' => [ '_id' => 1, 'nodes' => 1 ] ]) as $v) {
	    if (!$dryRun)
		$om->updateOne('WfVersion', [ '_id' => $v->_id ], [ '$set' => [ 'trigger' => \models\Workflow::triggerOf($v->nodes) ] ]);
	    $versions++;
	}
	$workflows = 0;
	$failed = [];
	foreach($om->find('Workflow', [], [ 'projection' => [ '_id' => 1, 'aid' => 1, 'nodes' => 1, 'version' => 1 ] ]) as $wf) {
	    $set = [ 'trigger' => \models\Workflow::triggerOf($wf->nodes) ];
	    //dry run: the versions are not updated yet, their trigger read from their steps
	    $version = $wf->version ? $wf->publishedVersion() : null;
	    if ($version && empty($version->trigger))
		$version->trigger = \models\Workflow::triggerOf($version->nodes);
	    $set['live_trigger'] = \models\Workflow::liveTriggerOf($version);
	    $workflows++;
	    if ($dryRun)
		continue;
	    try {
		$om->updateOne('Workflow', [ '_id' => $wf->_id ], [ '$set' => $set ]);
	    } catch (\Throwable $e) {
		if (!is_array($set['live_trigger']))
		    throw $e;
		$set['live_trigger'] = array_diff_key($set['live_trigger'], [ 'token' => true, 'data' => true ]);
		$om->updateOne('Workflow', [ '_id' => $wf->_id ], [ '$set' => $set ]);
		$failed[] = (string)$wf->_id;
	    }
	}
	$db = \V::app()->mongo->selectDatabase(\models\Workflow::_database());
	$index = in_array('trigger_tokens', iterator_to_array($db->listCollectionNames(), false), true);
	if ($index && !$dryRun)
	    $db->dropCollection('trigger_tokens');
	return ($dryRun ? 'would set ' : 'set ') . "the trigger of {$versions} versions and {$workflows} workflows" . ($index ? ($dryRun ? ', would drop' : ', dropped') . ' trigger_tokens' : '')
	    . ($failed ? '; published token taken by another workflow, left out: ' . implode(', ', $failed) : '');
    }

    //0.99.1001: an account's empty or missing date_format / datetime_format set to the app's format
    protected static function accountDateFormats($dryRun) {
	$accounts = \V::app()->mongo->selectCollection(\models\Account::_database(), \models\Account::_collection());
	$done = [];
	foreach([ 'date_format' => 'app.format.date', 'datetime_format' => 'app.format.datetime' ] as $key => $config) {
	    $filter = [ $key => [ '$in' => [ '', null ] ] ];
	    $n = $dryRun ? $accounts->countDocuments($filter) : $accounts->updateMany($filter, [ '$set' => [ $key => \V::app()->config($config) ] ])->getModifiedCount();
	    $done[] = Format::plural($n, 'account') . ' ' . $key;
	}
	return ($dryRun ? 'would set ' : 'set ') . implode(', ', $done);
    }

    //0.99.1045: a saved view's condition { field, op: eq / ne, value: "" } on a switch / checkbox column of its table: the value the grid showed (Yes: "true")
    protected static function dataViewBooleans($dryRun) {
	$views = \V::app()->mongo->selectCollection(\models\datatable\DataTableView::_database(), \models\datatable\DataTableView::_collection());
	$changed = $conditions = 0;
	foreach($views->find([ 'filter' => [ '$elemMatch' => [ 'op' => [ '$in' => [ 'eq', 'ne' ] ], 'value' => '' ] ] ], [ 'typeMap' => \sys\Mongo::TYPEMAP ]) as $v) {
	    $table = \V::app()->om->findById('DataTableDef', $v['table']);
	    if (!$table)
		continue;
	    $columns = $table->columns();
	    $filter = array_values((array)$v['filter']);
	    $n = 0;
	    foreach($filter as $i => $c) {
		$f = $columns[$c['field'] ?? ''] ?? null;
		if (($f instanceof \sys\fields\Field_switch || $f instanceof \sys\fields\Field_checkbox) && in_array($c['op'] ?? '', [ 'eq', 'ne' ], true) && ($c['value'] ?? null) === '') {
		    $filter[$i]['value'] = 'true';
		    $n++;
		}
	    }
	    if (!$n)
		continue;
	    if (!$dryRun)
		$views->updateOne([ '_id' => $v['_id'] ], [ '$set' => [ 'filter' => $filter ] ]);
	    $changed++;
	    $conditions += $n;
	}
	return ($dryRun ? 'would set ' : 'set ') . Format::plural($conditions, 'condition') . ' in ' . Format::plural($changed, 'view');
    }

    //0.99.985: the collections of the accounts' MCP servers and their open sessions renamed; one whose new name is already there is left as it is (said in the summary)
    protected static function mcpServerCollections($dryRun) {
	$db = \V::app()->mongo->selectDatabase(\models\mcp\McpServerAccess::_database());
	$names = iterator_to_array($db->listCollectionNames(), false);
	$done = [];
	foreach([ 'toolserver_access' => \models\mcp\McpServerAccess::_collection(), 'toolserver_slots' => \models\mcp\McpServerSlot::_collection() ] as $from => $to) {
	    if (!in_array($from, $names, true))
		continue;
	    if (in_array($to, $names, true)) {
		$done[] = "{$from} left as it is: {$to} is already there";
		continue;
	    }
	    if (!$dryRun)
		$db->renameCollection($from, $to);
	    $done[] = "{$from} to {$to}";
	}
	return $done ? ($dryRun ? 'would rename ' : 'renamed ') . implode(', ', $done) : 'nothing to rename';
    }

    //assistant_chats: one per workflow ({ aid, wf, messages: the panel's: { id, role, text, error, unchanged, change { steps, errors, warnings, toFix }, credits, uid, by, at (ISO) } })
    //as a workflow's conversation (its messages as the Assistant's: text parts, a canvas change as an applied canvas part, an error as the answer's error); a workflow that has one
    //already, or is gone, is left out. project_conversations (the plugin's) as they were, their person's messages theirs, Allow changes as the person's. Then both dropped
    protected static function assistantConversations($dryRun) {
	$db = \V::app()->mongo->selectDatabase(\models\assistant\AssistantConversation::_database());
	$names = iterator_to_array($db->listCollectionNames(), false);
	$to = $db->selectCollection(\models\assistant\AssistantConversation::_collection());
	$at = fn($v) => $v instanceof \MongoDB\BSON\UTCDateTime ? $v : new \MongoDB\BSON\UTCDateTime((is_string($v) && ($t = strtotime($v)) ? $t : time()) * 1000);
	$moved = $skipped = $projects = 0;
	if (in_array('assistant_chats', $names, true)) {
	    foreach($db->selectCollection('assistant_chats')->find([], [ 'typeMap' => \sys\Mongo::TYPEMAP ]) as $chat) {
		$wf = $db->selectCollection(\models\Workflow::_collection())->findOne([ '_id' => $chat['wf'] ?? null ], [ 'projection' => [ 'project' => 1, 'name' => 1, 'aid' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]);
		if (!$wf || !($chat['messages'] ?? null) || $to->countDocuments([ 'aid' => $chat['aid'], 'wf' => $chat['wf'] ])) {
		    $skipped++;
		    continue;
		}
		$messages = [];
		foreach((array)$chat['messages'] as $m) {
		    $text = (string)($m['text'] ?? '');
		    $out = [ 'id' => (string)($m['id'] ?? bin2hex(random_bytes(6))), 'role' => ($m['role'] ?? '') === 'user' ? 'user' : 'assistant', 'at' => $at($m['at'] ?? null) ];
		    if ($out['role'] === 'user') {
			$out += [ 'uid' => (string)($m['uid'] ?? ''), 'by' => (string)($m['by'] ?? ''), 'text' => $text, 'mode' => 'ask', 'context' => [] ];
		    } else {
			$out['parts'] = [];
			if (!empty($m['error']))
			    $out['error'] = $text;
			elseif ($text !== '')
			    $out['parts'][] = [ 'type' => 'text', 'text' => $text, 'html' => \util\Markdown::toHtml($text) ];
			if (is_array($m['change'] ?? null))
			    $out['parts'][] = [ 'type' => 'canvas', 'steps' => (int)($m['change']['steps'] ?? 0), 'errors' => (int)($m['change']['errors'] ?? 0),
				'warnings' => (int)($m['change']['warnings'] ?? 0), 'to_fix' => array_values((array)($m['change']['toFix'] ?? [])), 'status' => 'applied' ];
			if (!empty($m['credits']))
			    $out['credits'] = (float)$m['credits'];
		    }
		    $messages[] = $out;
		}
		$now = new \MongoDB\BSON\UTCDateTime();
		if (!$dryRun)
		    $to->insertOne([ 'aid' => $chat['aid'], 'project' => $wf['project'], 'wf' => $chat['wf'], 'title' => (string)($wf['name'] ?? ''), 'state' => 'idle', 'messages' => $messages,
			'integrations' => (object)[], 'seen' => (object)[], 'checkpoints' => [], 'allow' => [], 'created_at' => $chat['created_at'] ?? $now, 'updated_at' => $chat['updated_at'] ?? $now ]);
		$moved++;
	    }
	    if (!$dryRun)
		$db->dropCollection('assistant_chats');
	}
	if (in_array('project_conversations', $names, true)) {
	    foreach($db->selectCollection('project_conversations')->find([], [ 'typeMap' => \sys\Mongo::TYPEMAP ]) as $c) {
		if ($to->countDocuments([ '_id' => $c['_id'] ])) {
		    $skipped++;
		    continue;
		}
		foreach((array)($c['messages'] ?? []) as $i => $m)
		    if (($m['role'] ?? '') === 'user')
			$c['messages'][$i]['uid'] = (string)$c['uid'];
		$c['allow'] = !empty($c['allow_writes']) ? [ $c['uid'] ] : [];
		$c['asker'] = $c['uid'];
		//a conversation left working or waiting by the plugin's job: idle (its job is gone)
		$c['state'] = 'idle';
		unset($c['allow_writes'], $c['pending'], $c['job']);
		if (!$dryRun)
		    $to->insertOne($c);
		$projects++;
	    }
	    if (!$dryRun)
		$db->dropCollection('project_conversations');
	}
	return ($dryRun ? 'would move ' : 'moved ') . "{$moved} workflow conversations and {$projects} project chats" . ($skipped ? ", {$skipped} left out (workflow gone, empty, or already there)" : '')
	    . (array_intersect([ 'assistant_chats', 'project_conversations' ], $names) ? ($dryRun ? '; would drop ' : '; dropped ') . implode(', ', array_intersect([ 'assistant_chats', 'project_conversations' ], $names)) : '');
    }

    //every execution's variables moved to execution_values (one record each, `v:<name>`, whole); the values stored in parts by 0.99.991-0.99.1024 (a variable's, a step's
    //field's) put together again (larger than VALUE_MAX: a note), a running Loop's results and skipped items (its step's results, failures) moved into its variable, its
    //list (items) dropped (evaluated again); stored_values dropped, then every part and their index. One execution at a time, as lazy BSON (a document of up to 16 MB is not
    //decoded: each variable is copied as BSON; a value in parts is written as soon as it is put together). Its records are written before its document changes: a failure is
    //fixed by running it again
    protected static function executionValues($dryRun) {
	$db = \V::app()->mongo->selectDatabase(\models\wf\WfExecution::_database());
	$exes = $db->selectCollection(\models\wf\WfExecution::_collection());
	$values = $db->selectCollection(\models\wf\WfExecutionValue::_collection());
	$filter = [ '$or' => [ [ 'variables' => [ '$exists' => true ] ], [ 'stored_values' => [ '$exists' => true ] ] ] ];
	if ($dryRun)
	    return 'would move the variables of ' . $exes->countDocuments($filter) . ' executions, then remove ' . $values->countDocuments([ 'path' => [ '$exists' => true ] ]) . ' parts';
	$max = \models\wf\WfExecution::VALUE_MAX;
	$note = fn($bytes) => '(removed: ' . number_format($bytes / 1048576, 1) . ' MB, at most ' . number_format($max / 1048576) . ' MB)';
	//a marker of a value in parts ([ __parts => [ [ id, n, bytes, sub ] ], type, bytes, list, n ]) as PHP, else null
	$marker = function($x) {
	    if ($x instanceof \MongoDB\BSON\Document)
		$x = $x->has('__parts') ? $x->toPHP(\sys\Mongo::TYPEMAP) : null;
	    return is_array($x) && is_array($x['__parts'] ?? null) && isset($x['type']) && count($x) == 5 ? $x : null;
	};
	//its value from its parts (a nested marker's too: an item larger than a part); a missing part: a note
	$assemble = function(array $m) use (&$assemble, $values, $marker) {
	    $read = [];
	    foreach($values->find([ '_id' => [ '$in' => array_column($m['__parts'], 'id') ] ], [ 'typeMap' => \sys\Mongo::TYPEMAP ]) as $d)
		$read[(string)$d['_id']] = $d['v'] ?? null;
	    $v = $m['type'] === 'string' ? '' : [];
	    foreach($m['__parts'] as $p) {
		$pv = $read[(string)$p['id']] ?? null;
		if ($pv === null)
		    return '(the stored value is missing)';
		if ($m['type'] === 'string') {
		    $v .= (string)$pv;
		    continue;
		}
		foreach((array)$pv as $k => $x) {
		    $x = $marker($x) ? $assemble($x) : $x;
		    if ($m['type'] === 'list')
			$v[] = $x;
		    else
			$v[$k] = $x;
		}
	    }
	    return $v;
	};
	$ids = array_column(iterator_to_array($exes->find($filter, [ 'projection' => [ '_id' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]), false), '_id');
	$moved = $records = 0;
	foreach($ids as $id) {
	    $doc = $exes->findOne([ '_id' => $id ], [ 'projection' => [ 'aid' => 1, 'variables' => 1, 'nodes' => 1 ], 'typeMap' => [ 'root' => 'bson' ] ]);
	    if (!$doc)
		continue;
	    $aid = $doc->has('aid') ? $doc->get('aid') : null;
	    $record = fn($name, $v) => [ 'execution' => $id, 'aid' => $aid, 'key' => 'v:' . $name, 'v' => $v ];
	    $ops = [];
	    $vars = $doc->has('variables') ? $doc->get('variables') : null;
	    foreach($vars instanceof \MongoDB\BSON\Document ? $vars : [] as $name => $x) {
		//one in parts: put together and written at once (not kept: a few of them would not fit in memory)
		if ($m = $marker($x)) {
		    $values->replaceOne([ 'execution' => $id, 'key' => 'v:' . $name ], $record($name, (int)$m['bytes'] > $max ? $note((int)$m['bytes']) : $assemble($m)), [ 'upsert' => true ]);
		    $records++;
		    continue;
		}
		$ops[] = [ 'replaceOne' => [ [ 'execution' => $id, 'key' => 'v:' . $name ], $record($name, $x), [ 'upsert' => true ] ] ];
	    }
	    //the steps: their fields in parts put together, a Loop's results / failures into its variable, its items dropped
	    $set = $unset = [];
	    $nodes = $doc->has('nodes') ? $doc->get('nodes') : null;
	    foreach($nodes instanceof \MongoDB\BSON\Document ? $nodes : [] as $wfid => $node) {
		if (!$node instanceof \MongoDB\BSON\Document)
		    continue;
		$fields = [];
		foreach($node as $k => $x) {
		    if (in_array($k, [ 'results', 'failures', 'items' ], true) || $marker($x))
			$fields[$k] = ($m = $marker($x)) ? ((int)$m['bytes'] > $max ? $note((int)$m['bytes']) : $assemble($m)) : $x;
		}
		$loop = $node->has('fqname') && $node->get('fqname') === 'core::loop';
		foreach($fields as $k => $v) {
		    if ($loop && in_array($k, [ 'results', 'failures', 'items' ], true))
			$unset["nodes.{$wfid}.{$k}"] = '';
		    else
			$set["nodes.{$wfid}.{$k}"] = $v instanceof \MongoDB\BSON\Document || $v instanceof \MongoDB\BSON\PackedArray ? $v->toPHP(\sys\Mongo::TYPEMAP) : $v;
		}
		if ($loop && $node->has('active') && $node->get('active') && ($node->has('results') || $node->has('failures'))) {
		    $config = $node->has('config') && $node->get('config') instanceof \MongoDB\BSON\Document ? $node->get('config')->toPHP(\sys\Mongo::TYPEMAP) : [];
		    $plain = fn($v) => $v instanceof \MongoDB\BSON\Document || $v instanceof \MongoDB\BSON\PackedArray ? $v->toPHP(\sys\Mongo::TYPEMAP) : $v;
		    $name = (string)($config['variable'] ?? 'loop') ?: 'loop';
		    $ops[] = [ 'replaceOne' => [ [ 'execution' => $id, 'key' => 'v:' . $name ], $record($name, [ 'count' => max(0, (int)($node->has('index') ? $node->get('index') : 0)),
			'results' => is_array($r = $plain($fields['results'] ?? null)) ? array_values($r) : [], 'errors' => is_array($f = $plain($fields['failures'] ?? null)) ? array_values($f) : [] ]),
			[ 'upsert' => true ] ] ];
		}
	    }
	    if ($ops)
		$values->bulkWrite($ops, [ 'ordered' => true ]);
	    $update = [ '$unset' => $unset + [ 'variables' => '', 'stored_values' => '', 'step_parts' => '' ] ];
	    if ($set)
		$update['$set'] = $set;
	    $exes->updateOne([ '_id' => $id ], $update);
	    $moved++;
	    $records += count($ops);
	    unset($doc, $vars, $nodes, $ops, $set);
	}
	//every part is put together now
	$parts = $values->deleteMany([ 'path' => [ '$exists' => true ] ])->getDeletedCount();
	foreach($values->listIndexes() as $index) {
	    if ($index->getName() === 'execution_1_path_1')
		$values->dropIndex('execution_1_path_1');
	}
	return "moved the variables of {$moved} executions ({$records} records), removed {$parts} parts";
    }

    //every execution's log (`log`: [ [ ts, node, message ], ... ]) moved to execution_messages, a record per line in its order (the _id of each made from its time and its
    //position), each line cut at WfExecutionMessage::MESSAGE_MAX characters, log_n their count; `log` dropped. Its lines are written before its document changes (one there already is
    //skipped): a failure is fixed by running it again
    protected static function executionMessages($dryRun) {
	$exes = \V::app()->mongo->selectCollection(\models\wf\WfExecution::_database(), \models\wf\WfExecution::_collection());
	$filter = [ 'log' => [ '$exists' => true ] ];
	if ($dryRun)
	    return 'would move the logs of ' . $exes->countDocuments($filter) . ' executions';
	$moved = $lines = 0;
	foreach(array_column(iterator_to_array($exes->find($filter, [ 'projection' => [ '_id' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]), false), '_id') as $id) {
	    $doc = $exes->findOne([ '_id' => $id ], [ 'projection' => [ 'aid' => 1, 'log' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]);
	    if (!$doc)
		continue;
	    $out = [];
	    foreach(array_values(is_array($doc['log'] ?? null) ? $doc['log'] : []) as $i => $l) {
		$ts = ($l['ts'] ?? null) instanceof \MongoDB\BSON\UTCDateTime ? $l['ts'] : new \MongoDB\BSON\UTCDateTime();
		//the time, then the execution's id's last bytes and the position: in order, the same for a run again
		$oid = new \MongoDB\BSON\ObjectId(sprintf('%08x', intdiv((int)(string)$ts, 1000)) . substr((string)$id, 16, 2) . sprintf('%014x', $i));
		$out[] = [ '_id' => $oid, 'execution' => $id, 'aid' => $doc['aid'] ?? null, 'ts' => $ts ] + \models\wf\WfExecutionMessage::line($l['node'] ?? null, $l['message'] ?? '');
	    }
	    \models\wf\WfExecutionMessage::insert($out);
	    $exes->updateOne([ '_id' => $id ], [ '$set' => [ 'log_n' => count($out) ], '$unset' => [ 'log' => '' ] ]);
	    $moved++;
	    $lines += count($out);
	}
	return "moved the logs of {$moved} executions ({$lines} lines)";
    }

    //CLD: 2026-12-22T12:00:00+02:00: `shared` set on every project conversation without one: true when the person who started it may change the project's workflows (Workflow::update), as a new one
    protected static function sharedConversations($dryRun) {
	$om = \V::app()->om;
	$shared = $private = 0;
	$projects = [];
	foreach($om->find('AssistantConversation', [ 'wf' => null, 'shared' => null ], [ 'arrays' => true, 'projection' => [ '_id' => 1, 'aid' => 1, 'project' => 1, 'uid' => 1 ] ]) as $c) {
	    $id = (string)($c['project'] ?? '');
	    if (!array_key_exists($id, $projects))
		$projects[$id] = $om->findById('Project', $id);
	    $is = $projects[$id] && (string)$projects[$id]->aid === (string)$c['aid'] && $projects[$id]->checkAccess($c['uid'] ?? null, 'Workflow::update');
	    $is ? $shared++ : $private++;
	    if (!$dryRun)
		$om->updateOne('AssistantConversation', [ '_id' => $c['_id'], 'aid' => $c['aid'] ], [ '$set' => [ 'shared' => (bool)$is ] ]);
	}
	return ($dryRun ? 'would share' : 'shared') . " {$shared} conversations, {$private} left to their person";
    }

    //CLD: 2026-12-27T14:24:06+02:00: the passwords (temporary ones too) of the users linked to a directory, in the accounts whose LDAP sign-in is on: they sign in with the directory only. Where it is
    //off the linked users may sign in with a password here: theirs stay
    protected static function ldapPasswords($dryRun) {
	$db = \V::app()->mongo->selectDatabase(\models\LdapLink::_database());
	$users = \V::app()->mongo->selectCollection(\models\User::_database(), \models\User::_collection());
	$n = 0;
	foreach($db->selectCollection('ldap_settings')->distinct('aid', [ 'enabled' => true ]) as $aid) {
	    $linked = $db->selectCollection(\models\LdapLink::_collection())->distinct('user', [ 'aid' => $aid ]);
	    $filter = [ 'aid' => $aid, '_id' => [ '$in' => $linked ], '$or' => [ [ 'password' => [ '$nin' => [ null, '' ] ] ], [ 'must_change_password' => true ] ] ];
	    $n += $dryRun ? $users->countDocuments($filter) : $users->updateMany($filter, [ '$unset' => [ 'password' => '', 'must_change_password' => '' ] ])->getModifiedCount();
	}
	return ($dryRun ? 'would remove ' : 'removed ') . Format::plural($n, 'password');
    }

    //CLD: 2026-12-27T20:36:04+02:00: the client id, secret and tenant stored in the Google / Microsoft credentials removed where the installation's app (app.env) is the same one (and tenant), or
    //where there is no sign-in to keep. The others go on with theirs until their next Connect (their tokens work with that app only)
    protected static function installationApps($dryRun) {
	$om = \V::app()->om;
	$credentials = \V::app()->mongo->selectCollection(\models\Credential::_database(), \models\Credential::_collection());
	$tenant = fn($t) => strtolower(trim((string)$t)) ?: 'common';
	$same = $never = $old = 0;
	foreach($om->getVariants('Credential') as $name => $class) {
	    if (!$class::isOAuth() || !$class::$oauthApp)
		continue;
	    $app = $class::envApp();
	    foreach($credentials->find([ '__variant' => $name ], [ 'projection' => [ 'clientId' => 1, 'tenant' => 1, 'refresh_token' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]) as $c) {
		$drop = [ 'app' => '' ];
		$set = [];
		if ((string)($c['clientId'] ?? '') !== '') {
		    if (empty($c['refresh_token']))
			$never++;
		    elseif ($app && trim((string)$c['clientId']) === $app['id'] && $tenant($c['tenant'] ?? '') === $tenant($app['tenant'])) {
			$same++;
			$set = [ '$set' => [ 'appClientId' => $app['id'] ] ];
		    } else {
			$old++;
			$drop = null;
		    }
		    if ($drop)
			$drop += [ 'clientId' => '', 'clientSecret' => '', 'tenant' => '' ];
		}
		if (!$dryRun)
		    $credentials->updateOne([ '_id' => $c['_id'] ], $set + [ '$unset' => $drop ?? [ 'app' => '' ] ]);
	    }
	}
	return ($dryRun ? 'would move ' : 'moved ') . Format::plural($same, 'credential') . " with the installation's app, {$never} never connected; {$old} go on with an app of their own until the next Connect";
    }

    //CLD: 2026-12-29T12:00:00+02:00: the providers' apps set in app.env copied to each account that has none, so that its credentials stay connected. With the MultiTenant plugin
    //they stay in app.env
    protected static function accountOAuthApps($dryRun) {
	if (!\models\OAuthApp::ofAccount())
	    return 'nothing to copy: with the MultiTenant plugin the apps are those of app.env';
	$om = \V::app()->om;
	$n = 0;
	foreach(\models\OAuthApp::providers() as $provider => $p) {
	    $app = reset($p['types'])::envApp();
	    if (!$app)
		continue;
	    foreach($om->find('Account', []) as $account) {
		if (\models\OAuthApp::find($account->_id, $provider))
		    continue;
		$n++;
		if ($dryRun)
		    continue;
		$o = $om->create('OAuthApp', [ 'aid' => $account->_id, 'provider' => $provider, 'clientId' => $app['id'], 'clientSecret' => $app['secret'],
		    'settings' => array_diff_key($app, [ 'id' => 1, 'secret' => 1 ]) ]);
		if (!$o->validates() || !$o->save())
		    throw new \RuntimeException("the {$p['label']} app of account {$account->_id} was not saved: " . JSON::encode($o->errors()));
	    }
	}
	return ($dryRun ? 'would copy ' : 'copied ') . Format::plural($n, 'app') . ' to the accounts\' settings';
    }

    //CLD: 2027-01-02T15:00:00Z: each saved conversation made a RunFile with the account and project of its execution; one whose execution is gone is left (nothing reads it)
    protected static function approvalFiles($dryRun) {
	$om = \V::app()->om;
	$n = $left = 0;
	foreach($om->find('FileEntry', [ 'metadata.kind' => \models\node\NodeAppAi::APPROVAL_KIND, '__variant' => [ '$ne' => 'RunFile' ] ], [ 'arrays' => true, 'projection' => [ 'metadata' => 1 ] ]) as $f) {
	    $id = (string)($f['metadata']['execution'] ?? '');
	    $exe = Validator::rule('oid', $id) ? $om->findOne('WfExecution', [ '_id' => $id ], [ 'projection' => [ 'aid' => 1, 'project' => 1 ] ]) : null;
	    if (!$exe) {
		$left++;
		continue;
	    }
	    $n++;
	    if (!$dryRun)
		$om->updateOne('FileEntry', [ '_id' => $f['_id'] ], [ '$set' => [ '__variant' => 'RunFile', 'metadata.aid' => $exe->aid, 'metadata.project' => $exe->project ] ]);
	}
	return ($dryRun ? 'would change ' : 'changed ') . Format::plural($n, 'conversation') . ($left ? "; {$left} without an execution left as they are" : '');
    }
}
