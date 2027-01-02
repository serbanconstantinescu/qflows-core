<?php

/*
    CLD: 2026-12-05T14:00:00+02:00: a row of a data table: an object of the table's iname (its own collection, registered by ObjectManager::registerDataTables),
    whose schema is the table's columns (stored Field records) and created_at / updated_at. Its table (table()) decides the access (DataTable::readData /
    writeData); a saved or deleted row tells the table's open pages (util\Daemon::push: datatable::changed). The bulk writes (om->insertMany, deleteMany, updateMany)
    run no model hooks: their callers push themselves
*/
namespace models\datatable;

class DataTableRow extends \sys\BaseModel {

    //[ iname => DataTableDef|null ] the tables of the rows loaded; forgotten with the data tables (ObjectManager::resetCache)
    private static $tables = [];

    public static function resetTableCache() {
	self::$tables = [];
    }

    //its table (DataTableDef), null when the table is gone
    public function table() {
	$iname = $this->getObjectName();
	if (!array_key_exists($iname, self::$tables))
	    self::$tables[$iname] = \V::app()->om->findOne('DataTableDef', [ 'iname' => $iname, 'aid' => $this->aid ]);
	return self::$tables[$iname];
    }

    //the table's permissions: read (a field's read) => DataTable::readData, any other short name => DataTable::writeData; a full name (DataTable::*) as given
    public function checkAccess($userId, $permName, $params = []) {
	if (strpos($permName, '::') === false)
	    $permName = $permName === 'read' ? 'DataTable::readData' : 'DataTable::writeData';
	return (bool)$this->table()?->checkAccess($userId, $permName);
    }

    //at most once a second from this process (a loop saves many rows); the last one is sent at the end of the process (util\Daemon::push)
    public function afterSave() {
	parent::afterSave();
	if ($table = $this->table())
	    \util\Daemon::push('datatable::changed', [ 'aid' => $table->aid ], [ 'table' => (string)$table->_id, 'columns' => false ], 1);
    }

    //after the delete (the row's data is gone by then)
    public function delete($options = []) {
	$table = $this->exists() ? $this->table() : null;
	$deleted = parent::delete($options);
	if ($deleted && $table)
	    \util\Daemon::push('datatable::changed', [ 'aid' => $table->aid ], [ 'table' => (string)$table->_id, 'columns' => false ], 1);
	return $deleted;
    }

    //CLD: 2027-01-02T20:30:00+02:00: an object column takes only an object of the row's account (as the row form offers: Field_object::objectChoices): another id (one of another account, one
    //that does not exist) is an error of the column. Only the ids being set: a row keeps one whose object was deleted since
    public function validates($options = []) {
	$valid = parent::validates($options);
	foreach($this->schema as $key => $f) {
	    if ($f->type !== 'object')
		continue;
	    $ids = fn($v) => array_map('strval', array_filter($v instanceof \ArrayObject ? $v->getArrayCopy() : (is_array($v) ? $v : [ $v ])));
	    $new = array_unique(array_diff($ids($this->data($key)), $this->exists() ? $ids($this->_odata[$key] ?? null) : []));
	    if (!$new)
		continue;
	    $found = \V::app()->om->isDefined((string)$f->object) ? \V::app()->om->count((string)$f->object, [ '_id' => [ '$in' => array_values(array_map(\sys\ObjectManager::to_oid(...), $new)) ], 'aid' => $this->aid ]) : 0;
	    if ($found < count($new)) {
		$this->errors($key, [ \V::t('The chosen object was not found') ]);
		$valid = false;
	    }
	}
	return $valid;
    }

    //sets $values (cast by the columns) and checks the column rules; \ErrorException for the user, its message starting with $prefix
    public function assignValues(array $values, $prefix = '') {
	$this->assign($values);
	if (!$this->validates()) {
	    $messages = [];
	    foreach((array)$this->errors() as $key => $list)
		$messages[] = "{$key}: " . implode(', ', (array)$list);
	    throw new \ErrorException($prefix . 'the values do not pass the column rules (' . implode('; ', $messages) . ')');
	}
    }

    //the row as a plain value: { id, <columns>, created_at, updated_at }, each by its field (BaseModel::value: ids as text, dates as ISO 8601, a Date column's
    //as YYYY-MM-DD; updated_at null for a row never updated)
    public function toValue() {
	$value = [ 'id' => (string)$this->_id ];
	foreach(array_keys($this->schema) as $c) {
	    if ($c !== 'created_at' && $c !== 'updated_at')
		$value[$c] = $this->value($c);
	}
	$value['created_at'] = $this->value('created_at');
	$value['updated_at'] = $this->value('updated_at');
	return $value;
    }

    //CLD: 2026-12-04T10:00:00Z: the field of a name in conditions on rows (util\Conditions::query): a column, id (or _id: the row's _id, an oid field), created_at /
    //updated_at (dates); null: the table has no such column
    public static function conditionField(array $columns, $name) {
	if ($name === 'id' || $name === '_id')
	    return \sys\fields\Field::create([ 'type' => 'oid', 'key' => '_id' ]);
	if (isset($columns[$name]))
	    return $columns[$name];
	if ($name === 'created_at' || $name === 'updated_at')
	    return \sys\fields\Field::create([ 'type' => 'datetime', 'key' => $name ]);
	return null;
    }
}
