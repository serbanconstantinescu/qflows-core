<?php

namespace models\wf;

/*
    CLD: 2026-12-12T12:00:00Z: an execution's variables, stored apart from its document (which keeps its state, tokens, log, input and steps): a record for each variable,
    { execution, aid, key: `v:<name>`, v: its value, whole (at most WfExecution::VALUE_MAX: larger, it fails the run) }, overwritten in place when it changes
    (WfExecution::storageDocument, after each pass of a run). A save writes the changed records in one bulk write, then the execution's document (a crash in between: its
    variables are a pass ahead of its tokens, the pass runs again after a restart). Written with om->bulkWrite, not save(): never in the audit or execution logs. Read as
    arrays (records; preview for the Executions panel; the account guard applies on the web). They go with their execution (WfExecution::beforeDelete: by `execution`); sweep() removes those of an execution never
    written.
*/

class WfExecutionValue extends \sys\BaseModel {
    protected static $collection = 'execution_values';

    public static $indexes = [
	[ [ 'execution' => 1, '_id' => 1 ], [] ],
	//an execution's records (one per key)
	[ [ 'execution' => 1, 'key' => 1 ], [ 'unique' => true, 'partialFilterExpression' => [ 'key' => [ '$exists' => true ] ] ] ],
    ];

    //the records of executions never written are looked for among those written in this time (s) before SWEEP_AGE (younger: a save may be going on)
    const SWEEP_AGE = 3600;
    const SWEEP_WINDOW = 86400;

    public function getSchema() {
	return array_merge([
	    [ 'key' => 'execution', 'type' => 'object', 'object' => 'WfExecution', 'label' => 'Execution', 'help' => false ],
	    [ 'key' => 'key', 'type' => 'text', 'label' => 'Key', 'help' => false ],
	    [ 'key' => 'v', 'type' => 'array', 'label' => 'Value', 'help' => false ],
	], $this->getSystemSchema());
    }

    //the records of execution $eid (its variables), in the order they were first written: [ [ key, v ], ... ]
    public static function records($eid) {
	$key = [ '$exists' => true, '$regex' => '^v:' ];
	$out = [];
	foreach(\V::app()->om->find('WfExecutionValue', [ 'execution' => $eid, 'key' => $key ], [ 'arrays' => true, 'projection' => [ 'key' => 1, 'v' => 1 ], 'sort' => [ '_id' => 1 ] ]) as $d)
	    $out[] = [ (string)$d['key'], $d['v'] ?? null ];
	return $out;
    }

    //the variables of execution $eid for the Executions panel, in their order: [ [ name, v ], ... ], whole those named in $whole (open in the panel); the others as computed by
    //MongoDB, not read: a list or an object [ '__preview' => list | map, 'n' => entries ], a text longer than $text characters [ '__preview' => text, 'text' => its first
    //$text, 'len' => characters ], anything else as it is
    public static function preview($eid, array $whole, $text) {
	$summary = [ '$switch' => [ 'branches' => [
	    [ 'case' => [ '$isArray' => '$v' ], 'then' => [ '__preview' => 'list', 'n' => [ '$size' => '$v' ] ] ],
	    [ 'case' => [ '$eq' => [ [ '$type' => '$v' ], 'object' ] ], 'then' => [ '__preview' => 'map', 'n' => [ '$size' => [ '$objectToArray' => '$v' ] ] ] ],
	    [ 'case' => [ '$and' => [ [ '$eq' => [ [ '$type' => '$v' ], 'string' ] ], [ '$gt' => [ [ '$strLenCP' => '$v' ], (int)$text ] ] ] ],
		'then' => [ '__preview' => 'text', 'text' => [ '$substrCP' => [ '$v', 0, (int)$text ] ], 'len' => [ '$strLenCP' => '$v' ] ] ],
	], 'default' => '$v' ] ];
	$keys = array_map(fn($name) => 'v:' . $name, array_values($whole));
	$out = [];
	foreach(\V::app()->om->aggregate('WfExecutionValue', [
	    [ '$match' => [ 'execution' => $eid, 'key' => [ '$exists' => true, '$regex' => '^v:' ] ] ],
	    [ '$sort' => [ '_id' => 1 ] ],
	    [ '$project' => [ '_id' => 0, 'key' => 1, 'v' => [ '$cond' => [ [ '$in' => [ '$key', $keys ] ], '$v', $summary ] ] ] ],
	]) as $d)
	    $out[] = [ substr((string)$d['key'], 2), $d['v'] ?? null ];
	return $out;
    }

    //the writes of a save (records, deletes: WfExecution::storageDocument) in order. \ErrorException when they fail
    public static function bulk(array $ops) {
	try {
	    \V::app()->om->bulkWrite('WfExecutionValue', $ops, [ 'ordered' => true ]);
	} catch (\Throwable $e) {
	    throw new \ErrorException($e->getMessage());
	}
    }

    //every record of execution $eid
    public static function removeFor($eid) {
	if (!empty($eid))
	    \V::app()->om->deleteMany('WfExecutionValue', [ 'execution' => $eid ]);
    }

    //the records of executions that do not exist (the daemon, every 2 hours): those written in the SWEEP_WINDOW before SWEEP_AGE whose execution was never written (a save
    //that stopped before its execution's first write; the others go with their execution). Returns the count removed
    public static function sweep() {
	$id = fn($seconds) => new \MongoDB\BSON\ObjectId(sprintf('%08x', time() - $seconds) . '0000000000000000');
	$total = 0;
	$found = \V::app()->om->aggregate('WfExecutionValue', [
	    [ '$match' => [ '_id' => [ '$gte' => $id(self::SWEEP_AGE + self::SWEEP_WINDOW), '$lt' => $id(self::SWEEP_AGE) ] ] ],
	    [ '$group' => [ '_id' => '$execution' ] ],
	]);
	foreach($found as $d) {
	    $eid = $d['_id'] ?? null;
	    if (!$eid instanceof \MongoDB\BSON\ObjectId || !\V::app()->om->count('WfExecution', [ '_id' => $eid ]))
		$total += \V::app()->om->deleteMany('WfExecutionValue', [ 'execution' => $eid ]);
	}
	return $total;
    }
}
