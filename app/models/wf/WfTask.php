<?php

/*
    a task of a Human task step (models\node\NodeAppTask):
	its form, who may complete it (users, roles of the project; none listed: any project member),
	the run waiting for it (execution + step), its state (open, done, expired) and, when done, the answers and who gave them.

    Completed in "My tasks" (controllers\TaskController); completing resumes the run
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
