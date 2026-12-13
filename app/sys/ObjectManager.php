<?php

namespace sys;

class ObjectManager {

    //objects registry
    public $registry = [];

    public function __construct() {
	$this->registry = \data\SysObjects::get();
	//the core variants are checked too
	foreach(array_keys($this->registry) as $objectName)
	    $this->checkVariant($objectName);
    }

    public function registerDataTables() {
	//load dynamic objects for current account
	if (empty($account = \V::app()->var('rt.account'))) {
	    \V::app()->log->debug('register DataTables: empty account');
	    return;
	}

	//the account whose tables are registered (ensureDataTables loads them once)
	$this->dataTablesFor = (string)$account->_id;
	$dts = $this->find('DataTableDef', [ 'aid' => $account->_id ], [ 'modelOptions' => [ 'attachSchema' => false ] ]);
	foreach ($dts as $dt) {
	    $this->registry[$dt->iname] = [
		'_id' => $dt->_id,
		'class' => '\models\datatable\DataTableRow',
		'collection' => $dt->iname,
		'userSelectable' => true,
		'name' => 'Data table: ' . $dt->name,
	    ];
	}
    }

    //the data tables loaded once per account (registerDataTables reloads them; a DataTableDef or Field saved / deleted forgets them: resetCache).
    protected $dataTablesFor = null;

    public function ensureDataTables() {
	$account = \V::app()->var('rt.account');
	if (empty($account->_id) || $this->dataTablesFor === (string)$account->_id)
	    return;
	$this->registerDataTables();
    }

    //the stored fields (columns) of $objectName, as data: [ [ key, type, ... ], ... ] (BaseModel::getSchema, e.g. a data table's row model); loaded once
    protected $fieldDefs = [];

    public function fieldDefs($objectName) {
	$query = $this->accountQuery('Field', '\sys\fields\Field', [ 'objectName' => $objectName ], __METHOD__);
	$key = json_encode($query);
	if (!isset($this->fieldDefs[$key]))
	    $this->fieldDefs[$key] = array_map(fn($f) => $f->data(), $this->find('Field', $query)->toArray());
	return $this->fieldDefs[$key];
    }

    //forget the cached data tables (and the rows' tables), fields and schemas (a DataTableDef or Field changed; the daemon before each job: another process may have changed them)
    public function resetCache() {
	$this->dataTablesFor = null;
	$this->fieldDefs = [];
	\sys\BaseModel::resetSchemaCache();
	\models\datatable\DataTableRow::resetTableCache();
    }

    //get a list of fields in the form name => class for all available fields
    public function getFieldTypes() {
	$types = [];
	foreach($this->registry as $objectName => $objDef) {
	    if (!empty($objDef['field'])) {
		$fieldType = substr($objectName, 6);
		$types[$fieldType] = ucfirst($fieldType);
	    }
	}
	return $types;
    }

    //get a list of user-selectable objects; for use in Field_object field
    public function getSelectableObjects() {
	$this->ensureDataTables();

	$objects = [];
	foreach($this->registry as $objectName => $objDef) {
	    if (!empty($objDef['userSelectable']))
		$objects[$objectName] = $objDef['name'] ?? $objectName;
	}
	return $objects;
    }

    public function getObjectDef($objectName) {
	if (empty($objectName))
	    throw new \ErrorException('OM::getObject: empty object name');

	if (!empty($this->registry[$objectName]))
	    return $this->registry[$objectName];

	//if not found, load definitions from db and try again
	$this->ensureDataTables();

	return $this->registry[$objectName] ?? false;
    }

    public function isDefined($objectName) {
	return !empty($this->getObjectDef($objectName));
    }

    public function getObjectClass($objectName) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException("OM::getClass: unknown object: `$objectName`");

	return $objDef['class'];
    }

    //a variant is checked (checkVariant)
    public function registerObject($objectName, $data = []) {
	if (empty($data['class']))
	    throw new \ErrorException("empty class for `$objectName`");
	$this->registry[$objectName] = $data;
	$this->checkVariant($objectName);
    }

    //the variants are checked after the whole list is registered (a base and its variants may come in any order)
    public function registerObjects($data = []) {
	foreach($data as $objectName => $__data) {
	    if (empty($__data['class']))
		throw new \ErrorException("empty class for `$objectName`");
	    $this->registry[$objectName] = $__data;
	}
	foreach(array_keys($data) as $objectName)
	    $this->checkVariant($objectName);
    }

    //a variant ('variant-of' => base) must name a registered base with 'has-variants', and its class must extend the base's class
    //(it shares the base's collection, methods and permissions); a wrong entry fails at registration instead of at first use
    protected function checkVariant($objectName) {
	$base = $this->registry[$objectName]['variant-of'] ?? null;
	if (empty($base))
	    return;

	$baseDef = $this->registry[$base] ?? null;
	if (empty($baseDef))
	    throw new \ErrorException("OM: variant `$objectName`: base object `$base` is not registered");
	if (empty($baseDef['has-variants']))
	    throw new \ErrorException("OM: variant `$objectName`: base object `$base` has no 'has-variants'");

	$class = ltrim($this->registry[$objectName]['class'], '\\');
	$baseClass = ltrim($baseDef['class'], '\\');
	if (!class_exists($class))
	    throw new \ErrorException("OM: variant `$objectName`: class `$class` not found");
	if (!is_subclass_of($class, $baseClass))
	    throw new \ErrorException("OM: variant `$objectName`: class `$class` does not extend `$baseClass` (the class of `$base`)");
    }

    // =========================================================================================
    // Objects variants
    public function hasVariants($objectName) {
	if (empty($objectName))
	    throw new \ErrorException("OM::hasVariants: empty object name");

	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException("OM:hasVariants: object `$objectName` is not defined");

	return $objDef['has-variants'] ?? false;
    }

    public function isVariant($objectName) {
	if (empty($objectName))
	    throw new \ErrorException("OM::isVariant: empty object name");

	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException("OM::isVariant: object `$objectName` is not defined");

	return $objDef['variant-of'] ?? false;
    }

    //CLD: 2026-11-27T10:00:00+02:00: $query limited to the objects of variant $objectName (none: $query as given). A family's default variant ('default-variant' => true,
    //e.g. File of FileEntry) also has the documents without __variant: those stored before the family had variants, or written outside the models (GridFS uploads)
    protected function variantQuery($objectName, array $query) {
	if (!$this->isVariant($objectName))
	    return $query;
	$query['__variant'] = empty($this->getObjectDef($objectName)['default-variant']) ? $objectName : [ '$in' => [ $objectName, null ] ];
	return $query;
    }

    //the default variant of family $objectName (its 'default-variant'), null when it has none
    public function defaultVariant($objectName) {
	foreach($this->registry as $object => $objDef) {
	    if (($objDef['variant-of'] ?? null) === $objectName && !empty($objDef['default-variant']))
		return $object;
	}
	return null;
    }

    public function getVariants($objectName) {
	if (empty($objectName))
	    throw new \ErrorException("OM::getVariants: empty object name");

	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException("OM::getVariants: object `$objectName` is not defined");

	if (empty($objDef['has-variants']))
	    return [];

	$result = [];
	foreach($this->registry as $object => $objDef) {
	    if (!empty($objDef['variant-of']) && $objDef['variant-of'] == $objectName)
		$result[$object] = $objDef['class'];
	}

	return $result;
    }



    // =========================================================================================
    //the account guard: in a web request whose account is known (rt.account), the reads, updates and deletes of the objects
    //of an account (models that are not `global`) are limited to that account: a query without `aid` gets the account's, a query for another account is refused. Was: each
    //query had to add its `aid`, and one that did not reached every account's objects. Code that must reach other accounts (e.g. a sign-in, a token of another account)
    //runs inside acrossAccounts(). The console (daemon, checks, commands) is not limited

    //nesting depth of acrossAccounts()
    protected $acrossAccounts = 0;
    //[ class => bool ] whether the objects of a class are global (not of an account)
    protected $globalClasses = [];

    //runs $fn with the guard off and returns its result: $om->acrossAccounts(fn() => $om->findOne('Workflow', [ 'live_trigger.token' => $token ]))
    public function acrossAccounts(callable $fn) {
	$this->acrossAccounts++;
	try {
	    return $fn();
	} finally {
	    $this->acrossAccounts--;
	}
    }

    //whether $objectName's objects are global (the model's `global` option, set by its _init); a class that cannot be checked counts as an account's (limited)
    public function isGlobal($objectName, $objectClass) {
	$class = ltrim($objectClass, '\\');
	if (!array_key_exists($class, $this->globalClasses)) {
	    try {
		$proto = $class::create([], [ 'objectName' => $objectName, 'attachSchema' => false ]);
		$this->globalClasses[$class] = !empty($proto->config('global'));
	    } catch (\Throwable $e) {
		$this->globalClasses[$class] = false;
	    }
	}
	return $this->globalClasses[$class];
    }

    //$query limited to the current account (see above); $method names the caller in the refusal
    protected function accountQuery($objectName, $objectClass, array $query, $method) {
	if ($this->acrossAccounts > 0 || \V::app()->config('app.mode') != 'web')
	    return $query;
	$account = \V::app()->config('rt.account');
	if (empty($account->_id) || $this->isGlobal($objectName, $objectClass))
	    return $query;

	if (!array_key_exists('aid', $query)) {
	    $query['aid'] = $account->_id;
	    return $query;
	}
	$aid = $query['aid'];
	if ((is_string($aid) || $aid instanceof \MongoDB\BSON\ObjectId) && (string)$aid === (string)$account->_id)
	    return $query;

	\V::app()->log->warn("ObjectManager: refused a query of {$objectName} outside account {$account->_id} ({$method}): " . json_encode($query));
	throw new \ErrorException("{$method}: {$objectName}: query outside the current account (use acrossAccounts() where that is meant)");
    }

    //-----------------------------------------------------------------
    public static function to_oid($value) {
	if(is_null($value))
	    return null;
	try {
	    return new \MongoDB\BSON\ObjectId($value);
	} catch( \MongoDB\Driver\Exception\InvalidArgumentException $e) {
	    return null;
	}
    }

    //the _id of $query for the write methods (updateMany, updateOne, deleteOne, findOneAndUpdate): an ObjectId, or a string that is one, is an ObjectId;
    //also for find, findOne (findById) and count
    //another non-empty string is kept as it is (objects keyed by a string, e.g. McpServerSlot `<server>:<n>`); an operator array is left alone; anything else is invalid
    public static function keyIdQuery(array $query, $method) {
	if (!array_key_exists('_id', $query) || is_array($query['_id']) || $query['_id'] instanceof \MongoDB\BSON\ObjectId)
	    return $query;
	$id = self::to_oid($query['_id']);
	if ($id === null && is_string($query['_id']) && $query['_id'] !== '')
	    $id = $query['_id'];
	if ($id === null)
	    throw new \ErrorException($method . ': _id is invalid');
	$query['_id'] = $id;
	return $query;
    }

    public function create($objectName, $data = [], $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException("OM::create: unknown object: $objectName");

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//get object collection
	$collection = $objDef['collection'] ?? null;
	if (empty($collection))
	    $collection = $objectClass::_collection();

	//get object database
	$database = $objDef['database'] ?? null;
	if (empty($database))
	    $database = $objectClass::_database();

	//add
	$options['objectName'] = $objectName;
	$options['collection'] = $collection;
	$options['database'] = $database;

	return $objectClass::create($data, $options);
    }

    // $posts = $om->find('Posts', [ 'published' => true ], [ 'limit' => 10, 'skip' => 10, 'sort' => ... ]);
    //option 'arrays' => true: the documents as a list of arrays, not models (no afterFind)
    //CLD: 2026-12-13T12:00:00Z: option 'cursor' => true: the driver's cursor of arrays, read one at a time (many documents, not all in memory: e.g. an execution's whole log)
    public function find($objectName, $query = [], $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	//special case for id
	//a string _id that is not an ObjectId is kept (keyIdQuery)
	$query = self::keyIdQuery($query, __METHOD__);

	$query = $this->variantQuery($objectName, $query);

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");
	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);

	//get object collection
	$collection = $objDef['collection'] ?? null;
	if (empty($collection))
	    $collection = $objectClass::_collection();

	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");

	//get object database
	$database = $objDef['database'] ?? null;
	if (empty($database))
	    $database = $objectClass::_database();


	if (!empty($options['arrays']) || !empty($options['cursor'])) {
	    $cursor = !empty($options['cursor']);
	    unset($options['arrays'], $options['cursor'], $options['modelOptions']);
	    $found = \V::app()->mongo->selectCollection($database, $collection)->find($query, $options);
	    return $cursor ? $found : iterator_to_array($found, false);
	}

	$modelOptions = $options['modelOptions'] ?? [];
	unset($options['modelOptions']);
	$modelOptions['collection'] = $collection;
	$modelOptions['database'] = $database;

	return new DataProvider($objectName, $objectClass, $query, $options, $modelOptions);
    }

    // $post = $om->findOne('Posts', [ 'published' => true ]);
    //option 'arrays' => true: the document as an array, not a model (no afterFind)
    public function findOne($objectName, $query = [], $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	//special case for id
	//a string _id that is not an ObjectId is kept
	$query = self::keyIdQuery($query, __METHOD__);

	//also when querying by _id (a variant's findById returned an object of another variant with that id)
	$query = $this->variantQuery($objectName, $query);

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);

	//get object collection
	$collection = $objDef['collection'] ?? null;
	if (empty($collection))
	    $collection = $objectClass::_collection();

	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");

	//get object database
	$database = $objDef['database'] ?? null;
	if (empty($database))
	    $database = $objectClass::_database();

	$arrays = !empty($options['arrays']);
	unset($options['arrays']);
	$__query = new \MongoDB\Driver\Query($query, [ 'limit' => 1 ] + $options);
	$cursor = \V::app()->mongo->getManager()->executeQuery($database . '.' . $collection, $__query);
	$cursor->setTypeMap(\V::app()->mongo->driverOptions['typeMap']);
    	if (empty($result = current($cursor->toArray())))
    	    return null;
	if ($arrays)
	    return $result;

	$o = $objectClass::create($result, [
	    'database' => $database,
	    'collection' => $collection,
	    'exists' => true,
	    'objectName' => $objectName,
	]);
    	$o->afterFind();
    	return $o;
    }

    // $post = $om->findById('Posts', $id);
    public function findById($objectName, $id, $options = []) {
	return $this->findOne($objectName, [ '_id' => $id ], $options);
    }

    //removes every object of $objectName by dropping its collection (e.g. the rows of a deleted data table). Not for a variant or a family with
    //variants (they share one collection); objects are not loaded, so no model hooks run (no audit entries per object)
    public function drop($objectName) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");
	if ($this->isVariant($objectName) || $this->hasVariants($objectName))
	    throw new \ErrorException(__METHOD__ . ": $objectName shares its collection with its variants");

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	\V::app()->mongo->selectCollection($database, $collection)->drop();
    }

    //changes every object of $objectName matching $query with the MongoDB update $update (operators, or an aggregation pipeline: a list); the objects
    //are not loaded, so no model hooks or checks run (e.g. re-dating immutable log entries). Returns the number of objects changed
    //$options (the driver's, e.g. writeConcern)
    public function updateMany($objectName, array $query, array $update, array $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	//special case for id
	//a string _id that is not an ObjectId is kept (keyIdQuery)
	$query = self::keyIdQuery($query, __METHOD__);
	//a variant changes only its own objects (as find)
	$query = $this->variantQuery($objectName, $query);

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	return \V::app()->mongo->selectCollection($database, $collection)->updateMany($query, $update, $options)->getModifiedCount();
    }

    //changes ONE object of $objectName matching $query with the MongoDB update $update (as updateMany); options: upsert. Returns the number changed or
    //inserted (0 / 1). No model hooks or checks run for the change; a duplicate key (e.g. an upsert on a taken _id) throws as the driver does. An _id that is not an ObjectId
    //(e.g. a string key) is given as [ '$eq' => $id ] (a plain _id is converted)
    public function updateOne($objectName, array $query, array $update, array $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	//special case for id
	//a string _id that is not an ObjectId is kept (keyIdQuery)
	$query = self::keyIdQuery($query, __METHOD__);
	$query = $this->variantQuery($objectName, $query);

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	$result = \V::app()->mongo->selectCollection($database, $collection)->updateOne($query, $update, $options);
	return $result->getModifiedCount() + (int)$result->getUpsertedCount();
    }

    //deletes ONE object of $objectName matching $query, without loading it (no model hooks: no beforeDelete, no audit entry); returns the number
    //deleted (0 / 1). _id as in updateOne
    public function deleteOne($objectName, array $query) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	//special case for id
	//a string _id that is not an ObjectId is kept (keyIdQuery)
	$query = self::keyIdQuery($query, __METHOD__);
	$query = $this->variantQuery($objectName, $query);

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	return \V::app()->mongo->selectCollection($database, $collection)->deleteOne($query)->getDeletedCount();
    }

    //deletes every object of $objectName matching $query, without loading them (no model hooks: no beforeDelete, no audit entry; e.g. a
    //retention pass, the parts of a removed object); returns the number deleted. _id as in updateOne
    public function deleteMany($objectName, array $query) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	$query = self::keyIdQuery($query, __METHOD__);
	$query = $this->variantQuery($objectName, $query);

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	return \V::app()->mongo->selectCollection($database, $collection)->deleteMany($query)->getDeletedCount();
    }

    //changes ONE object of $objectName matching $query with the MongoDB update $update, atomically, and returns it as changed (or as it was, option
    //'returnDocument' => 'before'); null when none matches. For counters that must never repeat (e.g. Workflow::nextVersionNumber). Options: projection, sort,
    //upsert, returnDocument (after | before). No model hooks or checks run for the change
    //option 'arrays' => true: the document as an array, not a model
    public function findOneAndUpdate($objectName, array $query, array $update, array $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	//special case for id
	//a string _id that is not an ObjectId is kept (keyIdQuery)
	$query = self::keyIdQuery($query, __METHOD__);
	$query = $this->variantQuery($objectName, $query);

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	$arrays = !empty($options['arrays']);
	unset($options['arrays']);
	$options['returnDocument'] = ($options['returnDocument'] ?? 'after') === 'before'
	    ? \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_BEFORE : \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER;
	$options['typeMap'] = \V::app()->mongo->driverOptions['typeMap'];
	$result = \V::app()->mongo->selectCollection($database, $collection)->findOneAndUpdate($query, $update, $options);
	if (empty($result))
	    return null;
	if ($arrays)
	    return $result;

	$o = $objectClass::create($result, [
	    'database' => $database,
	    'collection' => $collection,
	    'exists' => true,
	    'objectName' => $objectName,
	]);
	$o->afterFind();
	return $o;
    }

    //replaces ONE object of $objectName matching $query by $model's data as save() stores it (storageDocument; no created_at
    //added); options: upsert. No model hooks run. Returns the number replaced or inserted (0 / 1). _id as in updateOne
    public function replaceOne($objectName, array $query, $model, array $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	$query = self::keyIdQuery($query, __METHOD__);
	$query = $this->variantQuery($objectName, $query);

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	$doc = $model->storageDocument($model->data());
	if ($this->isVariant($objectName))
	    $doc['__variant'] = $objectName;
	$result = \V::app()->mongo->selectCollection($database, $collection)->replaceOne($query, $doc, $options);
	return $result->getModifiedCount() + (int)$result->getUpsertedCount();
    }

    //stores new object $model (a model of $objectName) as insertMany does: its data as save() stores it (storageDocument), with
    //created_at; no model hooks run (no beforeSave, no audit entry). For writes too frequent for save() (e.g. a conversation's messages). Returns its _id (the model's own,
    //when it has one)
    //CLD: 2026-12-13T12:00:00Z: $model may also be a document built already (an array: stored as given, no created_at added; e.g. a Folder's GridFS-shaped document)
    public function insertOne($objectName, $model) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	if (is_array($model)) {
	    $doc = $model;
	} else {
	    $doc = $model->storageDocument($model->data());
	    $doc['created_at'] = $doc['created_at'] ?? new \MongoDB\BSON\UTCDateTime();
	}
	if ($this->isVariant($objectName))
	    $doc['__variant'] = $objectName;
	return \V::app()->mongo->selectCollection($database, $collection)->insertOne($doc)->getInsertedId();
    }

    //stores new objects $models (models of $objectName, e.g. checked with validates()) in one write: their data as save() stores it
    //(storageDocument), with created_at; for many objects at once (e.g. a data table import). No model hooks run (no beforeSave, no audit entry per
    //object). Returns the number stored
    //CLD: 2026-12-13T12:00:00Z: an item of $models may also be a document built already (an array: stored as given, no created_at added; e.g. an execution's log lines).
    //Option 'ignoreDuplicates' => true: written unordered, a document whose _id (or unique key) is taken already is not stored and not an error (a write retried); any other
    //failure throws as the driver does
    public function insertMany($objectName, array $models, array $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");
	if (empty($models))
	    return 0;

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	$docs = [];
	foreach($models as $m) {
	    if (is_array($m)) {
		$doc = $m;
	    } else {
		$doc = $m->storageDocument($m->data());
		$doc['created_at'] = $doc['created_at'] ?? new \MongoDB\BSON\UTCDateTime();
	    }
	    if ($this->isVariant($objectName))
		$doc['__variant'] = $objectName;
	    $docs[] = $doc;
	}
	$coll = \V::app()->mongo->selectCollection($database, $collection);
	if (empty($options['ignoreDuplicates']))
	    return $coll->insertMany($docs)->getInsertedCount();
	try {
	    return $coll->insertMany($docs, [ 'ordered' => false ])->getInsertedCount();
	} catch (\MongoDB\Driver\Exception\BulkWriteException $e) {
	    foreach($e->getWriteResult()->getWriteErrors() as $err) {
		if ($err->getCode() !== 11000)
		    throw $e;
	    }
	    return $e->getWriteResult()->getInsertedCount();
	}
    }

    //CLD: 2026-12-13T12:00:00Z: runs the driver's bulk write $ops on the objects of $objectName in one call: [ [ 'replaceOne' => [ query, document, options ] ],
    //[ 'deleteOne' => [ query ] ], ... ] (insertOne, updateOne, updateMany, replaceOne, deleteOne, deleteMany), in order unless $options['ordered'] is false. Each query is
    //treated as in the single methods (_id, variant, account guard); inserted and replacement documents are stored as given (+ __variant). No model hooks run. Returns the
    //number of objects inserted, changed, upserted or deleted; option 'matched' => true: those matched by the updates and replaces instead (changed or not; e.g. a Data
    //Table upsert's updated rows)
    public function bulkWrite($objectName, array $ops, array $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");
	if (empty($ops))
	    return 0;

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	$matched = !empty($options['matched']);
	unset($options['matched']);
	$variant = $this->isVariant($objectName);
	$write = [];
	foreach($ops as $op) {
	    $type = key($op);
	    $args = array_values((array)current($op));
	    if (!in_array($type, [ 'insertOne', 'updateOne', 'updateMany', 'replaceOne', 'deleteOne', 'deleteMany' ], true))
		throw new \ErrorException(__METHOD__ . ": unknown operation: $type");
	    if ($type !== 'insertOne') {
		$query = self::keyIdQuery((array)($args[0] ?? []), __METHOD__);
		$query = $this->variantQuery($objectName, $query);
		//the account guard (accountQuery)
		$args[0] = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);
	    }
	    if ($variant && $type === 'insertOne')
		$args[0]['__variant'] = $objectName;
	    if ($variant && $type === 'replaceOne')
		$args[1]['__variant'] = $objectName;
	    $write[] = [ $type => $args ];
	}
	$result = \V::app()->mongo->selectCollection($database, $collection)->bulkWrite($write, $options);
	if ($matched)
	    return $result->getMatchedCount();
	return $result->getInsertedCount() + $result->getModifiedCount() + (int)$result->getUpsertedCount() + $result->getDeletedCount();
    }

    //CLD: 2026-12-13T14:00:00Z: creates index $keys (options: the driver's, e.g. unique, name) on the collection of $objectName outside its class's static $indexes (e.g. a
    //Data Table's key column, made when first used); one that exists does nothing. Returns the index's name
    public function createIndex($objectName, array $keys, array $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");
	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	return \V::app()->mongo->selectCollection($database, $collection)->createIndex($keys, $options);
    }

    //runs aggregation $pipeline on the objects of $objectName => the result documents, as arrays. The account guard and the variant apply to
    //a first $match stage (one is added when the pipeline starts otherwise); a stage that reads other collections ($lookup, $unionWith) is not guarded
    public function aggregate($objectName, array $pipeline, array $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	$match = isset($pipeline[0]['$match']) ? (array)array_shift($pipeline)['$match'] : [];
	$match = self::keyIdQuery($match, __METHOD__);
	$match = $this->variantQuery($objectName, $match);
	//the account guard (accountQuery)
	$match = $this->accountQuery($objectName, $objectClass, $match, __METHOD__);
	if ($match)
	    array_unshift($pipeline, [ '$match' => $match ]);

	$collection = $objDef['collection'] ?? $objectClass::_collection();
	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");
	$database = $objDef['database'] ?? $objectClass::_database();

	return iterator_to_array(\V::app()->mongo->selectCollection($database, $collection)->aggregate($pipeline, $options), false);
    }

    public function count($objectName, $query = [], $options = []) {
	$objDef = $this->getObjectDef($objectName);
	if (empty($objDef))
	    throw new \ErrorException(__METHOD__ . ": unknown object: $objectName");

	//special case for id
	//a string _id that is not an ObjectId is kept
	$query = self::keyIdQuery($query, __METHOD__);

	//a variant counts only its own objects
	$query = $this->variantQuery($objectName, $query);

	//get object collection
	$objectClass = $objDef['class'] ?? null;
	if (empty($objectClass))
	    throw new \ErrorException(__METHOD__ . ": empty class for object: $objectName");

	//the account guard (accountQuery)
	$query = $this->accountQuery($objectName, $objectClass, $query, __METHOD__);

	$collection = $objDef['collection'] ?? null;
	if (empty($collection))
	    $collection = $objectClass::_collection();

	if (empty($collection))
	    throw new \ErrorException("Unknown collection for: $objectName");

	//get object database
	$database = $objDef['database'] ?? null;
	if (empty($database))
	    $database = $objectClass::_database();

	//countDocuments (count() is deprecated)
	return \V::app()->mongo->selectCollection($database, $collection)->countDocuments($query, $options);
    }

    //creates the indexes every model declares (static $indexes of its class, plugins' models included);
    //creating an index that exists does nothing. Returns [ [ 'label' => collection keys options, 'name' => index name | null, 'error' => message | null ], ... ]
    public function createIndexes() {
	$done = [];
	$result = [];
	foreach($this->registry as $objectName => $def) {
	    $class = $def['class'] ?? null;
	    //models only: no field types, no variants (they share their family's collection and indexes)
	    if (empty($class) || !empty($def['field']) || !empty($def['variant-of']) || !class_exists($class) || !is_subclass_of($class, '\sys\BaseModel'))
		continue;
	    if (empty($class::$indexes))
		continue;
	    $database = $def['database'] ?? $class::_database();
	    $collection = $def['collection'] ?? $class::_collection();
	    if (empty($collection) || isset($done["{$database}.{$collection}"]))
		continue;
	    $done["{$database}.{$collection}"] = true;

	    $coll = \V::app()->mongo->selectCollection($database, $collection);
	    foreach($class::$indexes as $index) {
		$keys = $index[0];
		$options = $index[1] ?? [];
		$label = $collection . ' ' . json_encode($keys) . ($options ? ' ' . json_encode($options) : '');
		try {
		    $result[] = [ 'label' => $label, 'name' => $coll->createIndex($keys, (array)$options), 'error' => null ];
		} catch (\Throwable $e) {
		    $result[] = [ 'label' => $label, 'name' => null, 'error' => $e->getMessage() ];
		}
	    }
	}
	return $result;
    }
}
