<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the base of the steps that run one of their OPERATIONS against a service (not registered itself; one of RegionalRO's NodeAppRo and
    RegionalEU's NodeAppEu until 0.99.1039): the ANAF, BNR, SmartBill, FGO, Sameday, FAN Courier, Cargus, VIES, ECB and TED plugins' steps.
	- the shape: one input, `success` (+ `error` when On error is "Continue on the `error` output"); the step sets its own icon and group ($category)
	- the settings: the credential of $capability, named $credentialLabel (for the operations of CREDENTIAL_OPS; none: the step has no credential), the operation
	    (static::OPERATIONS; one: not shown), the operation's own settings (operationFields(): each shown for its operations, field()), At most (the lists: LISTS;
	    DEFAULT_ITEMS), timeout, result variable, on error
	- execute(): the credential found and connect()ed (default: $cred->client($timeout) in $client), then runOperation() (the subclass); the result in the variable,
	    logged as "<label> <operation>: <summary> (<n> ms)"; a \RuntimeException (the service's errors, no connection, a value that cannot be used) follows On error;
	    other errors fail the step
	- the values: left() (the seconds the timeout leaves), maxItems(), listResult() (a list cut by At most), dateOf() (a date in the service's time zone, TZ), texts(),
	    intOf(), jsonOf(); Call the API (apiFields(), apiCall()); saveFile() (a file in the project's Files)
*/

namespace models\node;

abstract class NodeAppOperations extends \models\wf\WfNode {
    use AgentToolTrait;

    public static $type = 'app';
    public static $inputs = 1;
    public static $outputs = 1;
    public static $outPorts = [ 'field' => 'onError', 'values' => [ 'output' => [ 'success', 'error' ] ] ];

    public static $defaultOperation = '';
    public static $defaultVariable = 'result';

    const OPERATIONS = [];
    const LISTS = [];
    //the operations that need the credential; [] : the step has none
    const CREDENTIAL_OPS = [];
    const MAX_ITEMS = 5000;
    const DEFAULT_ITEMS = 1000;
    const MAX_TIMEOUT = 600;
    const DEFAULT_TIMEOUT = 60;
    //the time zone of the service's dates (dateOf)
    const TZ = 'UTC';

    //the capability of the step's credential, its label
    public static $capability = '';
    public static $credentialLabel = 'Credential';

    //the run: the credential (null when the operation needs none), its client (connect()), the start and the timeout
    protected $cred = null;
    protected $client = null;
    protected $start = 0;
    protected $timeout = 60;

    //the operation: [ result, summary for the log ]; $text($key): a setting as trimmed text, $value($key): its value ({{ }} evaluated)
    abstract protected function runOperation($operation, \Closure $text, \Closure $value);

    protected static function operationFields() {
	return [];
    }

    //the client of the credential $this->cred, for the operations of CREDENTIAL_OPS
    protected function connect() {
	$this->client = $this->cred->client($this->timeout);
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
	$fields = [];
	if (static::CREDENTIAL_OPS) {
	    $all = count(static::CREDENTIAL_OPS) == count(static::OPERATIONS);
	    $fields[] = [
		'key' => 'credential',
		'type' => 'select',
		'label' => static::$credentialLabel,
		'choices' => static::credentialChoices(),
		'help' => 'A credential of the project',
		'default' => '',
	    ] + ($all ? [ 'required' => true ] : [ 'requiredIf' => [ 'if' => 'operation', 'in' => static::CREDENTIAL_OPS ],
		'ui' => [ 'showIf' => [ 'key' => 'operation', 'operator' => 'in', 'value' => static::CREDENTIAL_OPS ] ] ]);
	}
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
	    //CLD: 2026-12-26T21:00:00+02:00: a step of one operation has no `operation` setting: a condition on it would hide its fields
	    $ops = count(static::OPERATIONS) > 1 ? $f['ops'] ?? null : null;
	    unset($f['ops']);
	    $f += [ 'default' => '' ];
	    if ($ops !== null) {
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
		'default' => static::DEFAULT_ITEMS,
		'help' => 'Of a list: more are left out (truncated)',
		'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => static::MAX_ITEMS, 'skipEmpty' => true, 'message' => 'from 1 to ' . static::MAX_ITEMS ] ],
		'ui' => [ 'limit' => true, 'step' => 1 ] + (count(static::OPERATIONS) > 1 ? [ 'showIf' => [ 'key' => 'operation', 'operator' => 'in', 'value' => static::LISTS ] ] : []),
	    ];
	$fields[] = [
	    'key' => 'timeout',
	    'type' => 'number',
	    'label' => 'Timeout (s)',
	    'required' => true,
	    'default' => static::DEFAULT_TIMEOUT,
	    'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => static::MAX_TIMEOUT, 'skipEmpty' => true, 'message' => 'from 1 to ' . static::MAX_TIMEOUT ] ],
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
	    'help' => 'The service\'s errors, or no connection',
	    'ui' => [ 'width' => 6 ],
	];
	return $fields;
    }

    //a setting of operationFields(): shown for the operations $ops
    protected static function field($key, $label, array $ops, array $more = []) {
	return array_merge([ 'key' => $key, 'type' => 'text', 'label' => $label, 'ops' => $ops ], $more);
    }

    //the operation of $config (the only one, when there is one)
    protected static function operationOf($config) {
	$op = is_array($config) ? (string)($config['operation'] ?? static::$defaultOperation) : static::$defaultOperation;
	return isset(static::OPERATIONS[$op]) ? $op : static::$defaultOperation;
    }

    //the result variable of each operation: [ type, info, fields ] (none: { items, count, total, truncated } for LISTS, else any)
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
		'total' => [ 'type' => 'number', 'info' => 'all the matching items' ],
		'truncated' => [ 'type' => 'boolean', 'info' => 'more than At most' ],
	    ] ] ];
	return [ $name => [ 'type' => 'any', 'info' => 'the answer (null on error)' ] ];
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	$cred = $this->chosenCredential('credential');
	if (in_array(static::operationOf($this->config), static::CREDENTIAL_OPS, true) && $cred !== ''
	    && (!$this->workflow || empty(\models\Credential::findFor($this->workflow, $cred, static::$capability)))) {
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
	$this->timeout = max(1, min(static::MAX_TIMEOUT, (int)$this->cfg('timeout', static::DEFAULT_TIMEOUT)));
	if (in_array($operation, static::CREDENTIAL_OPS, true)) {
	    $this->cred = $this->usableCredential('credential', static::$capability);
	    if (empty($this->cred))
		throw new \ErrorException(static::$label . ': the credential is no longer available');
	    $this->connect();
	}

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

    //the seconds the step's timeout leaves for a request
    protected function left() {
	$left = $this->timeout - (int)(microtime(true) - $this->start);
	if ($left < 1)
	    throw new \RuntimeException("the step's timeout ({$this->timeout} s) passed");
	return $left;
    }

    protected function maxItems() {
	return max(1, min(static::MAX_ITEMS, (int)$this->cfg('maxItems', static::DEFAULT_ITEMS)));
    }

    //a list given whole, as At most cuts it: [ { items, count, total, truncated }, summary ]
    protected function listResult(array $all, $what) {
	$items = array_slice(array_values($all), 0, $this->maxItems());
	$truncated = count($all) > count($items);
	return [ [ 'items' => $items, 'count' => count($items), 'total' => count($all), 'truncated' => $truncated ], \util\Format::plural(count($items), $what) . ($truncated ? ' of ' . count($all) : '') ];
    }

    // ------------------------------------------------------------------------------------
    //values

    //a date setting (YYYY-MM-DD, or anything strtotime reads, e.g. "-7 days"), the day in TZ; empty: $empty ('today': today in TZ; null: none)
    protected function dateOf(\Closure $text, $key = 'date', $label = 'Date', $empty = null) {
	$raw = $text($key);
	$tz = new \DateTimeZone(static::TZ);
	if ($raw === '')
	    return $empty === 'today' ? (new \DateTime('now', $tz))->format('Y-m-d') : $empty;
	try {
	    return (new \DateTime($raw, $tz))->format('Y-m-d');
	} catch (\Exception $e) {
	    throw new \RuntimeException("{$label}: not a date: `" . mb_substr($raw, 0, 32) . '` (YYYY-MM-DD)');
	}
    }

    //texts of a setting: a list, or separated by commas / semicolons / new lines (and spaces when $spaces)
    protected static function texts($value, $spaces = false) {
	$parts = is_array($value) ? (array_is_list($value) ? $value : [ $value ]) : preg_split($spaces ? '/[\s,;]+/' : '/[\r\n,;]+/', \util\Expression::toText($value));
	return array_values(array_filter(array_map(fn($p) => is_scalar($p) ? trim((string)$p) : $p, $parts), fn($p) => $p !== '' && $p !== null));
    }

    //a whole number of setting $key, from $min to $max
    protected function intOf(\Closure $text, $key, $label, $min, $max, $default) {
	$raw = $text($key);
	if ($raw === '')
	    return $default;
	if (!\util\Validator::rule('integer', $raw, 'any', [ 'min' => $min, 'max' => $max ]))
	    throw new \RuntimeException("{$label}: a whole number from {$min} to {$max}");
	return (int)$raw;
    }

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

    //the settings of Call the API (operation `api`): method, path, query, body
    protected static function apiFields($pathHelp, $bodyHelp = 'A JSON object (or list) sent as the body; empty: none') {
	return [
	    self::field('apiMethod', 'Method', [ 'api' ], [ 'type' => 'select', 'default' => 'GET', 'choices' => [ 'GET' => 'GET', 'POST' => 'POST', 'PUT' => 'PUT', 'DELETE' => 'DELETE' ],
		'ui' => [ 'width' => 3 ] ]),
	    self::field('apiPath', 'Path', [ 'api' ], [ 'required' => true, 'help' => $pathHelp, 'ui' => [ 'expression' => 'text', 'width' => 9 ] ]),
	    self::field('apiQuery', 'Query', [ 'api' ], [ 'type' => 'textarea', 'help' => 'A JSON object of the query\'s parameters; empty: none',
		'ui' => [ 'rows' => 2, 'expression' => true, 'code' => true, 'agent' => [ 'type' => 'object' ] ] ]),
	    self::field('apiBody', 'Body', [ 'api' ], [ 'type' => 'textarea', 'help' => $bodyHelp, 'ui' => [ 'rows' => 3, 'expression' => true, 'code' => true ] ]),
	];
    }

    //Call the API: [ method, path (no scheme, no .., no space or backslash), query, body (null: none) ]
    protected function apiCall(\Closure $text, \Closure $value) {
	$method = in_array((string)$this->cfg('apiMethod', 'GET'), [ 'GET', 'POST', 'PUT', 'DELETE' ], true) ? (string)$this->cfg('apiMethod', 'GET') : 'GET';
	$path = ltrim($text('apiPath'), '/');
	if (!\util\Validator::rule('apiPath', $path))
	    throw new \RuntimeException('Path: a path of the API, such as ' . 'invoice/pdf (no address, no ..)');
	$body = $value('apiBody');
	if (is_string($body)) {
	    $body = trim($body) === '' ? null : json_decode($body, true);
	    if ($body === null && trim((string)$value('apiBody')) !== '')
		throw new \RuntimeException('Body: not JSON');
	}
	return [ $method, $path, $this->jsonOf($value, 'apiQuery', 'Query'), $body ];
    }

    //$body saved as a file of the project (its type: $contentType, else by its extension; metadata.source: $source, else the step's name): { id, filename, size, contentType }
    protected function saveFile($filename, $body, $contentType = null, $source = null) {
	$body = (string)$body;
	$contentType ??= \models\File::CONTENT_TYPES[strtolower(pathinfo((string)$filename, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
	$filename = NodeAppDownload::filename($filename, '', '', $contentType);
	if (!\models\File::isAllowedName($filename))
	    throw new \RuntimeException("file type not allowed: `{$filename}`");
	$stream = fopen('php://temp/maxmemory:' . (2 * 1024 * 1024), 'w+b');
	fwrite($stream, $body);
	rewind($stream);
	try {
	    $id = \models\File::createFromStream($filename, $stream, [ 'folder' => $this->filesFolder(), 'metadata' => [
		'project' => $this->exec->project,
		'aid' => $this->exec->aid,
		'owner' => null,
		'source' => $source ?? static::$name,
		'wf' => $this->exec->wf,
		'created_at' => new \MongoDB\BSON\UTCDateTime(),
	    ] ]);
	} finally {
	    fclose($stream);
	}
	return [ 'id' => (string)$id, 'filename' => $filename, 'size' => strlen($body), 'contentType' => $contentType ];
    }
}
