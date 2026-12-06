<?php

/*
    the changes of the stored data that a version of the app needs (a function renamed in the expressions, a setting moved, ...), run once per
    database by `../v sys::migrate` (SysCommand::migrate; deploy.sh runs it after the indexes, before the restart). Each migration has an id, the app's version that needs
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
}
