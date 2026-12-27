<?php

/*
    a task of a Human task step (models\node\NodeAppTask):
	its form, who may complete it (users, roles of the project; none listed: any project member),
	the run waiting for it (execution + step), its state (open, done, expired) and, when done, the answers and who gave them.

    Completed in "My tasks" (controllers\TaskController), or by a guest with their link (controllers\GuestController); completing (complete()) resumes the run
    kind: `ai-approval` (an AI step's tool calls waiting for approval: models\node\NodeAppAi::askApproval), calls (the calls it decides: [ { tool, label,
    arguments } ]); state `cancelled`: its run was killed (WfExecution::kill)
*/

namespace models\wf;

class WfTask extends \sys\BaseModel {
    protected static $collection = 'wf_tasks';
    public static $indexes = [
	[ [ 'aid' => 1, 'project' => 1, 'state' => 1 ], [] ],
	[ [ 'execution' => 1 ], [] ],
	[ [ 'wf' => 1 ], [] ],
	[ [ 'guests.token_hash' => 1 ], [ 'sparse' => true ] ],
    ];

    const STATES = [
	'open' => 'Open',
	'done' => 'Done',
	'expired' => 'Expired',
	//its run was killed
	'cancelled' => 'Cancelled',
    ];

    public function getSchema() {
	$fields = [
	    [
		'key' => 'title',
		'type' => 'text',
		'label' => 'Task',
		'required' => true
	    ],
	    [
		'key' => 'instructions',
		'type' => 'textarea',
		'label' => 'Instructions'
	    ],
	    [
		'key' => 'form',
		'type' => 'array',
		'label' => 'Form'
	    ],
	    [
		'key' => 'submitLabel',
		'type' => 'text',
		'label' => 'Button'
	    ],
	    [
		'key' => 'users',
		'type' => 'array',
		'label' => 'Assigned users'
	    ],
	    [
		'key' => 'roles',
		'type' => 'array',
		'label' => 'Assigned roles'
	    ],
	    [
		'key' => 'state',
		'type' => 'select',
		'label' => 'State',
		'default' => 'open',
		'choices' => self::STATES
	    ],
	    [
		'key' => 'answers',
		'type' => 'array',
		'label' => 'Answers'
	    ],
	    [
		'key' => 'completed_by',
		'type' => 'object',
		'object' => 'User',
		'label' => 'Completed by'
	    ],
	    //CLD: 2026-12-27T12:00:00+02:00: the people asked by a link (Guests by email): [ { email, token_hash: SHA-256 of the link's token } ], until when their links work, and the
	    //address of the one who completed it
	    [
		'key' => 'guests',
		'type' => 'array',
		'label' => 'Guests',
		'perm:read' => 'nobody',
		'perm:update' => 'nobody'
	    ],
	    [
		'key' => 'guests_until',
		'type' => 'datetime',
		'label' => 'Guest links until'
	    ],
	    [
		'key' => 'completed_guest',
		'type' => 'text',
		'label' => 'Completed by guest'
	    ],
	    [
		'key' => 'completed_at',
		'type' => 'datetime',
		'label' => 'Completed at'
	    ],
	    [
		'key' => 'due_at',
		'type' => 'datetime',
		'label' => 'Due'
	    ],
	    [
		'key' => 'wf',
		'type' => 'object',
		'object' => 'Workflow',
		'label' => 'Workflow'
	    ],
	    [
		'key' => 'execution',
		'type' => 'object',
		'object' => 'WfExecution',
		'label' => 'Execution'
	    ],
	    [
		'key' => 'node',
		'type' => 'text',
		'label' => 'Step'
	    ],
	    //what the task is for (empty: a Human task; ai-approval: an AI step's tool calls), the calls it decides
	    [
		'key' => 'kind',
		'type' => 'text',
		'label' => 'Kind'
	    ],
	    [
		'key' => 'calls',
		'type' => 'array',
		'label' => 'Calls'
	    ],
	    //an agent's approval: the person talking to it (isFor)
	    [
		'key' => 'not_by',
		'type' => 'text',
		'label' => 'Not by'
	    ],
	    [
		'key' => 'project',
		'type' => 'object',
		'object' => 'Project',
		'label' => 'Project'
	    ],
	];
	return array_merge($fields, $this->getSystemSchema());
    }

    //whether user $user may complete it: a member of its project, and listed (by user, or by role: the project role or the account role); nobody listed = any member
    public function isFor($user) {
	if (empty($user) || empty($user->_id))
	    return false;
	$project = \V::app()->om->findOne('Project', [ '_id' => $this->project, 'aid' => $this->aid ]);
	$member = $project ? ($project->members[(string)$user->_id] ?? null) : null;
	if ($member === null)
	    return false;
	$users = array_map('strval', (array)($this->users ?? []));
	$roles = array_map('strval', (array)($this->roles ?? []));
	//an approval asked by an agent in a conversation, with no approvers chosen: any member but the person talking to it, who could otherwise approve what they asked for themselves
	if (!$users && !$roles)
	    return (string)($this->not_by ?? '') !== (string)$user->_id;
	return in_array((string)$user->_id, $users, true) || in_array((string)($member['role'] ?? ''), $roles, true) || in_array((string)($user->role ?? ''), $roles, true);
    }

    //CLD: 2026-12-27T12:00:00+02:00: a link for each address of $emails, working until $until (seconds) at most: [ address => token ]; only their hashes are kept. Not saved here
    public function inviteGuests(array $emails, $until) {
	$tokens = [];
	foreach($emails as $email)
	    $tokens[$email] = bin2hex(random_bytes(20));
	$this->guests = array_map(fn($email, $token) => [ 'email' => $email, 'token_hash' => hash('sha256', $token) ], array_keys($tokens), array_values($tokens));
	$this->guests_until = new \MongoDB\BSON\UTCDateTime($until * 1000);
	return $tokens;
    }

    //until when the guests' links work (seconds): guests_until, or the task's time limit when it is sooner
    public function guestUntil() {
	$times = array_filter([ $this->guests_until, $this->due_at ], fn($t) => $t instanceof \MongoDB\BSON\UTCDateTime);
	return $times ? intdiv(min(array_map(fn($t) => (int)(string)$t, $times)), 1000) : 0;
    }

    //the task of a guest's link and the guest's address: [ task, email ], or null. Of any account: the token is the credential
    public static function byGuestToken($token) {
	if (!is_string($token) || !preg_match('/^[a-f0-9]{40}$/', $token))
	    return null;
	$hash = hash('sha256', $token);
	$task = \V::app()->om->acrossAccounts(fn() => \V::app()->om->findOne('WfTask', [ 'guests.token_hash' => $hash ]));
	foreach((array)($task->guests ?? []) as $g)
	    if (hash_equals((string)$g['token_hash'], $hash))
		return [ $task, (string)$g['email'] ];
	return null;
    }

    //whether it can still be completed: open, its time limit not passed
    public function canComplete() {
	return $this->state === 'open' && !($this->due_at instanceof \MongoDB\BSON\UTCDateTime && (int)(string)$this->due_at <= (int)(microtime(true) * 1000));
    }

    //completes it with $answers (checked: util\SmartForm::answers) by $user, or by the guest of address $guest, and resumes the run; false: someone else was first
    public function complete(array $answers, $user, $guest = null) {
	$om = \V::app()->om;
	//only one person completes it
	if ($om->updateMany('WfTask', [ '_id' => $this->_id, 'state' => 'open' ], [ '$set' => [ 'state' => 'done' ] ]) < 1)
	    return false;
	$task = $om->findById('WfTask', (string)$this->_id);
	$task->answers = $answers;
	if ($user)
	    $task->completed_by = $user->_id;
	else
	    $task->completed_guest = (string)$guest;
	$task->completed_at = new \MongoDB\BSON\UTCDateTime();
	$task->save();
	//CLD: 2026-11-28T10:00:00Z: the other open pages of the account (My tasks, its badge, the Overview)
	\util\Daemon::push('tasks::changed', [ 'aid' => $task->aid ], [ 'project' => (string)$task->project ]);

	//an AI step's approval: who decided what, with the arguments (the audit log)
	if ((string)$task->kind === 'ai-approval')
	    \models\AuditLog::record('ai.approval', $task, \models\node\NodeAppAi::decisionsText($task));

	//the run resumed by the daemon (queued)
	$exe = $om->findOne('WfExecution', [ '_id' => $task->execution, 'aid' => $task->aid ]);
	if ($exe && $exe->canRun())
	    $exe->queue('task completed by ' . ($user ? (string)$user->name : "{$guest} (guest)"));
	//CLD: 2026-12-06T12:00:00+02:00: an AI step's approval: its person's chat page no longer says it waits (app.agentchat: chat::changed)
	$chat = $exe && (string)$task->kind === 'ai-approval' ? \models\agent\AgentConversation::ofExecution($exe) : null;
	if ($chat && !empty($chat[0]['user']))
	    \util\Daemon::push('chat::changed', [ 'aid' => $chat[0]['aid'], 'user' => $chat[0]['user'] ], [ 'conversation' => (string)$chat[0]['_id'] ]);
	return true;
    }

    //the open tasks user $user may complete in project $project (null: every project)
    //CLD: 2026-12-22T22:45:00Z: the most urgent first: by due date (the overdue ones on top), then those without one, the newest first
    public static function openFor($user, $aid, $project) {
	$tasks = [];
	$query = [ 'aid' => $aid, 'state' => 'open' ];
	if ($project !== null)
	    $query['project'] = $project;
	foreach(\V::app()->om->find('WfTask', $query, [ 'sort' => [ '_id' => -1 ], 'limit' => 500 ]) as $t) {
	    if ($t->isFor($user))
		$tasks[] = $t;
	}
	$due = fn($t) => $t->due_at instanceof \MongoDB\BSON\UTCDateTime ? (int)(string)$t->due_at : PHP_INT_MAX;
	usort($tasks, fn($a, $b) => $due($a) <=> $due($b));
	return $tasks;
    }

    //hook workflow:before-delete (sys\Boot): a deleted workflow's tasks go away
    public static function beforeWorkflowDelete($wf) {
	//CLD: 2026-11-28T10:00:00Z: open ones among them: the open pages of the account told (My tasks, its badge, the Overview)
	$open = false;
	foreach(\V::app()->om->find('WfTask', [ 'wf' => $wf->_id ]) as $task) {
	    $open = $open || $task->state === 'open';
	    $task->delete();
	}
	if ($open)
	    \util\Daemon::push('tasks::changed', [ 'aid' => $wf->aid ], [ 'project' => (string)$wf->project ]);
    }
}
