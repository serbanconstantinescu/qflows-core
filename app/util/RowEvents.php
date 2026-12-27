<?php

/*
    CLD: 2026-12-27T12:00:00+02:00: rows of a data table written by a person (its page, an import, the REST API, MCP, the Assistant), told to the published workflows that start with
    them (models\node\NodeTriggerRow). Used around a write; costs one query when no workflow waits for the table:
	$events = RowEvents::of($table);			//null: no workflow to start, or written by a run
	$events?->before([ '_id' => [ '$in' => $ids ] ]);	//rows about to be changed
	$events?->beforeDelete($query);				//rows about to be deleted
	... the write ...
	$events?->saved($ids);					//added, or changed when before() saw them
	$events?->deleted();
    The rows are read as stored (arrays, not models: an import may write thousands) and given to the job as extended JSON, which keeps their types.
    A failure here is logged, the write is done all the same
*/

namespace util;

class RowEvents {
    //one job (and one run, for the rows written together) at most: rows, bytes of their JSON (a job is one MongoDB document, 16 MB)
    const MAX_ROWS = 1000;
    const MAX_BYTES = 4 * 1024 * 1024;

    private $table;
    //[ [ the workflow, the step's wfid, its config, the query of its conditions ] ]
    private $steps;
    //id => the row as it was, as an array
    private $before = [];
    //step index => the changes of the rows to be deleted
    private $deleting = [];

    private function __construct($table, array $steps) {
	$this->table = $table;
	$this->steps = $steps;
    }

    public static function of($table) {
	if (\models\ExecutionLog::$execution !== null)
	    return null;
	return self::safely($table, function() use ($table) {
	    $steps = [];
	    foreach(\V::app()->om->find('Workflow', [ 'aid' => $table->aid, 'live_trigger.fqname' => 'trigger::row', 'live_trigger.data.table' => (string)$table->_id, 'status' => \models\Workflow::PUBLISHED ]) as $wf) {
		if (!$table->shareAllows($wf->project, 'DataTable::readData'))
		    continue;
		foreach((array)($wf->publishedVersion()?->nodes ?? []) as $n) {
		    if (($n['wfid'] ?? null) !== $wf->live_trigger['wfid'])
			continue;
		    $cfg = is_array($n['config'] ?? null) ? $n['config'] : [];
		    //a condition on a column deleted since: that workflow only is left out
		    self::safely($table, function() use (&$steps, $wf, $n, $cfg, $table) {
			$steps[] = [ $wf, (string)$n['wfid'], $cfg, \models\node\NodeTriggerRow::conditionsQuery($cfg, $table->columns()) ];
		    });
		}
	    }
	    return $steps ? new self($table, $steps) : null;
	});
    }

    private static function safely($table, \Closure $fn) {
	try {
	    return $fn();
	} catch (\Throwable $e) {
	    \models\Job::reportError("Data table row trigger of table {$table->_id}", $e);
	    return null;
	}
    }

    private function wants($i, $event) {
	return in_array($event, (array)($this->steps[$i][2]['events'] ?? []), true);
    }

    private function rows(array $query, array $options = []) {
	return \V::app()->om->find($this->table->iname, [ '$and' => [ [ 'aid' => $this->table->aid ], $query ?: (object)[] ] ], $options + [ 'cursor' => true, 'typeMap' => [ 'root' => 'array', 'document' => 'array', 'array' => 'array' ] ]);
    }

    //the ids, among those of $query, of the rows that meet the conditions of step $i: [ id => true ]
    private function matching($i, array $query) {
	$ids = [];
	foreach($this->rows([ '$and' => [ $query ?: (object)[], $this->steps[$i][3] ?: (object)[] ] ], [ 'projection' => [ '_id' => 1 ] ]) as $r)
	    $ids[(string)$r['_id']] = true;
	return $ids;
    }

    private static function json(array $row) {
	return \MongoDB\BSON\Document::fromPHP($row)->toCanonicalExtendedJSON();
    }

    public function before(array $query) {
	self::safely($this->table, function() use ($query) {
	    foreach($this->rows($query) as $row)
		$this->before[(string)$row['_id']] = $row;
	});
    }

    public function beforeDelete(array $query) {
	self::safely($this->table, function() use ($query) {
	    $wanted = [];
	    foreach(array_keys($this->steps) as $i)
		if ($this->wants($i, 'deleted'))
		    $wanted[$i] = $this->steps[$i][3] ? $this->matching($i, $query) : null;
	    if (!$wanted)
		return;
	    foreach($this->rows($query, [ 'sort' => [ '_id' => 1 ] ]) as $row) {
		$id = (string)$row['_id'];
		$change = null;
		foreach($wanted as $i => $ids)
		    if ($ids === null || isset($ids[$id]))
			$this->deleting[$i][] = $change ??= [ 'event' => 'deleted', 'row' => self::json($row), 'previous' => null, 'changed' => [] ];
	    }
	});
    }

    public function deleted() {
	self::safely($this->table, function() {
	    foreach($this->deleting as $i => $changes)
		$this->submit($i, $changes);
	});
	$this->deleting = [];
    }

    public function saved(array $ids) {
	self::safely($this->table, function() use ($ids) {
	    $oids = array_values(array_map(fn($id) => \V::app()->om->to_oid((string)$id), $ids));
	    foreach(array_chunk($oids, self::MAX_ROWS) as $chunk) {
		$query = [ '_id' => [ '$in' => $chunk ] ];
		$changes = [];
		foreach($this->rows($query, [ 'sort' => [ '_id' => 1 ] ]) as $row) {
		    $id = (string)$row['_id'];
		    $was = $this->before[$id] ?? null;
		    $changed = $was ? $this->changedColumns($was, $row) : [];
		    //saved as it was: nothing happened
		    if ($was && !$changed)
			continue;
		    $changes[$id] = [ 'event' => $was ? 'changed' : 'added', 'row' => self::json($row), 'previous' => $was ? self::json($was) : null, 'changed' => $changed ];
		}
		foreach(array_keys($this->steps) as $i) {
		    $only = \models\node\NodeTriggerRow::columnKeys($this->steps[$i][2]);
		    $match = $changes && $this->steps[$i][3] ? $this->matching($i, $query) : null;
		    $this->submit($i, array_values(array_filter($changes, fn($c, $id) => $this->wants($i, $c['event']) && ($match === null || isset($match[$id]))
			&& ($c['event'] !== 'changed' || !$only || array_intersect($only, $c['changed'])), ARRAY_FILTER_USE_BOTH)));
		}
	    }
	});
    }

    //the table's columns with another value in $row than in $was; not set, empty and off are the same
    private function changedColumns(array $was, array $row) {
	$norm = fn($v) => in_array($v, [ null, '', false, [] ], true) ? '' : \MongoDB\BSON\Document::fromPHP([ 'v' => $v ])->toCanonicalExtendedJSON();
	return array_values(array_filter(array_map('strval', array_keys($this->table->columns())), fn($c) => $norm($was[$c] ?? null) !== $norm($row[$c] ?? null)));
    }

    //$changes to step $i, in jobs of at most MAX_ROWS and about MAX_BYTES
    private function submit($i, array $changes) {
	[ $wf, $node ] = $this->steps[$i];
	$user = \V::app()->user && !\V::app()->user->isGuest ? (string)\V::app()->user->_id : '';
	$send = fn(array $part) => \models\Job::submit('\models\node\NodeTriggerRow::deliver', [ 'wf' => (string)$wf->_id, 'node' => $node, 'table' => (string)$this->table->_id, 'user' => $user, 'changes' => $part ],
	    [ 'aid' => $wf->aid, 'project' => $wf->project, 'delete_on_done' => true ]);
	$part = [];
	$bytes = 0;
	foreach($changes as $c) {
	    $size = strlen($c['row']) + strlen((string)$c['previous']);
	    if ($part && (count($part) >= self::MAX_ROWS || $bytes + $size > self::MAX_BYTES)) {
		$send($part);
		$part = [];
		$bytes = 0;
	    }
	    $part[] = $c;
	    $bytes += $size;
	}
	if ($part)
	    $send($part);
    }
}
