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
	//CLD: 2026-11-30T12:00:00Z: the executions' large values in collection execution_values (models\wf\WfExecutionValue), not in GridFS: moved, then the bucket dropped
	[ 'id' => 'executionValuesBucket', 'version' => '0.99.991', 'label' => 'the executions\' large values moved from GridFS bucket execution_values into collection execution_values, the bucket dropped', 'method' => 'executionValuesBucket' ],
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

    //CLD: 2026-11-30T19:00:00Z: the executions with files in the GridFS bucket (metadata.execution): each value in a file (its marker [ __stored => file id, bytes, list, n ] in
    //`variables` or a step's field in `nodes`) written as parts (WfExecutionValue::write) and its marker replaced, the file ids in stored_values replaced by the parts' ids; a file
    //that is missing: a note in its place (as the reads did). The places of an execution's old markers are found by the database (markerPaths) and only those fields are read and
    //set: an execution's document is never read whole (one of up to 16 MB, with its values decoded, ran out of memory), one value is in memory at a time. Through the collection (no
    //model: not read lazily, not in the logs). The bucket is dropped once every execution is done; a failure leaves it (the migration run again moves the rest: the executions moved
    //have no old marker left; parts written for an execution not updated go with the sweep)
    protected static function executionValuesBucket($dryRun) {
	$db = \V::app()->mongo->selectDatabase(\models\wf\WfExecution::_database());
	$names = iterator_to_array($db->listCollectionNames(), false);
	if (!in_array('execution_values.files', $names, true) && !in_array('execution_values.chunks', $names, true))
	    return 'nothing to move or drop';
	$bucket = $db->selectGridFSBucket([ 'bucketName' => 'execution_values' ]);
	$files = $db->selectCollection('execution_values.files');
	$executionsColl = $db->selectCollection(\models\wf\WfExecution::_collection());
	$old = fn($v) => is_array($v) && count($v) == 4 && ($v['__stored'] ?? null) instanceof \MongoDB\BSON\ObjectId;
	//the value of an old marker: [ value, its size as BSON ], null when the file is missing; a dry run only looks for the file
	$read = function($m) use ($bucket, $files, $dryRun) {
	    if ($dryRun)
		return $files->countDocuments([ '_id' => $m['__stored'] ]) ? [ null, 0 ] : null;
	    try {
		$bson = stream_get_contents($bucket->openDownloadStream($m['__stored']));
	    } catch (\MongoDB\GridFS\Exception\FileNotFoundException $e) {
		return null;
	    }
	    //CLD: 2026-11-30T20:00:00Z: not decoded: a list or a map as a lazy PackedArray / Document (WfExecutionValue::write decodes one item at a time; a 56 MB map decoded
	    //whole needed more than 1 GB)
	    $bytes = strlen($bson);
	    $v = \MongoDB\BSON\Document::fromBSON($bson)->get('v');
	    unset($bson);
	    return [ $v, $bytes ];
	};

	$eids = array_values(array_filter($files->distinct('metadata.execution'), fn($id) => $id instanceof \MongoDB\BSON\ObjectId));
	$executions = 0;
	$values = 0;
	$missing = 0;
	$failed = [];
	foreach($eids as $eid) {
	    gc_collect_cycles();
	    $written = [];
	    try {
		$places = self::markerPaths($executionsColl, $eid);
		if (!$places)
		    continue;
		$exe = $executionsColl->findOne([ '_id' => $eid ], [ 'projection' => [ 'aid' => 1, 'stored_values' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]);
		if ($exe === null)
		    continue;
		$owner = (object)[ '_id' => $eid, 'aid' => $exe['aid'] ?? null ];
		$set = [];
		$dropIds = [];
		$newIds = [];
		$found = 0;
		foreach($places as [ $field, $path ]) {
		    //the field alone (dotted: variables.<name>, nodes.<wfid>.<field>)
		    $d = $executionsColl->findOne([ '_id' => $eid ], [ 'projection' => [ $field => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]);
		    $m = $d;
		    foreach(explode('.', $field) as $k)
			$m = is_array($m) && array_key_exists($k, $m) ? $m[$k] : null;
		    unset($d);
		    if (!$old($m))
			continue;
		    $found++;
		    $values++;
		    $dropIds[] = (string)$m['__stored'];
		    $r = $read($m);
		    if ($r === null) {
			$missing++;
			$set[$field] = '(the stored value is missing)';
			continue;
		    }
		    if ($dryRun)
			continue;
		    $replaced = [];
		    $w = \models\wf\WfExecutionValue::write($owner, $path, $r[0], null, $written, $replaced);
		    unset($r);
		    $set[$field] = $w['marker'];
		    array_push($newIds, ...\models\wf\WfExecutionValue::ids($w['parts']));
		}
		if (!$found)
		    continue;
		$executions++;
		if ($dryRun)
		    continue;
		//stored_values: the files' ids replaced by the parts' ids (those of values stored apart already kept)
		$drop = array_flip($dropIds);
		$keep = array_values(array_filter((array)($exe['stored_values'] ?? []), fn($id) => !isset($drop[(string)$id])));
		$set['stored_values'] = array_merge($keep, $newIds);
		$executionsColl->updateOne([ '_id' => $eid ], [ '$set' => $set ]);
	    } catch (\Throwable $e) {
		\models\wf\WfExecutionValue::remove($written);
		$failed[] = (string)$eid . ': ' . $e->getMessage();
	    }
	}
	$summary = ($dryRun ? 'would move ' : 'moved ') . "{$values} value(s) of {$executions} execution(s)" . ($missing ? " ({$missing} file(s) missing: a note in their place)" : '');
	if ($failed)
	    throw new \RuntimeException($summary . '; not moved, the bucket kept: ' . implode('; ', array_slice($failed, 0, 5)) . (count($failed) > 5 ? ' (' . count($failed) . ' executions)' : ''));
	if (!$dryRun) {
	    foreach([ 'execution_values.files', 'execution_values.chunks' ] as $name) {
		if (in_array($name, $names, true))
		    $db->dropCollection($name);
	    }
	}
	return $summary . ($dryRun ? '; would drop the bucket' : '; the bucket dropped');
    }

    //the places of execution $eid's old markers (a value whose __stored is an ObjectId), found by the database, its document not read: [ [ dotted field, path as WfExecution
    //names it ], ... ] (variables.<name> ['v', name]; nodes.<wfid>.<field> ['n', wfid, field])
    protected static function markerPaths($coll, $eid) {
	$isMarker = fn($var) => [ '$eq' => [ [ '$type' => "\$\${$var}.v.__stored" ], 'objectId' ] ];
	$asObject = fn($expr) => [ '$cond' => [ [ '$eq' => [ [ '$type' => $expr ], 'object' ] ], [ '$objectToArray' => $expr ], [] ] ];
	$res = $coll->aggregate([
	    [ '$match' => [ '_id' => $eid ] ],
	    [ '$project' => [
		'_id' => 0,
		'v' => [ '$map' => [ 'input' => [ '$filter' => [ 'input' => $asObject('$variables'), 'as' => 'e', 'cond' => $isMarker('e') ] ], 'as' => 'e', 'in' => '$$e.k' ] ],
		'n' => [ '$reduce' => [ 'input' => $asObject('$nodes'), 'initialValue' => [], 'in' => [ '$concatArrays' => [ '$$value', [ '$map' => [
		    'input' => [ '$filter' => [ 'input' => $asObject('$$this.v'), 'as' => 'f', 'cond' => $isMarker('f') ] ], 'as' => 'f', 'in' => [ '$$this.k', '$$f.k' ] ] ] ] ] ] ],
	    ] ],
	], [ 'typeMap' => \sys\Mongo::TYPEMAP ])->toArray();
	$out = [];
	foreach((array)($res[0]['v'] ?? []) as $name)
	    $out[] = [ 'variables.' . $name, json_encode([ 'v', (string)$name ]) ];
	foreach((array)($res[0]['n'] ?? []) as [ $wfid, $k ])
	    $out[] = [ "nodes.{$wfid}.{$k}", json_encode([ 'n', (string)$wfid, (string)$k ]) ];
	return $out;
    }
}
