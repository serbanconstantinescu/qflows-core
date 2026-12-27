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
	$expired = !$task->canComplete();
	if (!$post) {
	    $this->render('open', compact('task', 'expired'));
	    return;
	}
	if ($expired)
	    $resp->sendJSON([ 'ok' => false, 'error' => $task->state === 'done' ? 'This task was already completed.' : 'This task is no longer open.' ], true, 409);

	$form = \util\SmartForm::normalize($task->form ?? []);
	[ $answers, $errors ] = \util\SmartForm::answers($form, is_array($req->data['answers'] ?? null) ? $req->data['answers'] : []);
	if ($errors)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('Some fields need attention.'), 'errors' => $errors ], true, 422);

	if (!$task->complete($answers, \V::app()->user))
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('This task was already completed.') ], true, 409);

	//CLD: 2026-12-22T22:45:00Z: where to go on (views/form/_fill): the next open task, the list
	$next = \models\wf\WfTask::openFor(\V::app()->user, $this->account->_id, null)[0] ?? null;
	$links = [ [ 'label' => \V::t('Back to My tasks'), 'url' => '/task/list' ] ];
	if ($next)
	    array_unshift($links, [ 'label' => \V::t('Next task: {:title}', [ 'title' => (string)$next->title ]), 'url' => '/task/' . (string)$next->_id ]);
	$resp->sendJSON([ 'ok' => true, 'message' => \V::t('Done, thank you.'), 'links' => $links ]);
    }
}
