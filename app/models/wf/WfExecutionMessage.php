<?php

namespace models\wf;

/*
    CLD: 2026-12-12T12:00:00Z: an execution's log, apart from its document: a record for each line, { _id, execution, aid, ts, node, message (at most MESSAGE_MAX
    characters) }, at most LINES_MAX of them. WfExecution::log keeps a line in memory with its _id (the order of the lines); the save going on inserts the new ones before the document
    (WfExecution::storageDocument: a line inserted again by a save retried is ignored, its _id taken); kill / failJobs insert theirs directly. Written through the
    collection, not save(): never in the audit or execution logs. Read as arrays (lines). They go with their execution (WfExecution::beforeDelete: by `execution`);
    sweep() removes those of an execution never written.
*/

class WfExecutionMessage extends \sys\BaseModel {
    protected static $collection = 'execution_messages';

    public static $indexes = [
	[ [ 'execution' => 1, '_id' => 1 ], [] ],
    ];

    //a line longer than this (characters) is cut
    const MESSAGE_MAX = 2000;
    //CLD: 2026-12-13T10:00:00Z: an execution's lines at most: past them, one line saying so, the later ones dropped (WfExecution::log; its count: log_n)
    const LINES_MAX = 50000;
    //the lines of executions never written are looked for among those written in this time (s) before SWEEP_AGE (younger: a save may be going on)
    const SWEEP_AGE = 3600;
    const SWEEP_WINDOW = 86400;

    public function getSchema() {
	return array_merge([
	    [ 'key' => 'execution', 'type' => 'object', 'object' => 'WfExecution', 'label' => 'Execution', 'help' => false ],
	    [ 'key' => 'ts', 'type' => 'datetime', 'label' => 'Time', 'help' => false ],
	    [ 'key' => 'node', 'type' => 'text', 'label' => 'Step', 'help' => false ],
	    [ 'key' => 'message', 'type' => 'text', 'label' => 'Message', 'help' => false ],
	], $this->getSystemSchema());
    }

    private static function coll() {
	return \V::app()->mongo->selectCollection(static::_database(), static::_collection());
    }

    //a line (not written; its execution and aid added when written): [ _id, ts, node, message ]
    public static function line($node, $message) {
	$message = (string)$message;
	if (mb_strlen($message) > self::MESSAGE_MAX)
	    $message = mb_substr($message, 0, self::MESSAGE_MAX - 1) . '…';
	return [ '_id' => new \MongoDB\BSON\ObjectId(), 'ts' => new \MongoDB\BSON\UTCDateTime(), 'node' => $node === null ? null : (string)$node, 'message' => $message ];
    }

    //lines inserted; one there already (a save retried, a pass repeated with the same lines kept) is not inserted again. \ErrorException when the insert fails
    public static function insert(array $lines) {
	if (!$lines)
	    return;
	try {
	    self::coll()->insertMany(array_values($lines), [ 'ordered' => false ]);
	} catch (\MongoDB\Driver\Exception\BulkWriteException $e) {
	    foreach($e->getWriteResult()->getWriteErrors() as $err) {
		if ($err->getCode() !== 11000)
		    throw new \ErrorException($err->getMessage());
	    }
	} catch (\Throwable $e) {
	    throw new \ErrorException($e->getMessage());
	}
    }

    //the lines of execution $eid in order: [ [ ts, node, message ], ... ]; $last: only the last ones; $total: set to the count of all
    public static function lines($eid, $last = null, &$total = null) {
	$total = null;
	$opts = [ 'projection' => [ 'ts' => 1, 'node' => 1, 'message' => 1 ], 'sort' => [ '_id' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ];
	if ($last !== null) {
	    $total = self::coll()->countDocuments([ 'execution' => $eid ]);
	    $opts['skip'] = max(0, $total - (int)$last);
	}
	$out = [];
	foreach(self::coll()->find([ 'execution' => $eid ], $opts) as $d)
	    $out[] = [ 'ts' => $d['ts'] ?? null, 'node' => $d['node'] ?? null, 'message' => (string)($d['message'] ?? '') ];
	return $out;
    }

    //CLD: 2026-12-13T10:00:00Z: every line of execution $eid in order, one at a time (a download of the whole log: not all in memory)
    public static function each($eid) {
	foreach(self::coll()->find([ 'execution' => $eid ], [ 'projection' => [ 'ts' => 1, 'node' => 1, 'message' => 1 ], 'sort' => [ '_id' => 1 ], 'typeMap' => \sys\Mongo::TYPEMAP ]) as $d)
	    yield [ 'ts' => $d['ts'] ?? null, 'node' => $d['node'] ?? null, 'message' => (string)($d['message'] ?? '') ];
    }

    //every line of execution $eid
    public static function removeFor($eid) {
	return self::coll()->deleteMany([ 'execution' => $eid ])->getDeletedCount();
    }

    //the lines of executions that do not exist (the daemon, every 2 hours): those written in the SWEEP_WINDOW before SWEEP_AGE whose execution was never written. Returns the
    //count removed
    public static function sweep() {
	$id = fn($seconds) => new \MongoDB\BSON\ObjectId(sprintf('%08x', time() - $seconds) . '0000000000000000');
	$total = 0;
	foreach(self::coll()->distinct('execution', [ '_id' => [ '$gte' => $id(self::SWEEP_AGE + self::SWEEP_WINDOW), '$lt' => $id(self::SWEEP_AGE) ] ]) as $eid) {
	    if (!$eid instanceof \MongoDB\BSON\ObjectId || !\V::app()->om->count('WfExecution', [ '_id' => $eid ]))
		$total += self::coll()->deleteMany([ 'execution' => $eid ])->getDeletedCount();
	}
	return $total;
    }
}
