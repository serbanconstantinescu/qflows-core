<?php

/*
    CLD: 2026-12-27T12:00:00+02:00: Data table row - rows of a data table (the project's, or one shared with it) added, changed or deleted by a person start the workflow: on the
    table's page, by an import, over the REST API or MCP, by the Assistant (util\RowEvents, called where they write). What a workflow writes (the Data Table step, an AI step's
    tools) starts nothing, so workflows cannot start each other, or themselves, without end.
    The rows are picked when they are written (util\RowEvents: the events, columns and conditions of the step), as they were then; a daemon job (deliver) starts the runs
*/

namespace models\node;

class NodeTriggerRow extends \models\wf\WfNode {
    public static $type = 'trigger';
    public static $name = 'row';
    public static $label = 'Data table row';
    public static $icon = 'bi-table';
    public static $inputs = 0;
    public static $outputs = 1;

    const EVENTS = [ 'added' => 'Added', 'changed' => 'Changed', 'deleted' => 'Deleted' ];
    const STARTS = [ 'each' => 'One run for each row', 'together' => 'One run for the rows written together' ];

    public static function configSchema() {
	return [
	    [
		'key' => 'table',
		'type' => 'select',
		'label' => 'Table',
		'choices' => NodeAppTable::tableChoices(),
		'help' => 'A data table of the project',
		'required' => true,
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'events',
		'type' => 'select',
		'multiple' => true,
		'label' => 'When a row is',
		'required' => true,
		'default' => [ 'added', 'changed' ],
		'choices' => self::EVENTS,
		'help' => 'By a person, an import, the REST API or MCP. Rows written by workflows do not start it',
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'columns',
		'type' => 'text',
		'label' => 'Only when these columns change',
		'help' => 'Their keys, separated by commas; empty: any column. For changed rows',
		'transform' => 'trim',
		'ui' => [ 'placeholder' => 'Any column', 'width' => 6 ],
	    ],
	    [
		'key' => 'start',
		'type' => 'select',
		'label' => 'Start',
		'required' => true,
		'default' => 'each',
		'choices' => self::STARTS,
		'help' => 'An import or a delete can write many rows together',
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'match',
		'type' => 'select',
		'label' => 'Rows matching',
		'required' => true,
		'default' => 'all',
		'choices' => [ 'all' => 'all conditions', 'any' => 'any condition' ],
		'ui' => [ 'inline' => true ],
	    ],
	    //as the Data Table step's; the values are fixed: there are no variables before a trigger
	    [
		'key' => 'filter',
		'type' => 'nested',
		'multiple' => true,
		'fields' => self::filterSchema(),
		'label' => 'Conditions',
		'itemLabel' => 'Condition',
		'default' => [],
		'help' => 'None: every row',
		'ui' => [ 'headerField' => 'match', 'addLabel' => 'Add condition', 'emptyText' => 'No conditions: every row', 'compact' => true, 'maxRows' => 20 ],
	    ],
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Variable',
		'required' => true,
		'default' => 'change',
		'help' => 'e.g. {{ change.row.id }}, {{ change.event }}',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'variableName' => 'write', 'width' => 6 ],
	    ],
	];
    }

    private static function filterSchema() {
	$fields = NodeAppTable::filterSchema();
	foreach($fields as &$f)
	    unset($f['ui']['expression']);
	return $fields;
    }

    //the keys of `columns`
    public static function columnKeys(array $cfg) {
	return array_values(array_unique(array_filter(array_map('trim', explode(',', (string)($cfg['columns'] ?? ''))), fn($c) => $c !== '')));
    }

    //the published trigger keeps its table (Workflow.live_trigger.data): a written row finds the workflows of its table by it
    public static function liveData(array $node) {
	return [ 'table' => (string)($node['config']['table'] ?? '') ];
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	$id = (string)$this->cfg('table', '');
	$table = $this->workflow ? NodeAppTable::findTable($id, $this->workflow->aid, $this->workflow->project) : null;
	//an empty one is reported by the field's `required`
	if (!$table && $id !== '') {
	    $this->errors('config', 'Table: choose a data table of this project, or one shared with it');
	    $valid = false;
	}
	if (!$table)
	    return $valid;
	$columns = $table->columns();
	$cfg = is_array($this->config) ? $this->config : [];
	foreach(self::columnKeys($cfg) as $c) {
	    if (!isset($columns[$c])) {
		$this->errors('config', "Only when these columns change: the table has no column `{$c}`");
		$valid = false;
	    }
	}
	try {
	    self::conditionsQuery($cfg, $columns);
	} catch (\ErrorException $e) {
	    $this->errors('config', $e->getMessage());
	    $valid = false;
	}
	return $valid;
    }

    //the MongoDB query of the step's conditions on rows of $columns ([]: every row); \ErrorException for a column or operator the table does not have
    public static function conditionsQuery(array $cfg, array $columns) {
	return \util\Conditions::query((array)($cfg['filter'] ?? []), (string)($cfg['match'] ?? 'all'), fn($name) => \models\datatable\DataTableRow::conditionField($columns, $name));
    }

    public static function outputVariables($config) {
	$config = is_array($config) ? $config : [];
	$name = (string)($config['variable'] ?? 'change');
	if (!\util\Validator::isIdentifier($name))
	    return [];
	$row = NodeAppTable::rowType($config['table'] ?? '');
	$change = [
	    'event' => [ 'type' => 'string', 'info' => 'added, changed or deleted' ],
	    'row' => [ 'info' => 'the row; a deleted one as it was' ] + $row,
	    'previous' => [ 'info' => 'a changed row before the change, else null' ] + $row,
	    'changed' => [ 'type' => 'array', 'info' => 'the keys of the columns that changed', 'items' => [ 'type' => 'string' ] ],
	];
	$fields = ($config['start'] ?? 'each') === 'together'
	    ? [ 'rows' => [ 'type' => 'array', 'info' => 'the rows: { event, row, previous, changed }', 'items' => [ 'type' => 'object', 'fields' => $change ] ], 'count' => [ 'type' => 'number' ] ]
	    : $change;
	return [ $name => [ 'type' => 'object', 'info' => 'what happened in the table', 'fields' => $fields + [
	    'table' => [ 'type' => 'object', 'fields' => [ 'id' => [ 'type' => 'string' ], 'name' => [ 'type' => 'string' ] ] ],
	    'by' => [ 'type' => 'object', 'info' => 'who did it', 'fields' => [ 'id' => [ 'type' => 'string' ], 'name' => [ 'type' => 'string' ], 'email' => [ 'type' => 'string' ] ] ],
	] ] ];
    }

    private static function variableOf(array $cfg) {
	return \util\Validator::isIdentifier((string)($cfg['variable'] ?? '')) ? (string)$cfg['variable'] : 'change';
    }

    private static function about($table, $user) {
	return [ 'table' => [ 'id' => (string)$table->_id, 'name' => (string)$table->name ],
	    'by' => $user ? [ 'id' => (string)$user->_id, 'name' => (string)$user, 'email' => (string)$user->email ] : null ];
    }

    //Job handler (worker): the runs of the workflow's published version for `changes` (util\RowEvents: [ { event, row, previous, changed } ], the rows as extended JSON);
    //skipped when the workflow is no longer published with this step on this table, or the table is gone or no longer shared
    public static function deliver($data) {
	$om = \V::app()->om;
	$wf = $om->findOne('Workflow', [ '_id' => $om->to_oid($data->wf ?? null), 'aid' => $data->aid ?? null ]);
	$live = $wf ? $wf->liveCopy() : null;
	$node = null;
	foreach(($live && is_array($live->nodes) ? $live->nodes : []) as $n) {
	    if (($n['wfid'] ?? null) === ($data->node ?? null) && ($n['fqname'] ?? '') === 'trigger::row')
		$node = $n;
	}
	$cfg = is_array($node['config'] ?? null) ? $node['config'] : [];
	$table = $node && (string)($cfg['table'] ?? '') === (string)($data->table ?? '') ? NodeAppTable::findTable($data->table, $wf->aid, $wf->project) : null;
	if (!$table) {
	    \V::app()->log->info('Data table row: workflow ' . ($data->wf ?? '?') . ', table ' . ($data->table ?? '?') . ': the workflow is not published, or the step or the table is gone, skipped');
	    return;
	}
	\V::app()->var('rt.account', $om->findById('Account', $wf->aid));
	$om->registerDataTables();

	$user = ($data->user ?? '') !== '' ? $om->findOne('User', [ '_id' => $om->to_oid($data->user), 'aid' => $wf->aid ]) : null;
	$value = fn($json) => $json === null ? null
	    : $om->create($table->iname, \MongoDB\BSON\Document::fromJSON((string)$json)->toPHP([ 'root' => 'array', 'document' => 'array', 'array' => 'array' ]))->toValue();
	$changes = [];
	foreach((array)$data->changes as $c) {
	    $c = (array)$c;
	    $changes[] = [ 'event' => (string)$c['event'], 'row' => $value($c['row']), 'previous' => $value($c['previous'] ?? null), 'changed' => array_values((array)($c['changed'] ?? [])) ];
	}
	$about = self::about($table, $user);
	$values = ($cfg['start'] ?? 'each') === 'together' ? [ [ 'rows' => $changes, 'count' => count($changes) ] ] : $changes;
	foreach($values as $v) {
	    $exe = \models\wf\WfExecution::startFor($live, 'row', [ 'table' => (string)$table->_id, 'user' => $user ? (string)$user->_id : null,
		'received_at' => new \MongoDB\BSON\UTCDateTime(), 'vars' => [ self::variableOf($cfg) => $v + $about ] ], $node['wfid']);
	    $exe->log($node['wfid'], "{$table->name}: " . (isset($v['rows']) ? \util\Format::plural($v['count'], 'row') . ' written' : "row {$v['row']['id']} {$v['event']}") . ($user ? ' by ' . $user : ''));
	    $exe->queue();
	}
    }

    //Run in the designer: the last row added that meets the conditions, as if it had just been added (or changed, deleted: the first event chosen)
    public static function startNow($wf, array $node) {
	$om = \V::app()->om;
	$cfg = is_array($node['config'] ?? null) ? $node['config'] : [];
	$table = NodeAppTable::findTable((string)($cfg['table'] ?? ''), $wf->aid, $wf->project);
	if (!$table)
	    throw new \ErrorException('Data table row: choose a data table of this project, or one shared with it');
	$row = $om->findOne($table->iname, [ 'aid' => $wf->aid ] + self::conditionsQuery($cfg, $table->columns()), [ 'sort' => [ '_id' => -1 ] ]);
	if (!$row)
	    return [ 'executions' => [], 'message' => \V::t('The table has no row to start with (or none that meets the conditions)') ];
	$event = (string)(array_values((array)($cfg['events'] ?? []))[0] ?? 'added');
	$change = [ 'event' => $event, 'row' => $row->toValue(), 'previous' => $event === 'changed' ? $row->toValue() : null, 'changed' => $event === 'changed' ? self::columnKeys($cfg) : [] ];
	$value = ($cfg['start'] ?? 'each') === 'together' ? [ 'rows' => [ $change ], 'count' => 1 ] : $change;
	$exe = \models\wf\WfExecution::startFor($wf, 'manual', [ 'user' => (string)\V::app()->user->_id, 'vars' => [ self::variableOf($cfg) => $value + self::about($table, \V::app()->user) ] ], (string)$node['wfid']);
	$exe->save();
	return [ 'executions' => [ $exe ], 'message' => null ];
    }
}
