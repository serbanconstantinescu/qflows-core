<?php

namespace models\datatable;

class DataTableDef extends \sys\BaseModel {
    //a table can be shared with other projects of the account: rows only; its columns stay with its own project
    use \models\share\ShareableTrait;
    //and moved to another project
    use \models\share\MovableTrait;

    const MOVE_PERMS = [ 'from' => 'DataTable::delete', 'to' => 'DataTable::create' ];
    const MOVE_ACTION = 'datatable.move';

    const SHARE_PERM = 'DataTable::share';
    const SHARE_WHAT = 'Data table';
    const SHARE_LEVELS = [ 'read' => 'Read rows', 'write' => 'Read and change rows' ];
    const SHARE_PERMS = [
	'read' => [ 'DataTable::read', 'DataTable::readData' ],
	'write' => [ 'DataTable::read', 'DataTable::readData', 'DataTable::writeData' ],
    ];

    protected static $collection = 'data-tables-defs';
    public static $indexes = [
	[ [ 'aid' => 1, 'project' => 1 ], [] ],
	[ [ 'aid' => 1, 'shares.project' => 1 ], [] ],
	[ [ 'iname' => 1 ], [] ],
    ];


    public function getSchema($overrides = []) {
	$fields = [
	    //iname
	    [
		'key' => 'iname',
		'type' => 'text',
		'label' => 'Internal Name',
		'help' => false,
		'required' => true,
		'showInForms' => false,
	    ],
	    
	    //name
	    [
		'key' => 'name',
		'type' => 'text',
		'validate' => [
		    [
			'uniqueInProject',
			'message' => 'This name already exists',
			'collection' => self::_collection(),
		    ],
		    [
			'identifier',
			'message' => 'Only letters and numbers',
		    ],
		],
		'label' => 'Name',
		'help' => false,
		'required' => true,
	    ],

	    //project
	    [
		'key' => 'project',
		'type' => 'object',
		'label' => 'Project',
		'object' => 'Project',
		'help' => false,
		'required' => true,
		'perm:read' => 'everybody',
		'perm:update' => 'permission',
		'showInForms' => false,
	    ],

	    //the projects it is shared with
	    [
		'key' => 'shares',
		'type' => 'array',
		'label' => 'Shared with',
		'help' => false,
		'perm:read' => 'nobody',
		'perm:update' => 'nobody',
		'showInForms' => false,
	    ],
	];
	return array_merge($fields, $this->getSystemSchema());
    }

    public function afterAttachSchema() {
	if ($this->exists())
	    $this->schema['name']->{'perm:edit'} = false;
    }

    //a table saved: the ObjectManager's cached data tables are forgotten (ensureDataTables loads them again)
    public function afterSave() {
	parent::afterSave();
	\V::app()->om->resetCache();
    }

    //a deleted table takes its columns (Field records with objectName = iname) and its rows (the collection named iname, see
    //ObjectManager::registerDataTables) with it. Removed directly: the audit log keeps the table's own delete entry, not one per column.
    //The columns are matched by iname only (it holds the project id, so it is unique)
    public function beforeDelete() {
	parent::beforeDelete();
	//the cached data tables / columns forgotten
	\V::app()->om->resetCache();
	if (empty($this->iname))
	    return;
	//through ObjectManager: the columns deleted one by one, the rows with om->drop()
	foreach(\V::app()->om->find('Field', [ 'objectName' => $this->iname ]) as $field)
	    $field->delete();
	//and its saved views
	foreach(\V::app()->om->find('DataTableView', [ 'table' => $this->_id, 'aid' => $this->aid ]) as $view)
	    $view->delete();
	if (!\V::app()->om->isDefined($this->iname))
	    \V::app()->om->registerDataTables();
	if (\V::app()->om->isDefined($this->iname))
	    \V::app()->om->drop($this->iname);
    }

    //access to a table (BaseModel's default always refuses): global scope = the
    //account's tables, project scope = the tables of the projects the user is a member of. The permissions are named DataTable::* (not DataTableDef::*)
    public function checkAccess($userId, $permName, $params = []) {
	if (strpos($permName, '::') === false)
	    $permName = 'DataTable::' . $permName;

	//the user's role in the table's project decides
	//or a share with a project where their role allows it
	return \V::app()->om->findById('Project', $this->project)?->checkAccess($userId, $permName) || $this->sharedCan($userId, $permName);
    }

    //what the Share dialog warns of: object columns pointing to tables that are not shared (their rows' labels are shown to who reads this one)
    public function shareWarnings() {
	$names = [];
	foreach($this->columns() as $f) {
	    if ($f->type !== 'object')
		continue;
	    $target = \V::app()->om->findOne('DataTableDef', [ 'iname' => (string)$f->object, 'aid' => $this->aid ]);
	    if ($target && (string)$target->_id !== (string)$this->_id)
		$names[(string)$target->name] = true;
	}
	return $names ? [ 'Columns of this table point to ' . implode(', ', array_keys($names)) . ': who reads this table also sees the labels of the rows they point to.' ] : [];
    }

    //what the Move dialog warns of: object columns in both directions (they point by iname, which stays, so they keep working)
    public function moveWarnings() {
	$warnings = $this->shareWarnings();
	$names = [];
	foreach(\V::app()->om->find('Field', [ 'aid' => $this->aid, 'object' => $this->iname ]) as $f) {
	    if ($f->objectName !== $this->iname) {
		$table = \V::app()->om->findOne('DataTableDef', [ 'iname' => (string)$f->objectName, 'aid' => $this->aid ]);
		if ($table)
		    $names[(string)$table->name] = true;
	    }
	}
	if ($names)
	    $warnings[] = 'Columns of ' . implode(', ', array_keys($names)) . ' point to this table: they keep their values, but choosing a new row there needs access to the new project.';
	return $warnings;
    }

    // ------------------------------------------------------------------------------------
    //rows, shared by the Data Table step (models\node\NodeAppTable) and the MCP server's data table tools (util\mcp\ServerTools);
    //messages are \ErrorException for the user

    //the table's columns: [ key => Field ] (its row model's schema, without the system fields)
    //CLD: 2026-11-28T10:00:00Z: its rows (or, $columns, its columns) changed: the account's open pages told (views/datatable/manage.php: datatable::changed; a shared table is
    //seen from other projects). $every: at most once in so many seconds from this process (util\Daemon::push)
    public function pushChanged($columns = false, $every = 0) {
	\util\Daemon::push('datatable::changed', [ 'aid' => $this->aid ], [ 'table' => (string)$this->_id, 'columns' => (bool)$columns ], $every);
    }

    public function columns() {
	if (!\V::app()->om->isDefined($this->iname))
	    \V::app()->om->registerDataTables();
	if (!\V::app()->om->isDefined($this->iname))
	    return [];
	$columns = [];
	foreach(\V::app()->om->create($this->iname, [])->schema as $key => $f) {
	    if (!in_array($key, [ '_id', 'aid', 'created_at', 'updated_at' ], true))
		$columns[$key] = $f;
	}
	return $columns;
    }

    //sets $values on row $row (cast by the columns) and checks the column rules
    public static function assignRow($row, array $values, $prefix = '') {
	$row->assign($values);
	if (!$row->validates()) {
	    $messages = [];
	    foreach((array)$row->errors() as $key => $list)
		$messages[] = "{$key}: " . implode(', ', (array)$list);
	    throw new \ErrorException($prefix . 'the values do not pass the column rules (' . implode('; ', $messages) . ')');
	}
    }

    //CLD: 2026-12-04T10:00:00Z: the field of a name in conditions on rows (util\Conditions::query): a column, id (or _id: the row's _id, an oid field), created_at /
    //updated_at (dates); null: the table has no such column
    public static function rowField(array $columns, $name) {
	if ($name === 'id' || $name === '_id')
	    return \sys\fields\Field::create([ 'type' => 'oid', 'key' => '_id' ]);
	if (isset($columns[$name]))
	    return $columns[$name];
	if ($name === 'created_at' || $name === 'updated_at')
	    return \sys\fields\Field::create([ 'type' => 'datetime', 'key' => $name ]);
	return null;
    }

    //CLD: 2026-12-05T10:00:00+02:00: a row as a plain value: { id, <columns>, created_at, updated_at }; the columns' values by their fields (Field::value: ids as text,
    //dates as ISO 8601, a Date column's as YYYY-MM-DD); created_at / updated_at as ISO 8601 in the app timezone (util\Format::date), null when not set (never updated)
    public static function rowValue($row, array $columns) {
	$value = [ 'id' => (string)$row->_id ];
	foreach($columns as $c => $f)
	    $value[$c] = $f->value($row->$c);
	$value['created_at'] = \util\Format::date($row->created_at, DATE_ATOM) ?: null;
	$value['updated_at'] = \util\Format::date($row->updated_at, DATE_ATOM) ?: null;
	return $value;
    }

}