<?php

/*
    "My tasks" - the tasks of the Human task steps (models\wf\WfTask):
    /task/count     JSON { count }: how many of them, in every project (the sidebar's badge, kept up to date by app.live on tasks::changed)
    /task/list      the open tasks of the current project the user may complete (assigned to them, to their role, or to any member)
    /task/<id>      GET: the task (instructions + form); POST (JSON { answers }): checked on the server (util\SmartForm::answers), the task claimed (only one person
                  completes it) and done, the waiting run resumed after the answer -> { ok, message, links }; 422 { errors } / 409 when it is no longer open

*/
namespace controllers;

class TaskController extends \sys\SignedInController {

    public function list($req, $resp) {
	$tasks = \models\wf\WfTask::openFor(\V::app()->user, $this->account->_id, null);
	$names = [];
	$projects = [];
	foreach($tasks as $t) {
	    if (!isset($names[(string)$t->wf]))
		$names[(string)$t->wf] = (string)(\V::app()->om->findOne('Workflow', [ '_id' => $t->wf, 'aid' => $t->aid ])->name ?? '');
	    if (!isset($projects[(string)$t->project]))
		$projects[(string)$t->project] = (string)(\V::app()->om->findOne('Project', [ '_id' => $t->project, 'aid' => $t->aid ])->name ?? '');
	}
	$this->render('list', compact('tasks', 'names', 'projects'));
    }

    //CLD: 2026-11-28T10:00:00Z: the sidebar's badge (layouts/main_aside.php counts the same)
    public function count($req, $resp) {
	$resp->sendJSON([ 'ok' => true, 'count' => count(\models\wf\WfTask::openFor(\V::app()->user, $this->account->_id, null)) ]);
    }

    public function open($req, $resp) {
	$id = (string)($req->query['id'] ?? '');
	$post = $req->is('post');
	$task = \util\Validator::rule('oid', $id) ? \V::app()->om->findOne('WfTask', [ '_id' => $id, 'aid' => $this->account->_id ]) : null;
	if (!$task || !$task->isFor(\V::app()->user)) {
	    if ($post)
		$resp->sendJSON([ 'ok' => false, 'error' => \V::t('This task does not exist, or it is not yours.') ], true, 404);
	    \V::app()->error(404, \V::t('This task does not exist, or it is not yours.'));
	}
	$expired = $task->due_at instanceof \MongoDB\BSON\UTCDateTime && (int)(string)$task->due_at <= (int)(microtime(true) * 1000);
	if (!$post) {
	    $this->render('open', compact('task', 'expired'));
	    return;
	}
	if ($task->state !== 'open' || $expired)
	    $resp->sendJSON([ 'ok' => false, 'error' => $task->state === 'done' ? 'This task was already completed.' : 'This task is no longer open.' ], true, 409);

	$form = \util\SmartForm::normalize($task->form ?? []);
	[ $answers, $errors ] = \util\SmartForm::answers($form, is_array($req->data['answers'] ?? null) ? $req->data['answers'] : []);
	if ($errors)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('Some fields need attention.'), 'errors' => $errors ], true, 422);

	//only one person completes it
	if (\V::app()->om->updateMany('WfTask', [ '_id' => $task->_id, 'state' => 'open' ], [ '$set' => [ 'state' => 'done' ] ]) < 1)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('This task was already completed.') ], true, 409);
	$task = \V::app()->om->findById('WfTask', (string)$task->_id);
	$task->answers = $answers;
	$task->completed_by = \V::app()->user->_id;
	$task->completed_at = new \MongoDB\BSON\UTCDateTime();
	$task->save();
	//CLD: 2026-11-28T10:00:00Z: the other open pages of the account (My tasks, its badge, the Overview)
	\util\Daemon::push('tasks::changed', [ 'aid' => $task->aid ], [ 'project' => (string)$task->project ]);

	//an AI step's approval: who decided what, with the arguments (the audit log)
	if ((string)$task->kind === 'ai-approval')
	    \models\AuditLog::record('ai.approval', $task, \models\node\NodeAppAi::decisionsText($task));

	//the run resumed by the daemon (queued)
	$exe = \V::app()->om->findOne('WfExecution', [ '_id' => $task->execution, 'aid' => $task->aid ]);
	if ($exe && $exe->canRun())
	    $exe->queue('task completed by ' . (string)\V::app()->user->name);
	//CLD: 2026-12-06T12:00:00+02:00: an AI step's approval: its person's chat page no longer says it waits (app.agentchat: chat::changed)
	$chat = $exe && (string)$task->kind === 'ai-approval' ? \models\agent\AgentConversation::ofExecution($exe) : null;
	if ($chat && !empty($chat[0]['user']))
	    \util\Daemon::push('chat::changed', [ 'aid' => $chat[0]['aid'], 'user' => $chat[0]['user'] ], [ 'conversation' => (string)$chat[0]['_id'] ]);

	//CLD: 2026-12-22T22:45:00Z: where to go on (views/form/_fill): the next open task, the list
	$next = \models\wf\WfTask::openFor(\V::app()->user, $this->account->_id, null)[0] ?? null;
	$links = [ [ 'label' => \V::t('Back to My tasks'), 'url' => '/task/list' ] ];
	if ($next)
	    array_unshift($links, [ 'label' => \V::t('Next task: {:title}', [ 'title' => (string)$next->title ]), 'url' => '/task/' . (string)$next->_id ]);
	$resp->sendJSON([ 'ok' => true, 'message' => \V::t('Done, thank you.'), 'links' => $links ]);
    }
}
