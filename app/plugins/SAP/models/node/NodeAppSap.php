<?php

/*
    the base of every SAP step of the plugin (not registered itself), for each SAP product its own base under it (NodeAppSapCpi: SAP Cloud Integration; later SAP Business One,
    S/4HANA OData), as the core's integration bases (models\node\NodeAppShopify) and RegionalRO's NodeAppRo:
	- the shape: one input, `success` (+ `error` when On error is "Continue on the `error` output"); in the picker's group SAP
	- the settings: the credential (of static::$capability, labelled $credentialLabel), the operation (static::OPERATIONS; one: not shown), the operation's own settings
	    (operationFields(): each shown for its operations), At most (the lists: LISTS), timeout, result variable, on error
	- execute(): makeClient() (the product's base: $this->client), then runOperation() (the step); the result in the variable, logged as
	    "<label> <operation>: <summary> (<n> ms)"; a \RuntimeException (SAP's errors, no connection, a value that cannot be used) follows On error; other errors fail the step
	- helpers: jsonOf() (a JSON setting), textOf(), fileContent() (a project file: { id } of another step, or its id), saveFile() (a file saved in the project's Files),
	    listResult() (a list as At most cuts it), apiFields() / apiCall() (Call the API: method, path, query, body)
    The steps' operations can be AI steps' tools (models\node\AgentToolTrait; util\agent\Tools via the plugin's hook agent:families): WRITES the operations that change something
*/

namespace plugins\SAP\models\node;

abstract class NodeAppSap extends \models\wf\WfNode {
    use \models\node\AgentToolTrait;

    public static $type = 'app';
    public static $icon = 'bi-diagram-3';
    public static $category = 'sap';
    public static $inputs = 1;
    public static $outputs = 1;
    public static $outPorts = [ 'field' => 'onError', 'values' => [ 'output' => [ 'success', 'error' ] ] ];

    public static $defaultOperation = '';
    public static $defaultVariable = 'sap';

    //the capability of the step's credential, its label
    public static $capability = '';
    public static $credentialLabel = 'SAP credential';

    const OPERATIONS = [];
    const LISTS = [];
    const MAX_ITEMS = 10000;
    const MAX_TIMEOUT = 600;
    const DEFAULT_TIMEOUT = 60;
    //the largest file read from the project's Files or saved there
    const MAX_FILE = 50 * 1024 * 1024;

    //the run: the credential, its client, the start
    protected $cred = null;
    protected $client = null;
    protected $start = 0;

    //the operation: [ result, summary for the log ]; $text($key): a setting as trimmed text, $value($key): its value ({{ }} evaluated)
    abstract protected function runOperation($operation, \Closure $text, \Closure $value);

    //the client of the credential, for $timeout seconds
    abstract protected function makeClient($cred, $timeout);

    protected static function operationFields() {
	return [];
    }

    // ------------------------------------------------------------------------------------
    //settings

    public static function credentialChoices() {
	$choices = [];
	if (\V::app()->config('app.mode') == 'web' && !\V::app()->user->isGuest && !empty(\V::app()->user->crtProject))
	    foreach(\models\Credential::choicesFor(static::$capability, \V::app()->config('rt.account')->_id ?? null, \V::app()->user->crtProject) as $c)
		$choices[$c['value']] = $c['label'];
	return $choices;
    }

    public static function configSchema() {
	$fields = [
	    [
		'key' => 'credential',
		'type' => 'select',
		'label' => static::$credentialLabel,
		'choices' => static::credentialChoices(),
		'help' => 'A credential of the project',
		'required' => true,
	    ],
	];
	if (count(static::OPERATIONS) > 1)
	    $fields[] = [
		'key' => 'operation',
		'type' => 'select',
		'label' => 'Operation',
		'required' => true,
		'default' => static::$defaultOperation,
		'choices' => static::OPERATIONS,
	    ];
	foreach(static::operationFields() as $f) {
	    $ops = $f['ops'] ?? null;
	    unset($f['ops']);
	    $f += [ 'default' => '' ];
	    if ($ops !== null && count(static::OPERATIONS) > 1) {
		$f['ui'] = ($f['ui'] ?? []) + [ 'showIf' => [ 'key' => 'operation', 'operator' => 'in', 'value' => $ops ] ];
		if (!empty($f['required'])) {
		    unset($f['required']);
		    $f['requiredIf'] = [ 'if' => 'operation', 'in' => $ops ];
		}
	    }
	    $fields[] = $f;
	}
	if (static::LISTS)
	    $fields[] = [
		'key' => 'maxItems',
		'type' => 'number',
		'label' => 'At most (items)',
		'required' => true,
		'default' => 1000,
		'help' => 'Of a list: more are left out (truncated)',
		'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => self::MAX_ITEMS, 'skipEmpty' => true, 'message' => 'from 1 to ' . self::MAX_ITEMS ] ],
		'ui' => [ 'limit' => true, 'step' => 1, 'showIf' => [ 'key' => 'operation', 'operator' => 'in', 'value' => static::LISTS ] ],
	    ];
	$fields[] = [
	    'key' => 'timeout',
	    'type' => 'number',
	    'label' => 'Timeout (s)',
	    'required' => true,
	    'default' => static::DEFAULT_TIMEOUT,
	    'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => self::MAX_TIMEOUT, 'skipEmpty' => true, 'message' => 'from 1 to ' . self::MAX_TIMEOUT ] ],
	    'ui' => [ 'step' => 1 ],
	];
	$fields[] = [
	    'key' => 'variable',
	    'type' => 'text',
	    'label' => 'Result variable',
	    'required' => true,
	    'default' => static::$defaultVariable,
	    'help' => static::LISTS ? 'A list: { items, count, total, truncated }; otherwise what the operation gives' : 'What the operation gives',
	    'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
	    'ui' => [ 'width' => 6, 'variableName' => 'write' ],
	];
	$fields[] = [
	    'key' => 'onError',
	    'type' => 'select',
	    'label' => 'On error',
	    'required' => true,
	    'default' => 'fail',
	    'choices' => self::ON_ERROR,
	    'help' => 'SAP\'s errors, or no connection',
	    'ui' => [ 'width' => 6 ],
	];
	return $fields;
    }

    protected static function field($key, $label, array $ops, array $more = []) {
	return array_merge([ 'key' => $key, 'type' => 'text', 'label' => $label, 'ops' => $ops ], $more);
    }

    //the operation of $config (the only one, when there is one)
    protected static function operationOf($config) {
	$op = is_array($config) ? (string)($config['operation'] ?? static::$defaultOperation) : static::$defaultOperation;
	return isset(static::OPERATIONS[$op]) ? $op : static::$defaultOperation;
    }

    //the result variable of an operation: [ type, info, fields ] (null: { items, count, total, truncated } for LISTS, else any)
    protected static function resultOf($operation) {
	return null;
    }

    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? static::$defaultVariable) : static::$defaultVariable;
	if (!\util\Validator::isIdentifier($name))
	    return [];
	$op = static::operationOf($config);
	if ($def = static::resultOf($op))
	    return [ $name => $def ];
	if (in_array($op, static::LISTS, true))
	    return [ $name => [ 'type' => 'object', 'info' => '{ items, count, total, truncated }', 'fields' => [
		'items' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'info' => 'an item' ] ],
		'count' => [ 'type' => 'number', 'info' => 'the items read' ],
		'total' => [ 'type' => 'number', 'info' => 'all the matching items, when SAP gives it; else the items read' ],
		'truncated' => [ 'type' => 'boolean', 'info' => 'more than At most' ],
	    ] ] ];
	return [ $name => [ 'type' => 'any', 'info' => 'the answer (null on error)' ] ];
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	$cred = (string)$this->cfg('credential', '');
	if ($cred !== '' && (!$this->workflow || empty(\models\Credential::findFor($this->workflow, $cred, static::$capability)))) {
	    $this->errors('config', static::$label . ': choose a credential of this project (' . static::$credentialLabel . ')');
	    $valid = false;
	}
	return $valid;
    }

    // ------------------------------------------------------------------------------------
    //running

    public function execute($edgeId = null) {
	$this->settingVars = $this->varsForSettings();
	$operation = static::operationOf($this->config);
	if (!isset(static::OPERATIONS[$operation]))
	    throw new \ErrorException(static::$label . ": unknown operation `{$operation}`");
	$this->start = microtime(true);
	$this->cred = \models\Credential::findFor($this->exec, (string)$this->cfg('credential', ''), static::$capability);
	if (empty($this->cred))
	    throw new \ErrorException(static::$label . ': the credential is no longer available');
	$this->client = $this->makeClient($this->cred, max(1, min(self::MAX_TIMEOUT, (int)$this->cfg('timeout', static::DEFAULT_TIMEOUT))));

	$name = (string)$this->cfg('variable', static::$defaultVariable);
	try {
	    [ $result, $summary ] = $this->runOperation($operation, $this->settingText(...), $this->settingOf(...));
	} catch (\RuntimeException $e) {
	    $this->setResult($name, null);
	    $this->exec->log($this->wfid, static::$label . " {$operation}: " . $e->getMessage());
	    if ($this->cfg('onError', 'fail') === 'output')
		return [ 1 ];
	    throw new \ErrorException(static::$label . ": {$operation}: " . $e->getMessage());
	}
	$this->setResult($name, $result);
	$this->exec->log($this->wfid, static::$label . " {$operation}: {$summary} (" . (int)round((microtime(true) - $this->start) * 1000) . ' ms)');
	return [ 0 ];
    }

    protected function maxItems() {
	return max(1, min(self::MAX_ITEMS, (int)$this->cfg('maxItems', 1000)));
    }

    //a list as At most cut it: [ { items, count, total, truncated }, summary ]; $total: all the matching ones when known
    protected function listResult(array $items, $truncated, $what, $total = null) {
	$items = array_values($items);
	$total = $total ?? count($items);
	return [ [ 'items' => $items, 'count' => count($items), 'total' => $total, 'truncated' => (bool)$truncated ],
	    \util\Format::plural(count($items), $what) . ($truncated ? ' (truncated' . ($total > count($items) ? ' of ' . $total : '') . ')' : '') ];
    }

    // ------------------------------------------------------------------------------------
    //values

    //a JSON setting: an object ($list false) or a list, given as one ({{ }} of another step, a tool's argument) or as its text; [] when empty
    protected function jsonOf(\Closure $value, $key, $label, $list = false) {
	$v = $value($key);
	if (is_string($v)) {
	    if (trim($v) === '')
		return [];
	    $d = json_decode($v, true);
	    if (!is_array($d))
		throw new \RuntimeException("{$label}: not JSON (" . json_last_error_msg() . ')');
	    $v = $d;
	}
	if ($v === null || $v === '')
	    return [];
	if (!is_array($v) || ($v && array_is_list($v) !== $list))
	    throw new \RuntimeException("{$label}: " . ($list ? 'a list' : 'an object'));
	return $v;
    }

    //name: value lines, or a JSON object, as headers: [ name => value ]
    protected function headersOf(\Closure $value, $key, $label) {
	$v = $value($key);
	if (is_string($v) && str_starts_with(trim($v), '{'))
	    $v = $this->jsonOf($value, $key, $label);
	$out = [];
	if (is_array($v)) {
	    foreach($v as $k => $val)
		$out[trim((string)$k)] = is_scalar($val) ? (string)$val : json_encode($val, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	} else {
	    foreach(preg_split('/\R/', \util\Expression::toText($v)) as $line) {
		if (trim($line) === '')
		    continue;
		if (!str_contains($line, ':'))
		    throw new \RuntimeException("{$label}: `" . mb_substr(trim($line), 0, 60) . '` is not Name: value');
		[ $k, $val ] = explode(':', $line, 2);
		$out[trim($k)] = trim($val);
	    }
	}
	foreach($out as $k => $val) {
	    if (!preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $k))
		throw new \RuntimeException("{$label}: `" . mb_substr($k, 0, 60) . '` is not a header name');
	}
	return $out;
    }

    //a project file (an object { id, ... } of another step, or its id): [ content, filename, contentType ]
    protected function fileContent($v, $label) {
	$id = is_array($v) ? (string)($v['id'] ?? $v['_id'] ?? '') : trim(\util\Expression::toText($v));
	if ($id === '' || !\util\Validator::rule('oid', $id))
	    throw new \RuntimeException("{$label}: a project file ({{ file }} of another step, or its id)");
	$file = \V::app()->om->findOne('File', [ '_id' => $id, 'metadata.aid' => $this->exec->aid, 'metadata.project' => $this->exec->project ]);
	if (empty($file))
	    throw new \RuntimeException("{$label}: no project file `{$id}`");
	if ((int)$file->length > self::MAX_FILE)
	    throw new \RuntimeException("{$label}: `{$file->filename}` is larger than " . (self::MAX_FILE >> 20) . ' MB');
	$fh = fopen('php://temp', 'w+b');
	\models\File::_bucket()->downloadToStream($file->_id, $fh);
	rewind($fh);
	$content = (string)stream_get_contents($fh);
	fclose($fh);
	$name = (string)$file->filename;
	return [ $content, $name, \models\File::CONTENT_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream' ];
    }

    //$content saved as a file of the project named $filename: { id, filename, size, contentType }
    protected function saveFile($filename, $content, $contentType = null) {
	$filename = preg_replace('~[\\\\/:*?"<>|\x00-\x1f]+~', '_', (string)$filename);
	$id = \models\File::createFromString($filename, (string)$content, [ 'folder' => $this->filesFolder(), 'metadata' => [
	    'project' => $this->exec->project,
	    'aid' => $this->exec->aid,
	    'owner' => null,
	    'source' => 'sap',
	    'wf' => $this->exec->wf,
	    'created_at' => new \MongoDB\BSON\UTCDateTime(),
	] ]);
	return [ 'id' => (string)$id, 'filename' => $filename, 'size' => strlen((string)$content),
	    'contentType' => $contentType ?: (\models\File::CONTENT_TYPES[strtolower(pathinfo($filename, PATHINFO_EXTENSION))] ?? 'application/octet-stream') ];
    }

    //an XML text as data: { <root element>: value }; an element: its text, or { "@attribute": .., child: .., "#text": .. } (a repeated child: a list); null when it is not XML
    //(CLD: 2026-11-28T16:00:00+02:00: util\Xml)
    public static function xmlData($xml) {
	$xml = trim((string)$xml);
	if ($xml === '' || $xml[0] !== '<' || strlen($xml) > self::MAX_FILE)
	    return null;
	try {
	    return \util\Xml::toArray($xml);
	} catch (\RuntimeException $e) {
	    return null;
	}
    }

    //the settings of Call the API (operation `api`): method ($methods: the choices), path, query, body
    protected static function apiFields($pathHelp, array $methods = [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ]) {
	$fields = [];
	if (count($methods) > 1)
	    $fields[] = self::field('apiMethod', 'Method', [ 'api' ], [ 'type' => 'select', 'default' => $methods[0], 'choices' => array_combine($methods, $methods), 'ui' => [ 'width' => 3 ] ]);
	$fields[] = self::field('apiPath', 'Path', [ 'api' ], [ 'required' => true, 'help' => $pathHelp, 'ui' => [ 'expression' => 'text', 'width' => count($methods) > 1 ? 9 : 12 ] ]);
	$fields[] = self::field('apiQuery', 'Query', [ 'api' ], [ 'type' => 'textarea', 'help' => 'A JSON object of the query\'s options, e.g. {"$filter": "Status eq \'FAILED\'", "$top": 10}; empty: none',
	    'ui' => [ 'rows' => 2, 'expression' => true, 'code' => true, 'agent' => [ 'type' => 'object' ] ] ]);
	if (count($methods) > 1)
	    $fields[] = self::field('apiBody', 'Body', [ 'api' ], [ 'type' => 'textarea', 'help' => 'A JSON object (or list) sent as the body; empty: none',
		'ui' => [ 'rows' => 3, 'expression' => true, 'code' => true ] ]);
	return $fields;
    }

    //Call the API: [ method, path (no scheme, no ..), query, body (null: none) ]; $methods: those allowed
    protected function apiCall(\Closure $text, \Closure $value, array $methods = [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ]) {
	$method = strtoupper((string)$this->cfg('apiMethod', $methods[0]));
	if (!in_array($method, $methods, true))
	    $method = $methods[0];
	$path = ltrim($text('apiPath'), '/');
	if (!\util\Validator::rule('apiPath', $path))
	    throw new \RuntimeException('Path: a resource of the API, such as MessageProcessingLogs (no address, no .., no spaces)');
	$body = null;
	if ($method !== 'GET' && count($methods) > 1) {
	    $raw = $value('apiBody');
	    if (is_string($raw)) {
		$body = trim($raw) === '' ? null : json_decode($raw, true);
		if ($body === null && trim($raw) !== '')
		    throw new \RuntimeException('Body: not JSON');
	    } elseif ($raw !== null && $raw !== '')
		$body = $raw;
	}
	$query = array_map(fn($v) => is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : (string)$v) : json_encode($v), $this->jsonOf($value, 'apiQuery', 'Query'));
	return [ $method, $path, $query, $body ];
    }
}
