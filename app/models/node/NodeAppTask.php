<?php

/*
    Human task - the run waits until a person completes the step's form (assigned users / roles of the project, in "My tasks").
    The first visit creates a task (models\wf\WfTask: title and instructions with their {{ }} rendered, the form,
    who may complete it, the due time) and sleeps;
    completing it (TaskController) resumes the run:
	the answers go into one variable (default `task`), who gave them into `<variable>_user`, and the run goes on at `done`.
	Optional time limit (Time limit unit not "none"): when it passes first, the task expires and the run goes on at `timeout`
    CLD: 2026-12-27T12:00:00+02:00: Guests: e-mail addresses of people without a user; each gets a link of their own to the task's page (controllers\GuestController), which works for one
    answer, until the time limit or GUEST_DAYS. Only in the projects where the account's owners turned guest links on (Account::guestsEnabled)
*/

namespace models\node;

class NodeAppTask extends \models\wf\WfNode {
    public static $type = 'app';
    public static $name = 'task';
    public static $label = 'Human task';
    public static $icon = 'bi-person-check';
    //the step picker: in Flow
    public static $category = 'flow';
    public static $inputs = 1;
    public static $retries = false;
    public static $outputs = 1;
    //with a time limit: done + timeout
    public static $outPorts = [
	'field' => 'timeoutUnit',
	'values' => [
	    'minutes' => [ 'done', 'timeout' ],
	    'hours' => [ 'done', 'timeout' ],
	    'days' => [ 'done', 'timeout' ]
	]
    ];

    const MAX_GUESTS = 20;
    //a guest's link works this long at most
    const GUEST_DAYS = 30;

    const UNITS = [ 'none' => 'No time limit' ] + \data\Constants::TIME_UNITS;

    //the choices of the current project (the designer's user): its members, the account's roles
    //public (the AI steps' approvers: util\agent\Tools::approvalFields)
    public static function memberChoices() {
	if (\V::app()->config('app.mode') != 'web' || \V::app()->user->isGuest || empty(\V::app()->user->crtProject))
	    return [];
	$account = \V::app()->config('rt.account');
	$project = \V::app()->om->findOne('Project', [ '_id' => \V::app()->user->crtProject, 'aid' => $account->_id ?? null ]);
	$choices = [];
	foreach(array_keys((array)($project->members ?? [])) as $uid) {
	    $u = \V::app()->om->findById('User', (string)$uid);
	    if ($u)
		$choices[(string)$u->_id] = (string)$u;
	}
	asort($choices);
	return $choices;
    }

    public static function roleChoices() {
	if (\V::app()->config('app.mode') != 'web' || \V::app()->user->isGuest)
	    return [];
	$choices = [];
	foreach(\V::app()->om->find('Role', [ 'aid' => \V::app()->config('rt.account')->_id ?? null ], [ 'sort' => [ 'name' => 1 ] ]) as $r)
	    $choices[(string)$r->_id] = (string)$r->name;
	return $choices;
    }

    public static function configSchema() {
	return [
	    [
		'key' => 'title',
		'type' => 'text',
		'label' => 'Task',
		'required' => true,
		'default' => 'Please complete this task',
		'help' => 'Its name in My tasks; {{ }} for expressions, e.g. Approve {{ form.amount }} EUR',
		'ui' => [ 'expression' => true ],
	    ],
	    [
		'key' => 'instructions',
		'type' => 'textarea',
		'label' => 'Instructions',
		'help' => 'Shown above the form; {{ }} for expressions',
		'ui' => [ 'rows' => 2, 'expression' => true ],
	    ],
	    [
		'key' => 'users',
		'type' => 'select',
		'multiple' => true,
		'choices' => static::memberChoices(),
		'label' => 'Assigned users',
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'roles',
		'type' => 'select',
		'multiple' => true,
		'choices' => static::roleChoices(),
		'label' => 'Assigned roles',
		'help' => 'No user and no role: any project member',
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'assignTo',
		'type' => 'text',
		'label' => 'Also assigned to',
		'help' => 'Optional: an expression giving a user (id, username or e-mail), e.g. {{ form_user.id }}',
		'ui' => [ 'expression' => true, 'width' => 6 ],
	    ],
	    [
		'key' => 'guests',
		'type' => 'text',
		'label' => 'Guests by email',
		'help' => 'People without a user, e.g. {{ form.email }}: each gets a link to the form, for one answer. Turned on per project in Account settings, Guest links',
		'ui' => [ 'expression' => true, 'width' => 6 ],
	    ],
	    [
		'key' => 'form',
		'type' => 'array',
		'label' => 'Form',
		'required' => true,
		'default' => [ 'direction' => 'vertical', 'fields' => [] ],
		'ui' => [ 'type' => 'formdesigner' ],
	    ],
	    [
		'key' => 'submitLabel',
		'type' => 'text',
		'label' => 'Button',
		'default' => 'Complete',
		'ui' => [ 'width' => 4 ],
	    ],
	    [
		'key' => 'timeoutUnit',
		'type' => 'select',
		'label' => 'Time limit',
		'required' => true,
		'default' => 'none',
		'choices' => self::UNITS,
		'ui' => [ 'width' => 4 ],
	    ],
	    [
		//not under "Advanced…" (the designer's section of the technical settings, where a step's timeout goes): the task's deadline, next to its unit
		'key' => 'timeout',
		'type' => 'number',
		'label' => 'After',
		'default' => 1,
		'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => 100000, 'skipEmpty' => true, 'message' => 'At least 1' ] ],
		'ui' => [ 'advanced' => false, 'width' => 4, 'showIf' => [ 'key' => 'timeoutUnit', 'operator' => 'ne', 'value' => 'none' ] ],
	    ],
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Answers variable',
		'required' => true,
		'default' => 'task',
		'help' => 'The answers by key; who gave them: <variable>_user',
		'validate' => [
		    [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ]
		],
		'ui' => [ 'width' => 6, 'variableName' => 'write' ],
	    ],
	];
    }

    //the form stored normalized (util\SmartForm), with at least one field
    public function validates($options = []) {
	$valid = parent::validates($options);
	$config = is_array($this->config) ? $this->config : [];
	$config['form'] = \util\SmartForm::normalize($config['form'] ?? []);
	$this->config = $config;
	foreach(\util\SmartForm::errors($config['form']) as $m) {
	    $this->errors('config', "Form: {$m}");
	    $valid = false;
	}
	if (!\util\SmartForm::inputs($config['form'])) {
	    $this->errors('config', 'Form: add at least one field');
	    $valid = false;
	}
	//the users: members of the workflow's project; the roles: of its account
	$wf = $this->workflow;
	if ($wf && trim((string)($config['guests'] ?? '')) !== '' && ($why = self::guestsRefused($wf->aid, $wf->project)) !== null) {
	    $this->errors('config', 'Guests by email: ' . $why);
	    $valid = false;
	}
	$project = $wf ? \V::app()->om->findOne('Project', [ '_id' => $wf->project, 'aid' => $wf->aid ]) : null;
	foreach((array)($config['users'] ?? []) as $uid) {
	    if (!$project || !isset($project->members[(string)$uid])) {
		$this->errors('config', 'Assigned users: one of them is not a member of the project');
		$valid = false;
		break;
	    }
	}
	foreach((array)($config['roles'] ?? []) as $rid) {
	    if (!$wf || !\util\Validator::rule('oid', (string)$rid) || !\V::app()->om->findOne('Role', [ '_id' => (string)$rid, 'aid' => $wf->aid ])) {
		$this->errors('config', 'Assigned roles: one of them is not a role of the account');
		$valid = false;
		break;
	    }
	}
	return $valid;
    }

    //why a task of project $project cannot be sent to guests; null: it can
    private static function guestsRefused($aid, $project) {
	if (!\V::app()->om->findById('Account', (string)$aid)?->guestsEnabled($project))
	    return 'guest links are off in this project: the account\'s owners turn them on in Account settings, Guest links';
	return \util\EmailSend::installationServer() === null ? 'this installation sends no email (SMTP_HOST is not set)' : null;
    }

    public static function outputVariables($config) {
	$config = is_array($config) ? $config : [];
	$name = (string)($config['variable'] ?? 'task');
	if (!\util\Validator::isIdentifier($name))
	    return [];
	return [
	    $name => \util\SmartForm::type(\util\SmartForm::normalize($config['form'] ?? []), 'the answers of the task'),
	    $name . '_user' => [ 'type' => 'object', 'info' => 'who completed the task', 'fields' => [ 'id' => [ 'type' => 'string' ], 'name' => [ 'type' => 'string' ], 'email' => [ 'type' => 'string' ],
		'guest' => [ 'type' => 'boolean', 'info' => 'true: a guest, by their link (no id; the name is the address)' ] ] ],
	];
    }

    public function execute($edgeId = null) {
	$task = !empty($this->task) ? \V::app()->om->findById('WfTask', (string)$this->task) : null;
	if ($task === null)
	    return $this->open();

	if ($task->state === 'done') {
	    $name = (string)$this->cfg('variable', 'task');
	    $user = $task->completed_by ? \V::app()->om->findById('User', (string)$task->completed_by) : null;
	    $guest = (string)$task->completed_guest;
	    $this->exec->setVariable($name, is_array($task->answers) ? $task->answers : []);
	    $this->exec->setVariable($name . '_user', $user ? [ 'id' => (string)$user->_id, 'name' => (string)$user, 'email' => (string)$user->email, 'guest' => false ]
		: ($guest !== '' ? [ 'id' => null, 'name' => $guest, 'email' => $guest, 'guest' => true ] : null));
	    $this->exec->log($this->wfid, 'task done by ' . ($user ? (string)$user : ($guest !== '' ? "{$guest} (guest)" : 'someone')));
	    $this->task = null;
	    $this->resume_at = null;
	    return [ 0 ];
	}
	//the time limit passed first: the task expires (if nobody completed it meanwhile)
	if ($task->state === 'open' && $task->due_at instanceof \MongoDB\BSON\UTCDateTime && (int)(string)$task->due_at <= (int)(microtime(true) * 1000)) {
	    if (\V::app()->om->updateMany('WfTask', [ '_id' => $task->_id, 'state' => 'open' ], [ '$set' => [ 'state' => 'expired' ] ]) > 0) {
		$this->exec->log($this->wfid, 'task expired');
		//CLD: 2026-11-28T10:00:00Z: the open pages of the account (My tasks, its badge, the Overview)
		\util\Daemon::push('tasks::changed', [ 'aid' => $task->aid ], [ 'project' => (string)$task->project ]);
		$this->task = null;
		$this->resume_at = null;
		return [ 1 ];
	    }
	    return $this->execute($edgeId);
	}
	if ($task->state === 'expired') {
	    $this->task = null;
	    $this->resume_at = null;
	    return [ 1 ];
	}
	return self::SLEEP;
    }

    //the task: created, the run sleeps until it is completed (or its time limit)
    private function open() {
	$vars = $this->exec->expressionVariables();
	$users = array_values(array_map('strval', (array)$this->cfg('users', [])));
	$also = $this->textSetting($vars, 'assignTo');
	if ($also !== '') {
	    $u = \util\Validator::rule('oid', $also) ? \V::app()->om->findOne('User', [ '_id' => $also, 'aid' => $this->exec->aid ]) : null;
	    //CLD: 2026-11-17T22:30:00+02:00: an email matched in lower case, as the users' emails are stored
	    $u = $u ?: \V::app()->om->findOne('User', [ 'aid' => $this->exec->aid, '$or' => [ [ 'username' => $also ], [ 'email' => mb_strtolower(trim($also)) ] ] ]);
	    if (!$u)
		throw new \ErrorException("Human task: no user `{$also}` (Also assigned to)");
	    $users[] = (string)$u->_id;
	}
	$guests = $this->guests($vars);
	$unit = (string)$this->cfg('timeoutUnit', 'none');
	$due = isset(\data\Constants::TIME_UNIT_SECONDS[$unit]) ? new \MongoDB\BSON\UTCDateTime((time() + max(1, (int)$this->cfg('timeout', 1)) * \data\Constants::TIME_UNIT_SECONDS[$unit]) * 1000) : null;
	$task = \V::app()->om->create('WfTask', [
	    'aid' => $this->exec->aid,
	    'project' => $this->exec->project,
	    'wf' => $this->exec->wf,
	    'execution' => $this->exec->_id,
	    'node' => $this->wfid,
	    'title' => mb_substr($this->textSetting($vars, 'title') ?: (string)$this->title, 0, 300),
	    'instructions' => mb_substr($this->textSetting($vars, 'instructions'), 0, 10000),
	    'form' => \util\SmartForm::normalize($this->cfg('form', [])),
	    'submitLabel' => (string)$this->cfg('submitLabel', 'Complete'),
	    'users' => array_values(array_unique($users)),
	    'roles' => array_values(array_map('strval', (array)$this->cfg('roles', []))),
	    'state' => 'open',
	    'due_at' => $due,
	]);
	$links = $guests ? $task->inviteGuests($guests, time() + self::GUEST_DAYS * 86400) : [];
	$task->save();
	$this->emailGuests($task, $links);
	//CLD: 2026-11-28T10:00:00Z: the open pages of the account (My tasks, its badge, the Overview); a toast for who may complete it
	\util\Daemon::push('tasks::changed', [ 'aid' => $task->aid ], [ 'project' => (string)$task->project ]);
	\util\Toasts::taskOpened($task);
	$this->task = (string)$task->_id;
	$this->resume_at = $due;
	$this->exec->log($this->wfid, 'task created: ' . $task->title . ($guests ? ', link sent to ' . implode(', ', $guests) : ''));
	return self::SLEEP;
    }

    //the guests' addresses: an expression's list, or text separated by commas / semicolons / spaces
    private function guests(array $vars) {
	$value = \util\Expression::render((string)$this->cfg('guests', ''), $vars);
	$list = is_array($value) ? array_map([ \util\Expression::class, 'toText' ], array_values($value)) : preg_split('/[\s,;]+/', \util\Expression::toText($value));
	$list = array_values(array_unique(array_filter(array_map(fn($a) => mb_strtolower(trim($a)), $list), fn($a) => $a !== '')));
	if (!$list)
	    return [];
	if (($why = self::guestsRefused($this->exec->aid, $this->exec->project)) !== null)
	    throw new \ErrorException('Human task: ' . $why);
	if (count($list) > self::MAX_GUESTS)
	    throw new \ErrorException('Human task: more than ' . self::MAX_GUESTS . ' guests');
	foreach($list as $a) {
	    if (!\util\Validator::rule('email', $a, 'any'))
		throw new \ErrorException("Human task: `{$a}` (Guests by email) is not an e-mail address");
	}
	return $list;
    }

    //$links: address => token
    private function emailGuests($task, array $links) {
	if (!$links)
	    return;
	$account = \V::app()->om->findById('Account', (string)$task->aid);
	$project = \V::app()->om->findOne('Project', [ '_id' => $task->project, 'aid' => $task->aid ]);
	$until = $task->guestUntil();
	foreach($links as $email => $token)
	    \util\EmailSend::system('task_guest', $email, [ 'title' => (string)$task->title, 'account' => (string)$account->name ?: (string)$account->hostname, 'project' => (string)$project?->name,
		'until' => date((string)($account->datetime_format ?: 'Y-m-d H:i'), $until), 'link' => \V::app()->createAbsoluteUrl('/guest/' . $token) ], (string)$account->language);
    }

    //setting $key as text, trimmed, its {{ }} rendered against $vars
    private function textSetting(array $vars, $key) {
	return trim(\util\Expression::toText(\util\Expression::render((string)$this->cfg($key, ''), $vars)));
    }
}
