<?php

namespace models\wf;

/*
    CLD: 2026-11-30T20:00:00Z: an execution's large value, stored apart from it: a variable or a step's field larger than WfExecution::STORE_VALUE_MIN (an execution is one
    document, at most 16 MB, loaded and saved whole, often). A value is one or more parts, each a document { execution, aid, path, v }; the execution's document keeps a marker
    in the value's place: [ '__parts' => [ [ id, n, bytes, sub ], ... ], 'type' => list | map | string, 'bytes', 'list', 'n' ] (WfExecution::storeValue).

	a list, a map     in parts of at most PART_BYTES (n: their items); an item larger than a part is a value of its own (its parts), a nested marker in its place and
	                  its parts' ids in the part's `sub` (a map of 3 entries, one of 50 MB). A list changed at its end (a Loop's results, appended each pass) keeps
	                  its unchanged parts but the last, so a save writes the last part and what follows, not the whole list
	a string          one part, or, larger than SINGLE_MAX, parts of PART_BYTES (cut at a character)

    A changed part is a new document (a new id), the replaced ones (and their nested parts) are deleted after the execution's save: the execution's document always names the
    parts of the values it was saved with (a run continued after a restart starts from one state). The parts are written and deleted through the collection, not save(): never
    in the audit or execution logs. Read as arrays (read, assemble: the nested values too). A value can be written from BSON not decoded (a lazy Document / PackedArray: the
    migration from GridFS), one item decoded at a time. They go with their execution (WfExecution::beforeDelete: by `execution`); sweep() removes those no execution names (a
    save that did not complete, replaced ones whose process ended before deleting them).
*/

class WfExecutionValue extends \sys\BaseModel {
    protected static $collection = 'execution_values';

    public static $indexes = [
	[ [ 'execution' => 1, '_id' => 1 ], [] ],
    ];

    //the size of a list's or a map's parts, a string's above SINGLE_MAX (bytes, as BSON)
    const PART_BYTES = 1048576;
    //a string up to this size is one part (bytes; a document is at most 16 MB)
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

    //CLD: 2026-11-30T20:00:00Z: the size of $v as BSON (bytes); a lazy value (a Document or PackedArray read from BSON, not decoded: the migration) by its own BSON
    public static function size($v) {
	if ($v instanceof \MongoDB\BSON\Document || $v instanceof \MongoDB\BSON\PackedArray)
	    return strlen((string)$v) + 16;
	return strlen((string)\MongoDB\BSON\Document::fromPHP([ 'v' => $v ]));
    }

    //a lazy value decoded (a PHP value as it is)
    private static function php($v) {
	return $v instanceof \MongoDB\BSON\Document || $v instanceof \MongoDB\BSON\PackedArray ? $v->toPHP(\sys\Mongo::TYPEMAP) : $v;
    }

    //the type of $v as stored: list, map (a PHP array, or a lazy PackedArray / Document), string
    private static function typeOf($v) {
	if ($v instanceof \MongoDB\BSON\PackedArray)
	    return 'list';
	if ($v instanceof \MongoDB\BSON\Document)
	    return 'map';
	return is_string($v) ? 'string' : (array_is_list($v) ? 'list' : 'map');
    }

    //every part id of $parts, those of the nested values too (sub)
    public static function ids(array $parts) {
	$ids = [];
	foreach($parts as $p) {
	    $ids[] = $p['id'];
	    array_push($ids, ...(is_array($p['sub'] ?? null) ? $p['sub'] : []));
	}
	return $ids;
    }

    //value $v (a list, a map or a string; PHP or lazy) of execution $exe at $path written: [ parts => [ [ id, n, bytes, sub ], ... ], type, bytes, marker ]. $have: the stored
    //entry it replaces ([ parts, type, v ]: unchanged parts of a list are kept). The ids written are added to $written, those replaced to $replaced
    public static function write($exe, $path, $v, $have, array &$written, array &$replaced) {
	$type = self::typeOf($v);
	$parts = [];
	$from = 0;
	$old = is_array($have['parts'] ?? null) ? $have['parts'] : [];
	//a list: its parts up to the one before the last kept while their items are those stored (=== : immediate for items not written since)
	if ($type === 'list' && is_array($v) && ($have['type'] ?? null) === 'list' && is_array($have['v'] ?? null)) {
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
		array_push($replaced, ...self::ids([ $p ]));
	}

	if ($type === 'string') {
	    if (strlen($v) <= self::SINGLE_MAX)
		$parts[] = self::insertPart($exe, $path, 'string', $v, null, strlen($v), [], $written);
	    else {
		for($i = 0, $len = strlen($v); $i < $len; $i += strlen($cut)) {
		    $cut = mb_strcut($v, $i, self::PART_BYTES, 'UTF-8');
		    if ($cut === '')
			$cut = substr($v, $i, self::PART_BYTES);
		    $parts[] = self::insertPart($exe, $path, 'string', $cut, null, strlen($cut), [], $written);
		}
	    }
	} else {
	    $items = $from ? array_slice($v, $from) : $v;
	    array_push($parts, ...self::insertItems($exe, $path, $type, $items, $written));
	}

	$total = array_sum(array_column($parts, 'bytes'));
	$n = $type === 'string' ? null : array_sum(array_column($parts, 'n'));
	//the marker the execution's document keeps in the value's place (WfExecution::isStored)
	$marker = [ '__parts' => $parts, 'type' => $type, 'bytes' => $total, 'list' => $type === 'string' ? null : $type === 'list', 'n' => $n ];
	return [ 'parts' => $parts, 'type' => $type, 'bytes' => $total, 'marker' => $marker ];
    }

    //CLD: 2026-11-30T20:00:00Z: the items (key => value, PHP or lazy: decoded one at a time) of a list or a map in parts of at most PART_BYTES, each inserted when full: an item
    //larger than a part is stored as its own parts (write), a nested marker in its place, its ids in the part's `sub` (a map of a few entries, one of 50 MB, fits; nothing is decoded
    //whole). Returns the parts [ [ id, n, bytes (with the nested values), sub ] ]
    private static function insertItems($exe, $path, $type, iterable $items, array &$written) {
	$parts = [];
	$cur = [];
	$curBytes = 0;
	$curSize = 0;
	$curSub = [];
	foreach($items as $k => $x) {
	    $b = self::size($x) + ($type === 'map' ? strlen((string)$k) : 0);
	    $sub = [];
	    $size = $b;
	    if ($b > self::PART_BYTES) {
		$nestedReplaced = [];
		$w = self::write($exe, $path, $x, null, $written, $nestedReplaced);
		$x = $w['marker'];
		$sub = self::ids($w['parts']);
		$size = $w['bytes'];
		$b = self::size($x) + ($type === 'map' ? strlen((string)$k) : 0);
	    } else {
		$x = self::php($x);
	    }
	    if ($cur && $curBytes + $b > self::PART_BYTES) {
		$parts[] = self::insertPart($exe, $path, $type, $cur, count($cur), $curSize, $curSub, $written);
		$cur = [];
		$curBytes = $curSize = 0;
		$curSub = [];
	    }
	    if ($type === 'map')
		$cur[$k] = $x;
	    else
		$cur[] = $x;
	    $curBytes += $b;
	    $curSize += $size;
	    array_push($curSub, ...$sub);
	}
	if ($cur)
	    $parts[] = self::insertPart($exe, $path, $type, $cur, count($cur), $curSize, $curSub, $written);
	return $parts;
    }

    //one part inserted: its record [ id, n, bytes, sub ]
    private static function insertPart($exe, $path, $type, $pv, $n, $bytes, array $sub, array &$written) {
	$id = new \MongoDB\BSON\ObjectId();
	//a map's part keeps its keys as an object (a part of numeric keys would be stored as a list)
	self::coll()->insertOne([ '_id' => $id, 'execution' => $exe->_id, 'aid' => $exe->aid, 'path' => (string)$path, 'v' => $type === 'map' ? (object)$pv : $pv ]);
	$written[] = $id;
	return [ 'id' => $id, 'n' => $n, 'bytes' => $bytes, 'sub' => $sub ];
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

    //the value of marker $m from the parts read ($values: id => v; read() when null), its nested values read too. $limit: a list's first items only (the parts holding them
    //are read). A missing part: a note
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
	    if ($m['type'] === 'string') {
		$v .= (string)$pv;
		continue;
	    }
	    $pv = (array)$pv;
	    //the nested values (an item larger than a part)
	    if (!empty($p['sub'])) {
		foreach($pv as $k => $x) {
		    if (WfExecution::isStored($x))
			$pv[$k] = self::assemble($x);
		}
	    }
	    if ($m['type'] === 'list')
		array_push($v, ...array_values($pv));
	    else
		$v += $pv;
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
