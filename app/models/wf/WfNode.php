<?php

namespace models\wf;

/*
    a sys\NestedModel: held inside a workflow's `nodes` (with the edges, keyed by wfid), never saved by itself;
    its own schema, no system fields. Run by WfExecution through receive() / execute() (the runtime contract: at SLEEP)
*/

class WfNode extends \sys\NestedModel {
    //static data/structure
    public static $type = ''; //app, core, trigger
    public static $name = ''; // 'manual-trigger'
    public static $label = ''; //eg 'Manual Trigger'
    public static $icon = '';
    public static $inputs = 0;
    public static $outputs = 0;
    public static $defaultWidth = 120;
    public static $defaultHeight = 120;
    public static $minWidth = 120;
    public static $minHeight = 120;
    public static $isNote = false;
    public static $isContainer = false;
    //how the designer's step picker presents the step (every step is available to every user): $audience basic / advanced (advanced: listed when
    //the user shows the advanced steps, found by the search always), $category the picker's group (CATEGORIES; null: from $type - triggers, core: flow, app: data)
    public static $audience = 'basic';
    public static $category = null;

    const ON_ERROR = [ 'fail' => 'Fail the step', 'output' => 'Continue on the `error` output' ];

    const CATEGORIES = [
	'trigger' => 'Triggers',
	'flow' => 'Flow',
	'data' => 'Data',
	'email' => 'Email',
	'web' => 'Web & files',
	'google' => 'Google',
	'microsoft' => 'Microsoft',
	//CLD: 2026-11-12T12:00:00+02:00: the Nextcloud steps
	'nextcloud' => 'Nextcloud',
	'database' => 'Databases',
	'security' => 'Security',
	'backup' => 'Backup',
	//CLD: 2026-11-20T12:00:00+02:00: the Synology NAS steps
	'storage' => 'Storage',
	'monitoring' => 'Monitoring',
	'virtualization' => 'Virtualization',
	'domains' => 'Domains & DNS',
	//CLD: 2026-11-12T18:00:00+02:00: the HubSpot and Salesforce steps
	'crm' => 'CRM',
	//CLD: 2026-11-12T14:00:00+02:00: the Jira steps
	'work' => 'Work management',
	//CLD: 2026-11-25T21:00:00+02:00: the GitHub and GitLab steps
	'development' => 'Development',
	//CLD: 2026-11-12T10:00:00+02:00: the Shopify steps
	'commerce' => 'E-commerce',
	//CLD: 2026-11-13T00:30:00+02:00: the Infobip steps (SMS, WhatsApp, email, 2FA)
	'messaging' => 'Messaging',
	//CLD: 2026-11-12T23:30:00+02:00: the Yousign steps (e-signature)
	'signature' => 'E-signature',
	'ai' => 'AI',
	//the steps of a country's or region's institutions and services (plugins: ANAF, BNR, SmartBill, VIES, ECB, TED, ...)
	'regional' => 'Regional',
	//CLD: 2026-11-11T23:10:00+02:00: the SAP plugin's steps (SAP Cloud Integration; later SAP Business One, S/4HANA)
	'sap' => 'SAP',
	'developer' => 'Developer',
    ];
    //a step started by the daemon's scheduler on its schedule (config of models\wf\WfSchedule); the class implements runScheduled()
    public static $scheduled = false;
    //CLD: 2026-12-01T12:00:00Z: a scheduled step that starts exactly one execution each time (Schedule): util\Scheduler::tick names it beforehand (job data `exe`) and
    //runScheduled gets that id, so the execution runs in the scheduler's job (a crash of its worker ends it: DaemonCommand::reap_job) and no second job is needed
    public static $scheduledOne = false;
    //CLD: 2026-12-13T12:00:00+02:00: a trigger whose runs answer a message of a conversation (Chat, Teams message, Slack message): a test case of its workflow runs as one
    //(util\agent\TestRuns; the AI step's prompt, util\agent\Guard::inConversation)
    public static $chat = false;
    //outputs that follow the step's config (e.g. Switch: one per case): [ 'rows' => <config key of the rows>, 'label' => <row key of the
    //output's label>, 'after' => [ labels of the outputs after the rows ] ]; null = the class's $outputs / $outLabels. The designer applies the same rule (outPortsOf)
    public static $outPorts = null;
    //CLD: 2026-12-13T20:00:00Z: the outputs' labels (e.g. If: true, false); null: none
    public static $outLabels = null;


    //CLD: 2026-12-26T12:00:00+02:00: what a step is, as designed (the rest of an execution's step is its state): besides its settings, `disabled` (switched off: a run passes over it), `retry`
    //(Retry on failure: { tries, wait }) and, on a draft only, `pinned` (its result in runs of the draft: { port, variables, from, at })
    const DEFINITION = [ 'wfid', 'isNode', 'parentId', 'title', 'geometry', 'fqname', 'config', 'disabled', 'retry', 'pinned' ];
    //at most: tries (the first one too), seconds between them; a pinned result (bytes, as JSON)
    const RETRY_TRIES = 10;
    const RETRY_WAIT = 3600;
    const PINNED_MAX = 262144;
    //whether Retry on failure may be turned on (canRetry); null: the steps of type app
    public static $retries = null;

    public static function canRetry() {
	return static::$retries ?? static::$type === 'app';
    }

    public static function canDisable() {
	return static::$type !== 'trigger' && !static::$isNote;
    }

    //a step with a result of its own; not a loop, nor a step that only leads the way (Merge)
    public static function canPin() {
	return !static::$isContainer && !static::$isNote && static::$inputs < 2;
    }

    //run alone from the designer (WfExecution::forStep)
    public static function canRunAlone() {
	return static::canDisable() && static::$inputs < 2;
    }

    public $exec = null;

    public $workflow = null;

    //a step has no `aid` of its own (the workflow has it): no aid validation in BaseModel::validates
    public function getSchema() {
	$fields = [
	    //wfid - the node workflow id
	    [
		'key' => 'wfid',
		'type' => 'text',
		'label' => 'Node ID',
		'help' => false,
		'required' => true,
	    ],
	    //parentId - the node parent id
	    [
		'key' => 'parentId',
		'type' => 'text',
		'label' => 'Node parent ID',
		'help' => false,
	    ],
	    //title
	    [
		'key' => 'title',
		'type' => 'text',
		'label' => 'Title',
		'help' => false,
		'required' => true,
	    ],
	    //geometry
	    [
		'key' => 'geometry',
		'type' => 'array',
		'label' => 'Geometry',
		'help' => false,
		'required' => false,
	    ],
	    //fqname - fully qualified name: type::name
	    [
		'key' => 'fqname',
		'type' => 'text',
		'label' => 'FQ name',
		'help' => false,
		'required' => true,
	    ],

	    //config - the node configuration: what it does
	    [
		'key' => 'config',
		'type' => 'array',
		'label' => 'Config',
		'help' => false,
		'required' => false,
	    ],

	    //state
	    [
		'key' => 'state',
		'label' => 'State',
		'type' => 'select',
		'default' => 'ready',
		'choices' => [
		    'ready' => 'Ready',
		    'run' => 'Run',
		    'wait' => 'Waiting for inputs',
		    'sleep' => 'Sleeping',
		    'skip' => 'Passed over',
		    'done' => 'Done',
		    'fail' => 'Fail',
		],
	    ],
	    //statistics here
	    //start_at
	    [
		'key' => 'start_at',
		'type' => 'datetime',
		'label' => 'Start at',
	    ],
	    //end_at
	    [
		'key' => 'end_at',
		'type' => 'datetime',
		'label' => 'End at',
	    ],
	];
	return $fields;
    }

    //runtime contract:
    //  receive($edgeId) is called by WfExecution when a token reaches the node; it calls execute(), which returns
    //   - an array of output port numbers to continue on (the node is done),
    //   - WfNode::SLEEP: not finished, keep the token and try again later (e.g. Wait),
    //   - null: the token is taken, nothing continues for now (e.g. Merge waiting for its other inputs)
    //  nodes may run several times (loops through edges); state / runs / start_at / end_at are kept in the node data
    const SLEEP = 'sleep';

    public function receive($edgeId = null) {
	if (empty($this->start_at))
	    $this->start_at = new \MongoDB\BSON\UTCDateTime();
	$this->state = 'run';

	//a step of a feature the account's tier does not have (util\Tiers: its registry `feature`, e.g. LDAP, Google, Microsoft) does not run
	if ($this->exec && !\util\Tiers::allows($this->exec->aid, $this->getObjectName()))
	    throw new \ErrorException(static::$label . ': ' . \util\Tiers::featureMessage($this->exec->aid, \V::app()->om->registry[$this->getObjectName()]['feature']));

	//a test case: only what has no effect outside the run runs (util\agent\EvalContext); an execution of a test that lost its context (loaded again by something) does not go on at all
	if (!empty($this->exec?->test_run)) {
	    if (!$this->exec->__test)
		throw new \ErrorException('a test case cannot go on outside its test run');
	    $result = $this->exec->__test->execute($this, $edgeId);
	} else {
	    $result = $this->execute($edgeId);
	}

	if (is_array($result)) {
	    $this->state = 'done';
	    $this->runs = (int)$this->runs + 1;
	    $this->end_at = new \MongoDB\BSON\UTCDateTime();
	} elseif ($result === self::SLEEP) {
	    $this->state = 'sleep';
	} else {
	    $this->state = 'wait';
	}
	return $result;
    }

    //the node's work; default: done, continue on all outputs. Override in node classes
    public function execute($edgeId = null) {
	return $this->outputPorts();
    }

    //all output port numbers of the step: 0 .. outputCountFor(its config) - 1
    public function outputPorts() {
	$n = static::outputCountFor($this->config);
	return $n > 0 ? range(0, $n - 1) : [];
    }

    //CLD: 2026-12-13T12:00:00+02:00: texts: a list (of texts, or of objects with one of $keys), or separated by commas / new lines; the list settings of steps of
    //different vendors (core and plugins) share it
    public static function textList($value, array $keys = [ 'id', 'name' ]) {
	$parts = is_array($value) && !array_is_list($value) ? [ $value ] : (is_array($value) ? $value : preg_split('/[\r\n,]+/', \util\Expression::toText($value)));
	$names = [];
	foreach($parts as $p) {
	    if (is_array($p)) {
		foreach($keys as $k) {
		    if (isset($p[$k]) && !is_array($p[$k])) {
			$p = $p[$k];
			break;
		    }
		}
	    }
	    $t = is_array($p) ? '' : trim(\util\Expression::toText($p));
	    if ($t !== '')
		$names[] = $t;
	}
	return array_values(array_unique($names));
    }

    //CLD: 2026-12-13T12:00:00+02:00: a name matches one of the patterns (globs separated by commas, any case); none: all (the file steps' and triggers' name patterns)
    public static function globMatches($name, $patterns) {
	$list = array_filter(array_map('trim', explode(',', (string)$patterns)), fn($p) => $p !== '');
	foreach($list as $p)
	    if (fnmatch(mb_strtolower($p), mb_strtolower((string)$name)))
		return true;
	return !$list;
    }

    //CLD: 2026-12-13T12:00:00+02:00: the choices made of setting $key (known ones: the keys of $choices), for the triggers' multi-choice settings
    public static function choicesIn(array $cfg, $key, array $choices) {
	return array_values(array_intersect(array_map('strval', (array)($cfg[$key] ?? [])), array_keys($choices)));
    }

    //CLD: 2026-12-13T12:00:00+02:00: a vendor's data as a variable value: keys a database field cannot have left out (the polling triggers'; a webhook's: sys\APIController::clean)
    public static function cleanData($data, $depth = 0) {
	if (!is_array($data))
	    return $data;
	$out = [];
	foreach($data as $k => $v) {
	    if (is_string($k) && ($k === '' || str_contains($k, '.') || $k[0] === '$'))
		continue;
	    $out[$k] = is_array($v) ? ($depth >= 12 ? null : self::cleanData($v, $depth + 1)) : $v;
	}
	return $out;
    }

    //CLD: 2026-12-13T12:00:00+02:00: the email addresses of a setting's value: a list, or text separated by commas / semicolons (Name <a@x> too); invalid addresses refused
    //(\RuntimeException); the steps of several vendors share it
    public static function emailAddresses($value) {
	$parts = is_array($value) ? array_map(fn($v) => is_array($v) ? (string)($v['email'] ?? $v['address'] ?? '') : \util\Expression::toText($v), array_values($value)) : [ \util\Expression::toText($value) ];
	$emails = [];
	foreach($parts as $part) {
	    $found = \util\MailParser::parseAddresses(str_replace(';', ',', $part));
	    if (trim($part) !== '' && !$found)
		throw new \RuntimeException('not an email address: `' . mb_substr($part, 0, 100) . '`');
	    foreach($found as $a)
		$emails[] = trim($a['email']);
	}
	foreach($emails as $email) {
	    if (!\util\Validator::rule('email', $email))
		throw new \RuntimeException('not an email address: `' . mb_substr($email, 0, 100) . '`');
	}
	return array_values(array_unique($emails));
    }

    //the number of outputs of a step of this class with config $config: its output labels ($outPorts: the rows' labels, then `after`; rows missing = the field's
    //default), else $outputs
    public static function outputCountFor($config) {
	$labels = static::$outPorts ? static::outLabelsFor($config) : null;
	return $labels !== null ? count($labels) : (int)static::$outputs;
    }

    //or $outPorts = [ 'field' => <config key>, 'values' => [ <value> => [ labels ] ] ]: the outputs depend on a setting (e.g. HTTP Request: on error
    //continue on an `error` output); a value not listed = the class's $outputs / $outLabels
    public static function outLabelsFor($config) {
	$ports = static::$outPorts;
	if (empty($ports))
	    return static::$outLabels;
	//a setting missing: its field's default
	if (isset($ports['field'])) {
	    $value = is_array($config) ? ($config[$ports['field']] ?? null) : null;
	    $value ??= array_column(static::configSchema(), 'default', 'key')[$ports['field']] ?? null;
	    return $ports['values'][(string)$value] ?? static::$outLabels;
	}
	$rows = is_array($config) ? ($config[$ports['rows']] ?? null) : null;
	if (!is_array($rows))
	    $rows = array_column(static::configSchema(), 'default', 'key')[$ports['rows']] ?? [];
	$labels = [];
	foreach(array_values(is_array($rows) ? $rows : []) as $i => $row)
	    $labels[] = (string)(is_array($row) && ($row[$ports['label']] ?? '') !== '' ? $row[$ports['label']] : $i + 1);
	return array_merge($labels, $ports['after'] ?? []);
    }

    //a field's showIf: shown when the setting `operation` is one of $ops
    protected static function operationIn(array $ops) {
	return [ 'key' => 'operation', 'operator' => 'in', 'value' => $ops ];
    }

    //message $message as an error of the config (validates()); false, for the validity: $valid = $this->configError(...)
    protected function configError($message) {
	$this->errors('config', $message);
	return false;
    }

    //whether setting $key is empty (blank text)
    protected function cfgEmpty($key) {
	return trim((string)$this->cfg($key, '')) === '';
    }

    //the node's configuration (from the designer's inspector)
    public function cfg($key, $default = null) {
	$config = $this->config;
	return is_array($config) && array_key_exists($key, $config) ? $config[$key] : $default;
    }

    //config value `key` with its {{ }} expressions evaluated against the execution's variables (util\Expression::render: a single expression keeps
    //its type); \ErrorException when an expression fails (the step fails)
    public function expr($key, $default = null) {
	//the project variables (vars)
	return \util\Expression::render($this->cfg($key, $default), $this->exec->expressionVariables());
    }

    //CLD: 2026-12-22T16:27:51+02:00: a credential setting holds a credential's id, or one {{ expression }} giving it, e.g. {{ item.id }} in a Loop over what List credentials found
    //(configForm: every step but the triggers, which have no variables yet). The credential is looked up as a chosen one is (Credential::findFor: of the project or shared
    //with it, of the type the step needs), whatever the expression gives

    //whether $value is an expression, not a chosen value
    public static function isExpression($value) {
	return is_string($value) && str_contains($value, \sys\J\Template::OPEN);
    }

    //the credential chosen in setting $key; '' when there is none, or an expression gives it (known only when the step runs): for validates()
    public function chosenCredential($key) {
	$id = (string)$this->cfg($key, '');
	return self::isExpression($id) ? '' : $id;
    }

    //the id in setting $key when the step runs, its expression evaluated: an id, or an object with one ({{ item }}); \ErrorException when the expression fails
    public function credentialId($key) {
	if (!self::isExpression($this->cfg($key, '')))
	    return (string)$this->cfg($key, '');
	$id = $this->expr($key, '');
	return trim(\util\Expression::toText(is_array($id) ? ($id['id'] ?? '') : $id));
    }

    //the credential of setting $key, providing $capability, when the step runs; null when there is none (what an expression gave is in the run's log)
    protected function usableCredential($key, $capability) {
	$id = $this->credentialId($key);
	$cred = \models\Credential::findFor($this->exec, $id, $capability);
	if (!$cred && self::isExpression($this->cfg($key, '')))
	    $this->exec->log($this->wfid, static::$label . ': ' . $this->cfg($key) . ' gives `' . mb_substr($id, 0, 60) . '`: not the id of a credential this step can use in this project');
	return $cred;
    }

    //what a step remembers between its runs (models\MailPoll, models\RemoteFileState) is kept under this name: the step's id; with a credential given by an expression,
    //each credential apart (one server's messages or files are not another's)
    protected function stateName() {
	return self::isExpression($this->cfg('credential', '')) ? $this->wfid . ':' . $this->credentialId('credential') : (string)$this->wfid;
    }

    //CLD: 2026-11-27T12:00:00+02:00: the setting of the steps saving files: the folder of the project's Files they go in (filesFolder(); File::createFromStream, option folder);
    //$more: merged into it (e.g. ops, ui showIf / width)
    public static function filesFolderField(array $more = []) {
	return array_replace_recursive([
	    'key' => 'filesFolder',
	    'type' => 'text',
	    'label' => 'Folder in Files',
	    'default' => '',
	    'help' => 'e.g. Invoices/{{ customer.name }}; made when missing; empty: the top level',
	    'ui' => [ 'expression' => 'text', 'width' => 6, 'placeholder' => 'Invoices/2026' ],
	], $more);
    }

    //the path of setting filesFolder (filesFolderField) with its expressions evaluated: '' for the top level
    protected function filesFolder() {
	return trim(\util\Expression::toText($this->expr('filesFolder', '')));
    }

    //the syntax errors of the expression fields (ui `expression`) of form $form with values $values: [ "<label>: <message>" ] (unknown names are
    //only warnings in the designer: a variable may come from somewhere the check cannot see)
    public static function expressionErrors($form, array $values) {
	$errors = [];
	foreach($form->schema as $key => $f) {
	    //a nested field (Field_nested): the expressions of its object(s), prefixed "<label>: " / "<itemLabel> <n>: "
	    if ($f->type === 'nested') {
		$value = $values[$key] ?? null;
		if (!is_array($value))
		    continue;
		$items = $f->multiple ? (array_is_list($value) ? $value : []) : [ $value ];
		foreach($items as $i => $item) {
		    if (!is_array($item))
			continue;
		    foreach(static::expressionErrors($f->nestedObject(), $item) as $m)
			$errors[] = $f->itemPrefix($f->multiple ? $i : null) . ": {$m}";
		}
		continue;
	    }
	    if (empty($f->ui['expression']) || !is_string($values[$key] ?? null))
		continue;
	    //a select: a chosen value is not an expression
	    if ($f->type === 'select' && !self::isExpression($values[$key]))
		continue;
	    //in the field's syntax (ui `expression`: true = text, or a syntax name of util\Expression::SYNTAX, e.g. reference)
	    foreach(\util\Expression::check($values[$key], [], is_string($f->ui['expression']) ? $f->ui['expression'] : 'text') as $p) {
		if ($p['severity'] === 'error')
		    $errors[] = (string)$f->label . ": {$p['message']} (column {$p['column']}" . ($p['line'] > 1 ? ", line {$p['line']}" : '') . ')';
	    }
	}
	return $errors;
    }

    public function __toString() {
	return $this->title ?? '';
    }

    //SmartForm fields used by the designer's inspector to edit `config`; override in node classes
    //model field definitions of `config` (sys\NestedModel: cast by the Field_* classes, checked by validates() through the
    //rules: required, validate => [ requiredIf, inList, inRange, regex, identifier, cron, ... ]); browser-only settings of a field (showIf,
    //hideIf, required of a field shown only in some cases, pattern, placeholder, width, rows, ...) go in its `ui` array; the designer gets
    //them as app.smartform fields (util\SmartForm::modelFields)
    public static function configSchema() {
	return [];
    }

    //the config form of this step class: a sys\NestedModel of configSchema() (defaults bound)
    //its credential settings (`credential`, `<...>Credential`; one credential, not a list) also take an expression (usableCredential)
    public static function configForm() {
	$fields = static::configSchema();
	if (static::$type !== 'trigger')
	    foreach($fields as &$f)
		if (($f['type'] ?? '') === 'select' && empty($f['multiple']) && preg_match('/^credential$|Credential$/', (string)$f['key']) && empty($f['ui']['tools']['public']))
		    $f['ui'] = ($f['ui'] ?? []) + [ 'expression' => 'value' ];
	unset($f);
	return \sys\NestedModel::forFields($fields);
    }

    //the step's own rules, then its `config` through the config form: errors on `config` as "<field label>: <message>"; the
    //config is normalized (cast values; missing fields get their default; keys outside the schema and fields nobody may update are kept)
    public function validates($options = []) {
	$valid = parent::validates($options);
	return $this->validateConfig() && $valid;
    }

    public function validateConfig() {
	if (empty(static::configSchema()))
	    return true;

	$config = is_array($this->config) ? $this->config : [];
	$form = static::configForm();
	//no permission check (it needs a logged-in user; steps are also checked by the daemon / console): fields nobody may update
	//are never written back below
	$form->assign($config);
	$valid = $form->validates();
	foreach((array)$form->errors() as $key => $messages) {
	    //the label of a nested path too ("Condition 1: Test"; BaseModel::errorLabel)
	    $label = $form->errorLabel($key);
	    foreach((array)$messages as $message)
		$this->errors('config', "{$label}: {$message}");
	}
	//expressions ({{ }}) that cannot run are refused on save
	foreach(static::expressionErrors($form, $config) as $message) {
	    $this->errors('config', $message);
	    $valid = false;
	}

	foreach($form->schema as $key => $f) {
	    if ($f->{'perm:update'} !== 'nobody')
		$config[$key] = $form->$key;
	}
	$this->config = $config;
	return $valid;
    }

    //CLD: 2026-12-05T12:00:00+02:00: whether a scheduled step ($scheduled = true) runs at the minute $t (local time): its schedule ($cfg: models\wf\WfSchedule);
    //a step that does not always poll overrides it (e.g. GitHub receiving webhooks: never)
    public static function matches(array $cfg, \DateTimeInterface $t) {
	return WfSchedule::matches($cfg, $t);
    }

    //what a scheduled step ($scheduled = true) does when its schedule matches (a worker of the daemon runs it): $wf the
    //workflow, $node the step's data, $at the scheduled minute (ISO 8601); override in the node classes
    public static function runScheduled($wf, array $node, $at) {
	throw new \Exception(static::class . ' is not a scheduled step');
    }

    //what Run in the designer does for a trigger step (WorkflowController::start): $wf the saved draft, $node the step's data;
    //returns [ 'executions' => saved executions not run yet (the controller runs them after answering), 'message' => text for the user or null ];
    //null = this trigger cannot be started from Run (the default); override in trigger classes
    public static function startNow($wf, array $node) {
	return null;
    }

    //the execution variables this step sets (for the steps after it: expression suggestions and checks, Workflow::variablesAt), from its config:
    //[ name => [ type => string|number|boolean|array|object|any, info => what it holds ] ]; override in node classes
    public static function outputVariables($config) {
	return [];
    }

    //a container's variables for the steps inside it (e.g. Loop: the current item), as outputVariables(); override in container classes
    public static function innerVariables($config) {
	return [];
    }

    //starting `config` of a step when it is added in the designer (e.g. a generated token); override in node
    //classes; the designer asks for it (WorkflowController::node_init) only for classes that override it (hasInitConfig)
    public static function initConfig() {
	return [];
    }

    //whether this PHP can run the step (e.g. Database: some PDO driver of its types is loaded); not available, it is not in the designer's palette
    public static function available() {
	return true;
    }

    //utilities
    //CLD: 2026-12-13T12:00:00+02:00: the step classes: [ fqname => object name ], from the registry entries' `wfNode` (the step's fqname, $type::$name of its class),
    //built once per process without loading the classes; for code that only needs the class of a step (WfExecution builds its steps from it)
    private static $nodeClasses = null;
    public static function nodeClasses() {
	if (self::$nodeClasses === null) {
	    self::$nodeClasses = [];
	    foreach(\V::app()->om->registry as $objectName => $objDef) {
		if (!empty($objDef['wfNode']))
		    self::$nodeClasses[$objDef['wfNode']] = $objectName;
	    }
	}
	return self::$nodeClasses;
    }

    //CLD: 2026-12-13T12:00:00+02:00: the triggers called by a vendor: [ endpoint => class ], from the registry entries' `endpoint` (no class loaded). Their address
    //is /trigger/<endpoint>/<token> (controllers\TriggerController: the core's trait method <endpoint>Receive, a plugin's triggers/<endpoint>.php), their refusals
    //<endpoint>.refused in the execution log ("<label> refused")
    public static function endpoints() {
	$out = [];
	foreach(\V::app()->om->registry as $objDef) {
	    if (!empty($objDef['wfNode']) && !empty($objDef['endpoint']))
		$out[$objDef['endpoint']] = $objDef['class'];
	}
	return $out;
    }

    //getAll() built once per request (web: each request is its own; daemon: reset before each job, resetCache): the Workflow checks, the designer and the agent spec
    //call it several times
    private static $nodeDefs = null;

    //forget the cached step definitions (a long-running process before work for another account / user: the daemon's jobs)
    public static function resetCache() {
	self::$nodeDefs = null;
	self::$choices = [];
    }

    //the database choices of the config forms, read once per web request (each AI step's form asks the same lists; a workflow with several AI steps
    //builds its form for each step). Not in the console: the daemon's jobs and the check suites change the data they read back
    private static $choices = [];
    public static $rememberChoices = PHP_SAPI !== 'cli';

    public static function rememberedChoices($key, $build) {
	if (!self::$rememberChoices)
	    return $build();
	return self::$choices[$key] ??= $build();
    }

    //a model was saved or deleted (Boot): the lists may have changed
    public static function forgetChoices() {
	self::$choices = [];
    }

    //the config form of step class $class as app.smartform fields, with the choices of the current project (one step type at a time: building them for all
    //the step types took ~1.8 s and 430 queries on a project with many workflows)
    public static function schemaOf($class) {
	return \util\SmartForm::modelFields($class::configForm());
    }

    //we need to build a list of available nodes
    //what the classes declare: no config form, nothing read from the database (the form of one step: schemaOf)
    public static function getAll() {
	if (self::$nodeDefs !== null)
	    return self::$nodeDefs;

	$nodeDefs = [];
	foreach(self::nodeClasses() as $fqNodeName => $objectName) {
	    $__class = \V::app()->om->registry[$objectName]['class'];
	    //the picker's group (WfNode::$category, else from the type)
	    $category = $__class::$category ?? ([ 'trigger' => 'trigger', 'core' => 'flow' ][$__class::$type] ?? 'data');
	    if (!isset(self::CATEGORIES[$category]))
		$category = 'data';

	    $nodeDefs[$fqNodeName] = [
		'objectName' => $objectName,
		'type' => $__class::$type,
		'name' => $__class::$name,
		'label' => $__class::$label,
		'icon' => $__class::$icon,
		'inputs' => $__class::$inputs,
		'outputs' => $__class::$outputs,
		'defaultWidth' => $__class::$defaultWidth,
		'defaultHeight' => $__class::$defaultHeight,
		'minWidth' => $__class::$minWidth,
		'minHeight' => $__class::$minHeight,
		'outLabels' => $__class::$outLabels,
		//outputs that follow the config (WfNode::$outPorts)
		'outPorts' => $__class::$outPorts,
		'isContainer' => $__class::$isContainer,
		'isNote' => $__class::$isNote,
		//the picker's presentation: audience (basic / advanced), group (key, label, position)
		'audience' => $__class::$audience === 'advanced' ? 'advanced' : 'basic',
		'category' => $category,
		'categoryLabel' => self::CATEGORIES[$category],
		'categoryOrder' => array_search($category, array_keys(self::CATEGORIES)),
		'hasInitConfig' => (new \ReflectionMethod($__class, 'initConfig'))->getDeclaringClass()->getName() !== self::class,
		//the class has its own startNow(): Run in the designer can start the workflow at this trigger
		'canRun' => (new \ReflectionMethod($__class, 'startNow'))->getDeclaringClass()->getName() !== self::class,
		//CLD: 2026-12-26T12:00:00+02:00: what the designer offers for it: Retry on failure, Switch off, Pin its result, Run only this step
		'canRetry' => $__class::canRetry(),
		'canDisable' => $__class::canDisable(),
		'canPin' => $__class::canPin(),
		'canRunAlone' => $__class::canRunAlone(),
		//scheduled step (WfNode::$scheduled): util\Scheduler queues it when its schedule matches
		'scheduled' => !empty($__class::$scheduled),
	    ];
	}
	//cached for the request
	return self::$nodeDefs = $nodeDefs;
    }

    //the step definitions of the designer: getAll(), `unavailable` the steps of a feature $account's tier
    //does not have (not in the palette; those already in a workflow are still shown) and those this PHP cannot run (available(): e.g. Database without a PDO driver of its types);
    //[ 'defs' => ..., 'version' => a hash of them ]: the designer page sends the version only, the designer asks the definitions when it does not have them (WorkflowController::node_defs)
    public static function designerDefs($account) {
	$defs = self::getAll();
	foreach($defs as $fq => $def) {
	    if (!\util\Tiers::allows($account, $def['objectName']) || !\V::app()->om->getObjectClass($def['objectName'])::available())
		$defs[$fq]['unavailable'] = true;
	    //CLD: 2026-12-20T20:00:00+02:00: the palette's step and group names in the language in use (here only: getAll() keeps English, for the logs and the AI);
	    //the version follows the language (the tab asks the definitions again after a change); labelEn: the English name, also found by the palette's search
	    $defs[$fq]['label'] = \V::t($def['label']);
	    if ($defs[$fq]['label'] !== $def['label'])
		$defs[$fq]['labelEn'] = $def['label'];
	    $defs[$fq]['categoryLabel'] = \V::t($def['categoryLabel']);
	}
	//the app's version (the forms are not in $defs: a deploy can change them). Depends on the code and the tier only: a new credential or workflow
	//no longer makes each tab ask the definitions again; the dialog of a step asks its form when it opens (WorkflowController::node_schema)
	return [ 'defs' => $defs, 'version' => md5(\data\Version::NUMBER . \util\JSON::encode($defs)) ];
    }

    //what the canvas needs from the config forms, for designerDefs' $defs: portDefault (the default of the setting the outputs follow), writeVariable (the setting
    //with the variable the step sets, shown in its box). Built as for nobody signed in: no database choices, they are not used here (the same forms as in the console)
    public static function withCanvasHints($defs) {
	$user = \V::app()->user;
	$isGuest = $user->isGuest;
	$user->isGuest = true;
	try {
	    foreach($defs as $fq => $def) {
		$class = \V::app()->om->getObjectClass($def['objectName']);
		$fields = array_column(self::schemaOf($class), null, 'key');
		$port = $def['outPorts']['field'] ?? $def['outPorts']['rows'] ?? null;
		if ($port !== null)
		    $defs[$fq]['portDefault'] = $fields[$port]['default'] ?? null;
		foreach($fields as $key => $f) {
		    if (($f['variableName'] ?? null) === 'write') {
			$defs[$fq]['writeVariable'] = [ 'key' => $key, 'default' => $f['default'] ?? null ];
			break;
		    }
		}
	    }
	} finally {
	    $user->isGuest = $isGuest;
	}
	return $defs;
    }
}
