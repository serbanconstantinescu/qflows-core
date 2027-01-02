<?php

//the license notice of Lithium (li3): parts of this file (the validation and errors methods) are ported from lithium\data\Model and lithium\data\Entity
/*
 * Copyright (c) 2009, Union of RAD http://union-of-rad.org
 * All rights reserved.
 *
 * Redistribution and use in source and binary forms, with or without modification,
 * are permitted provided that the following conditions are met:
 *
 *     * Redistributions of source code must retain the above copyright notice,
 * 		this list of conditions and the following disclaimer.
 *     * Redistributions in binary form must reproduce the above copyright notice,
 * 		this list of conditions and the following disclaimer in the documentation
 * 		and/or other materials provided with the distribution.
 *     * Neither the name of Lithium, Union of Rad, nor the names of its contributors
 * 		may be used to endorse or promote products derived from this software
 * 		without specific prior written permission.
 *
 * THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND
 * ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
 * WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE DISCLAIMED.
 * IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE LIABLE FOR ANY DIRECT,
 * INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES (INCLUDING,
 * BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES; LOSS OF USE,
 * DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY
 * OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING
 * NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE,
 * EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
 */

namespace sys;

class BaseModel {
    protected static $collection = null;

    //the validation rules
    public $validates = [];

    //schema
    public $schema = [];

    //object configuration
    protected $_config = [];

    // Associative array of the entity's fields and values.
    //including what to unset and array members that were accessed by ref.
    protected $_data = [];
    protected $_errors = [];
    protected $_updated = [];
    protected $_odata = [];
    protected $_by_ref = [];
    protected $_unset = [];

    //whether to compare values when assignment is made; used just initially when creating object
    //do not mess with this
    public $_trackChanges = true;

    //the object that we are instantiated (the called class, short name)
    public $__objectName = null;

    public static function _collection() {
	return static::$collection;
    }

    public static function _database() {
	return \V::app()->mongo->database;
    }

    //the indexes of this model's collection: [ [ keys, options ], ... ] (e.g. [ [ 'aid' => 1, 'project' => 1 ], [] ]) (created by `v sys::indexes`)
    public static $indexes = [];


    /**
     * Creates a new record object with default values.
     *
     * Options defined:
     * - 'data' _array_: Data to enter into the record. Defaults to an empty array.
     *
     * @param array $config
     * @return object Record object.
     */
    public function __construct(array $config = []) {
	$this->_config = $config['options'] ?? [];

	//the objectName
	$this->__objectName = $this->_config['objectName'] ?? (new \ReflectionClass($this))->getShortName();

	if (!isset($this->_config['init']))
	    $this->_config['init'] = true;
	if (!isset($this->_config['exists']))
	    $this->_config['exists'] = false;
	if (!isset($this->_config['attachSchema']))
	    $this->_config['attachSchema'] = true;
	if (!isset($this->_config['global']))
	    $this->_config['global'] = false;

	//the data
	$this->_trackChanges = false;
	$this->data($config['data'] ?? []);
	$this->_trackChanges = true;

	$this->_odata = $this->_data;
	$this->_updated = [];
	$this->_by_ref = [];

	//validation rules
	$this->validates = $config['validates'] ?? [];

	if ($this->_config['init'])
	    $this->_init();
    }

    // $obj = MyModel::create($data, $options);
    public static function create($data = [], $options = []) {
	$class = get_called_class();
	return new $class(compact('data', 'options'));
    }

    public function _init() {
	if ($this->_config['attachSchema'])
	    $this->attachSchema();
    }

    // ------------------------------------------------------------------------------------
    //helpers and utilities
    public function getObjectName() {
	if (empty($this->__objectName))
	    $this->__objectName = (new \ReflectionClass($this))->getShortName();
	return $this->__objectName;
    }

    //setter/getter
    public function config($name, $value = null) {
	if ($name === null)
	    return null;

	//get config parameter 'name'
	if ($value === null) {
	    if (!array_key_exists($name, $this->_config))
		$this->_config[$name] = null;
	    return $this->_config[$name];
	}

	//value is not null set it
	return $this->_config[$name] = $value;
    }

    // A flag indicating whether or not this record exists.
    public function exists() {
	if (isset($this->_config['exists']))
	    return $this->_config['exists'];
	return false;
    }

    public function modified() {
	//foreach key in __ref_updated, check if values differ
	foreach($this->_by_ref as $key) {
	    if (!$this->valuesAreIdentical($this->_data[$key], $this->_odata[$key] ?? null ))
		return true;
	}
	return !empty($this->_updated);
    }

    //get the old object data
    public function odata() {
	return $this->_odata;
    }

    //get the modified data
    public function updated() {
	$_by_ref = [];

	//foreach key in __ref_updated, check if values differ
	foreach($this->_by_ref as $key) {
	    if (!$this->valuesAreIdentical($this->_data[$key], $this->_odata[$key] ?? null ))
		$_by_ref[$key] = $this->_data[$key];
	}
	return array_merge($this->_updated, $_by_ref);
    }

    //get key
    public function key() {
	if (isset($this->_config['exists']))
	    return $this->_id;
	return false;
    }

    public function getSystemSchema() {
	return [
	    [
		'key' => 'created_at',
		'type' => 'datetime',
		'label' => 'Created at',
		'perm:read' => 'everybody',
		'perm:update' => 'nobody',
		'perm:delete' => 'nobody',
		//never in forms
		'showInForms' => false,
	    ],
	    [
		'key' => 'updated_at',
		'type' => 'datetime',
		'label' => 'Updated at',
		'perm:read' => 'everybody',
		'perm:update' => 'nobody',
		'perm:delete' => 'nobody',
		//never in forms
		'showInForms' => false,
	    ],
	];
    }

    //by default it will search for schema in DB
    public function getSchema() {
	//the stored fields' definitions cached by the ObjectManager, a new Field each (they are bound to this object)
	$schema = [];
	foreach(\V::app()->om->fieldDefs($this->getObjectName()) as $fDef)
	    $schema[] = \sys\fields\Field::create($fDef, [ 'exists' => true, 'objectName' => 'Field' ]);
	foreach($this->getSystemSchema() as $fDef)
	    $schema[] = \sys\fields\Field::create($fDef);

	return $schema;
    }

    public function afterAttachSchema() {
    }

    //the schema's fields are made once per model class, object name and account (prototypes, unbound) and cloned for each object; making them
    //(Field::create for each field of each object) was most of the cost of loading an object (e.g. a Workflow 0.21 ms, of which ~0.14 the fields). A model whose
    //getSchema() differs between its objects, or within a request (e.g. choices read from the registry or the database), sets $cacheSchema = false.
    //Forgotten by resetSchemaCache (ObjectManager::resetCache: a Field / DataTableDef changed, the daemon before each job)
    protected static $cacheSchema = true;
    private static $schemaPrototypes = [];

    public static function resetSchemaCache() {
	self::$schemaPrototypes = [];
    }

    // executed in object context, attaches a schema
    public function attachSchema($schema = []) {
	//\V::app()->log->debug('BaseModel::attachSchema: enter. current objectName=' . $this->getObjectName());
	//check if already attached
	if (!empty($this->schema))
	    return;

	if (empty($schema) && static::$cacheSchema) {
	    //clones of the cached prototypes
	    $key = static::class . '|' . $this->getObjectName() . '|' . (\V::app()->config('rt.account')->_id ?? '');
	    if (!isset(self::$schemaPrototypes[$key]))
		self::$schemaPrototypes[$key] = array_map(fn($fDef) => is_object($fDef) ? $fDef : \sys\fields\Field::create($fDef), $this->getSchema());
	    $schema = array_map(fn($p) => clone $p, self::$schemaPrototypes[$key]);
	} else {
	    //if no provided schema, get model schema
	    $schema = (empty($schema) ? $this->getSchema() : []);
	}

	foreach ($schema as $fDef) {
	    $f = (!is_object($fDef) ? \sys\fields\Field::create($fDef) : $fDef);
	    $f->bindTo($this);
	    $this->schema[$f->key] = $f;
	}

	$this->afterAttachSchema();
    }


    //--------------------------------------------------------------------------------------
    /**
     * Allows several properties to be assigned at once or return the current data, i.e.:
     * {{{
     * $record->data(array('title' => 'Lorem Ipsum', 'value' => 42, '__notassigned' => '5555'));
     * $data = $record->data();
     * keys beginning with '__' will not be assigned!!!
     * }}}
     *
     * @param array $data An associative array of fields and values to assign to this `Entity`
     *        instance.
     * @return void
     */

    //default string form of an object: its `name` value, else its id; models override it (User, Project, File, ...)
    //read from _data: some subclasses (fields) declare a `$name` property of their own
    public function __toString() {
	$name = $this->_data['name'] ?? null;
	if (is_scalar($name) && (string)$name !== '')
	    return (string)$name;
	return (string)($this->_data['_id'] ?? '');
    }

    public function data($data = null) {
	switch(true) {
	    //get all data
	    case ($data === null):
		return $this->_data;
		break;
	    //array => set
	    case is_array($data):
		foreach ($data as $name => $value)
		    $this->__set($name, $value);
		return;
		break;
	    //string, no dot
	    case is_string($data) && !strpos($data, '.'):
		return $this->__get($data);
		break;
	    //string, with dot
	    case is_string($data) && strpos($data, '.'):
		$data = explode('.', $data);
		$first = array_shift($data);
		$rv = $this->__get($first);
		$cur = & $rv;
		if (!is_array($cur))
		    $cur = [ $cur ];
		foreach ($data as $seg) {
		    if (!isset($cur[$seg]))
			return null;

		    $cur = $cur[$seg];
		}
		return $cur;
		break;
	}
    }

    // -----------------------------------------------------------------------------------
    // setter, getter and helpers

    public function valuesAreIdentical($a, $b) {
	//CLD: 2026-11-30T12:00:00Z: before serializing: === (immediate for an array not written since it was read) and lists of other sizes (an appended list, e.g. a Loop's results each pass)
	if ($a === $b)
	    return true;
	if (is_array($a) && is_array($b) && count($a) !== count($b))
	    return false;
	if($a instanceof \MongoDB\BSON\UTCDateTime)
	    $a = $a->toDateTime()->getTimestamp();
	if($b instanceof \MongoDB\BSON\UTCDateTime)
	    $b = $b->toDateTime()->getTimestamp();

	if ($a instanceof \MongoDB\BSON\ObjectId)
	    $a = (string)$a;
	if ($b instanceof \MongoDB\BSON\ObjectId)
	    $b = (string)$b;

	if (is_array($a)) {
	    $a = serialize($a);
	}
	if (is_array($b)) {
	    $b = serialize($b);
	}

        if (gettype($a) != gettype($b))
    	    return false;

        return $a === $b;
    }

    public function __set($name, $value = null) {
	//if only a single argument was given and that is an array, call self foreach key => value pair
	if (is_array($name) && !$value) {
	    array_map([ &$this, '__set' ], array_keys($name), array_values($name));
	    return;
	}

	//check if there is a field by this name and cast if necesarry
	$field = $this->schema[$name] ?? null;

	if (!empty($field))
	    $value = $field->cast($value);

	if (!$this->_trackChanges) {
	    $this->_data[$name] = $value;
	} else {
	    $old_value = $this->_odata[$name] ?? null;
	    $crt_value = $this->_data[$name] ?? null;
	
	    if (!$this->valuesAreIdentical($value, $old_value) || !$this->valuesAreIdentical($value, $crt_value)) {
		$this->_updated[$name] = $value;
		$this->_data[$name] = $value;
	    }
	}
    }

    public function &__get($name) {
	if (isset($this->_data[$name])) {
	    //we cannot determine the change if modifing an array (smth like: $object->arr[1] = ....)
	    if (is_array($this->_data[$name]) && $this->_trackChanges) {
		$this->_by_ref[] = $name;
	    }
	    return $this->_data[$name];
	}

	$null = null;
	return $null;
    }

    // * Overloading for calling `isset()` or `empty()` on inaccessible properties.
    public function __isset($name) {
	return isset($this->_data[$name]);
    }

    public function __unset($name) {
	unset($this->_data[$name]);
	$this->_unset[$name] = 1;
    }




    //-------------------------------------------------------------------------------------------
    /**
     * An important part of describing the business logic of a model class is defining the
     * validation rules. In Lithium models, rules are defined through the `$validates` class
     * property, and are used by this method before saving to verify the correctness of the data
     * being sent to the backend data source.
     *
     * Note that these are application-level validation rules, and do not
     * interact with any rules or constraints defined in your data source. If such constraints fail,
     * an exception will be thrown by the database layer. The `validates()` method only checks
     * against the rules defined in application code.
     *
     * This method uses the `Validator` class to perform data validation. An array representation of
     * the entity object to be tested is passed to the `check()` method, along with the model's
     * validation rules. Any rules defined in the `Validator` class can be used to validate fields.
     * See the `Validator` class to add custom rules, or override built-in rules.
     *
     * @see lithium\data\Model::$validates
     * @see lithium\util\Validator::check()
     * @see lithium\data\Entity::errors()
     * @param string $entity Model entity to validate. Typically either a `Record` or `Document`
     *        object. In the following example:
     *        {{{
     *            $post = Posts::create($data);
     *            $success = $post->validates();
     *        }}}
     *        The `$entity` parameter is equal to the `$post` object instance.
     * @param array $options Available options:
     *        - `'rules'` _array_: If specified, this array will _replace_ the default
     *          validation rules defined in `$validates`.
     *        - `'events'` _mixed_: A string or array defining one or more validation
     *          _events_. Events are different contexts in which data events can occur, and
     *          correspond to the optional `'on'` key in validation rules. For example, by
     *          default, `'events'` is set to either `'create'` or `'update'`, depending on
     *          whether `$entity` already exists. Then, individual rules can specify
     *          `'on' => 'create'` or `'on' => 'update'` to only be applied at certain times.
     *          Using this parameter, you can set up custom events in your rules as well, such
     *          as `'on' => 'login'`. Note that when defining validation rules, the `'on'` key
     *          can also be an array of multiple events.
     * @return boolean Returns `true` if all validation rules on all fields succeed, otherwise
     *         `false`. After validation, the messages for any validation failures are assigned to
     *         the entity, and accessible through the `errors()` method of the entity object.
     * @filter
     */
    /**
     * Criteria for data validation.
     *
     * Example usage:
     * {{{
     * public $validates = array(
     *     'title' => 'please enter a title',
     *     'email' => array(
     *         array('notEmpty', 'message' => 'Email is empty.'),
     *         array('email', 'message' => 'Email is not valid.'),
     *     )
     * );
     * }}}
     *
     * @var array
     */
    public function validates($options = []) {
	//add aid validation
	if (empty($this->_config['global']))
	    $this->validates['aid'] = [
		[ 'notEmpty', 'message' => 'inconsistency: aid is empty' ],
	    ];

	$defaults = [
	    'rules' => $this->validates,
	    'events' => $this->_config['exists'] ? 'update' : 'create',
	];
	$options += $defaults;
	$this->errors(false);

	$rules = $options['rules'];
	unset($options['rules']);

	$errors = \util\Validator::check($this->data(), $rules, $options);

	//the fields' own validation (e.g. Field_nested: the nested objects, errors keyed `<key>.<nested key>`)
	foreach($this->schema as $f) {
	    foreach($f->validateBinding($options['events']) as $key => $messages)
		$errors[$key] = array_merge($errors[$key] ?? [], (array)$messages);
	}

	if ($errors)
	    $this->errors($errors);

	$result = empty($errors);

	return $result;
    }

    /**
     * Access the errors of the record.
     *
     * @see lithium\data\Entity::$_errors
     * @param array|string $field If an array, overwrites `$this->_errors` if it is empty,
     *        if not, merges the errors with the current values. If a string, and `$value`
     *        is not `null`, sets the corresponding key in `$this->_errors` to `$value`.
     *        Setting `$field` to `false` will reset the current state.
     * @param string $value Value to set.
     * @return mixed Either the `$this->_errors` array, or single value from it.
     */

    public function errors($field = null, $value = null) {
	if ($field === false) {
	    return ($this->_errors = []);
	}
	if ($field === null) {
	    return $this->_errors;
	}
	if (is_array($field)) {
	    return ($this->_errors = array_merge_recursive($this->_errors, $field));
	}
	if ($value === null && isset($this->_errors[$field])) {
	    return $this->_errors[$field];
	}
	if ($value !== null) {
	    if (array_key_exists($field, $this->_errors)) {
		$current = $this->_errors[$field];
		return ($this->_errors[$field] = array_merge((array) $current, (array) $value));
	    }
	    return ($this->_errors[$field] = $value);
	}
	return $value;
    }

    //the label of an error key of errors(): its field's label; a nested path (Field_nested: `conditions.0.left`) through the nested fields'
    //labels ("Condition 1: Test"); a key without a field: the key itself
    public function errorLabel($key) {
	$parts = explode('.', (string)$key);
	$f = $this->schema[array_shift($parts)] ?? null;
	return $f ? $f->pathLabel($parts) : (string)$key;
    }

    //$check_permissions = user input (a posted form): only the form fields (showInForms) the user may update; other keys are ignored
    //(e.g. a posted `project` or `status`). Without it: every schema field (internal assignments)
    public function assign($data = [], $check_permissions = false) {
	foreach((is_array($data) ? $data : []) as $key => $user_value) {
	    //ignore unknown fields
	    if (!array_key_exists($key, $this->schema))
		continue;

	    $field = $this->schema[$key];
	    //an empty input does not clear an encrypted field (forms never show its value: empty = keep)
	    if (!empty($field->encrypt) && ($user_value === '' || $user_value === null))
		continue;
	    //the field's update permission is what inputs and forms use (perm:update: nobody / everybody / permission)
	    if ($check_permissions && (!$field->showInForms || !$field->checkAccess(\V::app()->user->_id, 'update')))
		continue;

	    $this->$key = $field->cast($user_value);
	}
    }

    //CLD: 2027-01-02T21:30:00+02:00: the account of a stored object, added to the query save() and delete() write with (not of a `global` model): its `aid` as loaded, so a document of
    //another account, or moved to one meanwhile, is not written. Loaded without it (a projection): looked for without one (null), refused by notOfAccount() when not found
    protected function accountFilter() {
	return !empty($this->_config['global']) ? [] : [ 'aid' => $this->_odata['aid'] ?? null ];
    }

    //no document matched: an object loaded without its `aid` is an error of the code (false would pass for a document gone)
    private function notOfAccount($method) {
	if (empty($this->_config['global']) && empty($this->_odata['aid']))
	    $this->refuseWrite("{$method}: {$this->getObjectName()} {$this->_data['_id']}: loaded without its aid, or gone");
    }

    private function refuseWrite($message) {
	\V::app()->log->error($message);
	throw new \ErrorException($message);
    }

    public function save($options = [] ) {
	$options += [ 'fsync' => false ];

	$collection = $this->_config['collection'] ?? static::_collection();
	$database = $this->_config['database'] ?? static::_database();

	$coll = \V::app()->mongo->selectCollection($database, $collection);

	$this->beforeSave();

	if ($this->exists()) {
	    //the arrays changed by reference are added to _updated BEFORE the update set is built
	    //foreach key in _by_ref, check if values differ
	    //CLD: 2026-11-22T12:00:00Z: a key already changed is saved with its current value without comparing it (a large array: serialized twice)
	    foreach(array_unique($this->_by_ref) as $key) {
		if (array_key_exists($key, $this->_data) && (array_key_exists($key, $this->_updated) || !$this->valuesAreIdentical($this->_data[$key], $this->_odata[$key] ?? null)))
		    $this->_updated[$key] = $this->_data[$key];
	    }

	    //update: build the update set
	    $__update = [];
	    if (!empty($this->_updated))
		$__update['$set'] = $this->_updated;
	    if (!empty($this->_unset))
		$__update['$unset'] = $this->_unset;

	    if (empty($__update))
		return true;
	    //CLD: 2027-01-02T21:30:00+02:00: an object stays in its account
	    if (empty($this->_config['global']) && (isset($__update['$unset']['aid'])
		|| (array_key_exists('aid', $__update['$set'] ?? []) && !empty($this->_odata['aid']) && (string)$__update['$set']['aid'] !== (string)$this->_odata['aid'])))
		$this->refuseWrite(__METHOD__ . ": {$this->getObjectName()} {$this->_data['_id']}: its aid cannot be changed");
	    //CLD: 2027-01-02T17:00:00+02:00: before any write, also ObjectManager's ([ object name ]): a hook may refuse it (plugins\MultiTenant: "view as" is read-only)
	    \V::app()->hooks->applyHook('model:before-write', [ $this->getObjectName() ]);

	    //the values before the change of the changed keys (model:after-save hook, e.g. the audit log)
	    $before = [];
	    foreach(array_merge(array_keys($__update['$set'] ?? []), array_keys($__update['$unset'] ?? [])) as $key)
		$before[$key] = $this->_odata[$key] ?? null;

	    $__update['$set']['updated_at'] = new \MongoDB\BSON\UTCDateTime();
	    //stored forms of the values (e.g. encrypted fields)
	    $__update['$set'] = $this->storageDocument($__update['$set']);

	    //update
	    try {
		//CLD: 2026-12-12T12:00:00Z: $options['filter']: what the document must match too (e.g. WfExecution: not cancelled meanwhile); not matched: false, as a document gone
		$result = $coll->updateOne([ '_id' => $this->_data['_id'] ] + $this->accountFilter() + (array)($options['filter'] ?? []), $__update, [ 'upsert' => false ]);

		if ($result->getMatchedCount() == 1) {
		    $this->_updated = [];
		    //what is saved is the new original (changes are counted from it)
		    $this->savedState();
		    $this->afterSave();
		    //after the model's own afterSave: [ $this, values before the change ]
		    \V::app()->hooks->applyHook('model:after-save', [ $this, $before ]);
		    return true;
		}
	    } catch (\Exception $e) {
		\V::app()->log->debug('QModel::save: error: message=' . $e->getMessage());
		\V::app()->log->debug('QModel::save: error: data:' . print_r($this->_updated, true));
		throw new \ErrorException($e->getMessage());
	    }
	    $this->notOfAccount(__METHOD__);
	    //the document is gone
	    return false;
	} else {
	    //insert
	    //CLD: 2027-01-02T21:30:00+02:00: save() does not validate: an object of an account is not stored without it
	    if (empty($this->_config['global']) && empty($this->_data['aid']))
		$this->refuseWrite(__METHOD__ . ": {$this->getObjectName()}: no aid");
	    \V::app()->hooks->applyHook('model:before-write', [ $this->getObjectName() ]);
	    $this->_data['created_at'] = new \MongoDB\BSON\UTCDateTime();
	    try {
		//stored forms of the values (e.g. encrypted fields)
		$result = $coll->insertOne($this->storageDocument($this->_data));
		if ($result->getInsertedCount() == 1) {
		    $this->_updated = [];
		    $this->_data['_id'] = $result->getInsertedId();
		    $this->_config['exists'] = true;
		    //what is saved is the new original
		    $this->savedState();
		    $this->afterSave();
		    //after the model's own afterSave: [ $this, null = created ]
		    \V::app()->hooks->applyHook('model:after-save', [ $this, null ]);
		    return true;
		}
	    } catch (\Exception $e) {
		\V::app()->log->debug('QModel::save: error: message=' . $e->getMessage());
		\V::app()->log->debug('QModel::save: error: data:' . print_r($this->_updated, true));
		throw new \ErrorException($e->getMessage());
	    }
	}
    }

    public function delete($options = []) {
	if (($this->_config['exists'] === false) || !isset($this->_data['_id'])) {
	    $this->_data = [];
	    $this->_config['exists'] = false;
	    return true;
	}

	//convert id to a MongoId Object
	//a string _id that is not an ObjectId is kept (ObjectManager::keyIdQuery)
	$id = \sys\ObjectManager::keyIdQuery([ '_id' => $this->_data['_id'] ], __METHOD__)['_id'];

	\V::app()->hooks->applyHook('model:before-write', [ $this->getObjectName() ]);
	$this->beforeDelete();

	$collection = $this->_config['collection'] ?? static::_collection();
	$database = $this->_config['database'] ?? static::_database();

	$coll = \V::app()->mongo->selectCollection($database, $collection);
	$result = $coll->deleteOne([ '_id' => $id ] + $this->accountFilter(), $options);

	if ($result->getDeletedCount() == 1) {
	    //the deleted document for the model:after-delete hook (e.g. the audit log): [ $this, its data ]
	    $data = $this->_data;
	    $this->_config['exists'] = false;
	    $this->_data = [];
	    \V::app()->hooks->applyHook('model:after-delete', [ $this, $data ]);
	    return true;
	}

	$this->notOfAccount(__METHOD__);
	return false;
    }



    //the model hooks call the fields' hooks (Field::afterBindingFind, afterBindingSave, beforeBindingDelete; beforeBindingSave is
    //applied by save() to the document it writes, see storageDocument); models overriding them call parent::
    public function afterFind() {
	foreach($this->schema as $f)
	    $f->afterBindingFind();
    }
    public function beforeDelete() {
	foreach($this->schema as $f)
	    $f->beforeBindingDelete();
    }
    public function beforeSave() {
    }
    public function afterSave() {
	foreach($this->schema as $f)
	    $f->afterBindingSave();
    }

    //the document as written to the database: each schema field gives its stored value (Field::beforeBindingSave: e.g. encrypted); the
    //model's data is not changed (an early return / failed save never leaves stored forms in it)
    public function storageDocument(array $doc) {
	foreach($doc as $key => $value) {
	    if (isset($this->schema[$key]))
		$doc[$key] = $this->schema[$key]->beforeBindingSave($value);
	}
	return $doc;
    }

    //after a save: the data is the original, nothing pending (changed arrays, unsets)
    protected function savedState() {
	$this->_odata = $this->_data;
	$this->_by_ref = [];
	$this->_unset = [];
    }

    //sets a value as loaded from the database (not a change: not saved again); used by Field::afterBindingFind
    public function loadValue($key, $value) {
	$this->_data[$key] = $value;
	$this->_odata[$key] = $value;
    }

    //CLD: 2026-12-05T10:00:00+02:00: the value of `$key` as a plain value for workflows, agents and MCP, by its field (Field::value: ids as text, dates as ISO 8601 in the app
    //timezone, a date field's as YYYY-MM-DD; $dates: dates as DateTimeImmutable); a key without a field (or a model without its schema) the generic way. No access check, no masking
    public function value($key, $dates = false) {
	static $plain = null;
	$field = $this->schema[$key] ?? ($plain ??= new \sys\fields\Field([]));
	return $field->value($this->$key, $dates);
    }

    //the value of `$key` as written to the audit log (models\AuditLog); models override it for values too large or unreadable as such
    //(e.g. Workflow `nodes`: a summary)
    public function auditValue($key, $value) {
	return $value;
    }

    //keys of the fields stored encrypted ('encrypt' => true)
    public function encryptedFields() {
	return array_keys(array_filter($this->schema, fn($f) => !empty($f->encrypt)));
    }


    //deref on object field
    public function deref($key) {
        $attr = $this->schema[$key] ?? null;
        if (empty($attr))
            return null;

        if (empty($objectName = $attr->object))
	    return $this->$key;

	if (empty($objDef = \V::app()->om->getObjectDef($objectName)))
	    return null;

        $value = $this->$key;
        if (empty($value))
            return $attr->multiple ? [] : null;

	//simple values first
	if (!$attr->multiple)
            return \V::app()->om->findById($objectName, $value);

        if (!is_array($value))
            $value = [ $value ];

	$result = [];
        foreach($value as $__value) {
            if (!empty($__value)) {
        	if (!empty($o = \V::app()->om->findById($objectName, $__value)))
        	    $result[] = $o;
	    }
        }

	return $result;
    }

    //override in child classes
    public function checkAccess($userId, $permName, $params = []) {
	return false;
    }
}