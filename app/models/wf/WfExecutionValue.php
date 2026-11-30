<?php

namespace models\wf;

/*
    CLD: 2026-11-30T12:00:00Z: an execution's large value, stored apart from it: a variable or a step's field larger than WfExecution::STORE_VALUE_MIN (an execution is one
    document, at most 16 MB, loaded and saved whole, often). A value is one or more parts, each a document { execution, aid, path, v }; the execution's document keeps a marker
    in the value's place: [ '__parts' => [ [ id, n, bytes ], ... ], 'type' => list | map | string, 'bytes', 'list', 'n' ] (WfExecution::storeValue).

	a list            in parts of at most PART_BYTES (n: its items): a list changed at its end (a Loop's results, appended each pass) keeps its unchanged parts
	                  but the last, so a save writes the last part and what follows, not the whole list
	a map, a string   one part, or, larger than SINGLE_MAX, parts of PART_BYTES (a map's entries, a string's bytes cut at a character)

    A changed part is a new document (a new id), the replaced ones are deleted after the execution's save: the execution's document always names the parts of the values it
    was saved with (a run continued after a restart starts from one state). The parts are written and deleted through the collection, not save(): never in the audit or
    execution logs. Read as arrays (read). They go with their execution (WfExecution::beforeDelete: by `execution`); sweep() removes those no execution names (a save that
    did not complete, replaced ones whose process ended before deleting them).
*/

class WfExecutionValue extends \sys\BaseModel {
    protected static $collection = 'execution_values';

    public static $indexes = [
	[ [ 'execution' => 1, '_id' => 1 ], [] ],
    ];

    //the size of a list's parts, a map's or a string's above SINGLE_MAX (bytes, as BSON)
    const PART_BYTES = 1048576;
    //a map or a string up to this size is one part (bytes, as BSON; a document is at most 16 MB)
    const SINGLE_MAX = 15728640;
    //a part older than this (s) that its execution does not name (stored_values) is removed by sweep (younger: a save may be going on)
    const SWEEP_AGE = 3600;

    public function getSchema() {
	return array_merge([
	    [ 'key' => 'execution', 'type' => 'object', 'object' => 'WfExecution', 'label' => 'Execution', 'help' => false ],
	    [ 'key' => 'path', 'type' => 'text', 'label' => 'Path', 'help' => false ],
	    [ 'key' => 'v', 'type' => 'array', 'label' => 'Value', 'help' => false ],
	], $this->getSystemSchema());
    }

    private static function coll() {
	return \V::app()->mongo->selectCollection(static::_database(), static::_collection());
    }

    //the size of $v as BSON (bytes)
    public static function size($v) {
	return strlen((string)\MongoDB\BSON\Document::fromPHP([ 'v' => $v ]));
    }

    //value $v (a list, a map or a string) of execution $exe at $path written: [ parts => [ [ id, n, bytes ], ... ], type, bytes, marker ]. $have: the stored entry it replaces
    //([ parts, type, v ]: unchanged parts of a list are kept), $bytes: its size when known. The ids written are added to $written, those replaced to $replaced
    public static function write($exe, $path, $v, $have, $bytes, array &$written, array &$replaced) {
	$type = is_string($v) ? 'string' : (array_is_list($v) ? 'list' : 'map');
	$parts = [];
	$from = 0;
	$old = is_array($have['parts'] ?? null) ? $have['parts'] : [];
	//a list: its parts up to the one before the last kept while their items are those stored (=== : immediate for items not written since)
	if ($type === 'list' && ($have['type'] ?? null) === 'list' && is_array($have['v'] ?? null)) {
	    foreach(array_slice($old, 0, -1) as $p) {
		if (count($v) < $from + $p['n'] || array_slice($v, $from, $p['n']) !== array_slice($have['v'], $from, $p['n']))
		    break;
		$parts[] = $p;
		$from += $p['n'];
	    }
	}
	$kept = array_flip(array_map(fn($p) => (string)$p['id'], $parts));
	foreach($old as $p) {
	    if (!isset($kept[(string)$p['id']]))
		$replaced[] = $p['id'];
	}

	//the new parts: [ v, n, bytes ]
	$new = [];
	if ($type === 'list') {
	    $cur = [];
	    $curBytes = 0;
	    foreach(array_slice($v, $from) as $item) {
		$b = self::size($item);
		if ($cur && $curBytes + $b > self::PART_BYTES) {
		    $new[] = [ $cur, count($cur), $curBytes ];
		    $cur = [];
		    $curBytes = 0;
		}
		$cur[] = $item;
		$curBytes += $b;
	    }
	    if ($cur)
		$new[] = [ $cur, count($cur), $curBytes ];
	} else {
	    $bytes = $bytes ?? self::size($v);
	    if ($bytes <= self::SINGLE_MAX)
		$new[] = [ $v, $type === 'map' ? count($v) : null, $bytes ];
	    elseif ($type === 'string') {
		for($i = 0, $len = strlen($v); $i < $len; $i += strlen($cut)) {
		    $cut = mb_strcut($v, $i, self::PART_BYTES, 'UTF-8');
		    if ($cut === '')
			$cut = substr($v, $i, self::PART_BYTES);
		    $new[] = [ $cut, null, strlen($cut) ];
		}
	    } else {
		$cur = [];
		$curBytes = 0;
		foreach($v as $k => $x) {
		    $b = self::size($x) + strlen((string)$k);
		    if ($cur && $curBytes + $b > self::PART_BYTES) {
			$new[] = [ $cur, count($cur), $curBytes ];
			$cur = [];
			$curBytes = 0;
		    }
		    $cur[$k] = $x;
		    $curBytes += $b;
		}
		if ($cur)
		    $new[] = [ $cur, count($cur), $curBytes ];
	    }
	}

	//CLD: 2026-11-30T18:00:00Z: each part inserted on its own (a value of tens of MB is not encoded in one batch)
	$coll = self::coll();
	while ($new) {
	    [ $pv, $n, $b ] = array_shift($new);
	    $id = new \MongoDB\BSON\ObjectId();
	    //a map's part keeps its keys as an object (a part of numeric keys would be stored as a list)
	    $coll->insertOne([ '_id' => $id, 'execution' => $exe->_id, 'aid' => $exe->aid, 'path' => (string)$path, 'v' => $type === 'map' ? (object)$pv : $pv ]);
	    $parts[] = [ 'id' => $id, 'n' => $n, 'bytes' => $b ];
	    $written[] = $id;
	}
	$total = array_sum(array_column($parts, 'bytes'));
	//the marker the execution's document keeps in the value's place (WfExecution::isStored)
	$marker = [ '__parts' => $parts, 'type' => $type, 'bytes' => $total, 'list' => is_array($v) ? array_is_list($v) : null, 'n' => is_array($v) ? count($v) : null ];
	return [ 'parts' => $parts, 'type' => $type, 'bytes' => $total, 'marker' => $marker ];
    }

    //the parts $ids: id => v (missing ones left out)
    public static function read(array $ids) {
	$out = [];
	if (!$ids)
	    return $out;
	foreach(\V::app()->om->find('WfExecutionValue', [ '_id' => [ '$in' => array_values($ids) ] ], [ 'arrays' => true, 'projection' => [ 'v' => 1 ] ]) as $d)
	    $out[(string)$d['_id']] = $d['v'] ?? null;
	return $out;
    }

    //the value of marker $m from the parts read ($values: id => v; read() when null). $limit: a list's first items only (the parts holding them are read). A missing part: a note
    public static function assemble(array $m, ?array $values = null, $limit = null) {
	$parts = $m['__parts'];
	if ($limit !== null && $m['type'] === 'list') {
	    $need = [];
	    $n = 0;
	    foreach($parts as $p) {
		if ($n >= $limit)
		    break;
		$need[] = $p;
		$n += (int)$p['n'];
	    }
	    $parts = $need;
	}
	$values = $values ?? self::read(array_column($parts, 'id'));
	$v = $m['type'] === 'string' ? '' : [];
	foreach($parts as $p) {
	    $pv = $values[(string)$p['id']] ?? null;
	    if ($pv === null)
		return '(the stored value is missing)';
	    if ($m['type'] === 'string')
		$v .= (string)$pv;
	    elseif ($m['type'] === 'list')
		array_push($v, ...array_values((array)$pv));
	    else
		$v += (array)$pv;
	}
	return $v;
    }

    public static function remove(array $ids) {
	if ($ids)
	    self::coll()->deleteMany([ '_id' => [ '$in' => array_values($ids) ] ]);
    }

    //every part of execution $eid
    public static function removeFor($eid) {
	if (!empty($eid))
	    self::coll()->deleteMany([ 'execution' => $eid ]);
    }

    //the parts no execution names (the daemon, every 2 hours): older than SWEEP_AGE, of a deleted execution or not in their execution's stored_values. Read in the order of
    //the index (execution); returns the count removed
    public static function sweep() {
	$before = new \MongoDB\BSON\ObjectId(sprintf('%08x', time() - self::SWEEP_AGE) . '0000000000000000');
	$cursor = self::coll()->find([ '_id' => [ '$lt' => $before ] ], [ 'projection' => [ '_id' => 1, 'execution' => 1 ], 'sort' => [ 'execution' => 1, '_id' => 1 ],
	    'typeMap' => \sys\Mongo::TYPEMAP ]);
	$removed = [];
	$exe = false;
	$used = [];
	foreach($cursor as $d) {
	    $eid = $d['execution'] ?? null;
	    if ($exe === false || (string)$eid !== (string)$exe) {
		$exe = $eid;
		$doc = $eid instanceof \MongoDB\BSON\ObjectId ? \V::app()->om->findOne('WfExecution', [ '_id' => $eid ], [ 'arrays' => true, 'projection' => [ 'stored_values' => 1 ] ]) : null;
		$used = array_flip(array_map('strval', is_array($doc['stored_values'] ?? null) ? $doc['stored_values'] : []));
	    }
	    if (!isset($used[(string)$d['_id']]))
		$removed[] = $d['_id'];
	    if (count($removed) >= 500) {
		self::remove($removed);
		$total = ($total ?? 0) + count($removed);
		$removed = [];
	    }
	}
	self::remove($removed);
	return ($total ?? 0) + count($removed);
    }
}
