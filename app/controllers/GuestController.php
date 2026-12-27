<?php

/*
    CLD: 2026-12-27T12:00:00+02:00: the page of a Human task sent to a guest (models\node\NodeAppTask: Guests by email), without signing in: the link's token is the credential
    /guest/<token>   GET: the instructions and the form (nothing changes: a mail scanner may open the link); POST (JSON { answers }): as TaskController::open -> { ok, message },
                     422 { errors }, 409 when the task is no longer open
    Refused when the project's guest links are off (Account::guestsEnabled) or the account is suspended
*/
namespace controllers;

class GuestController extends \sys\BaseController {
    public $layout = 'form';

    public function open($req, $resp) {
	$post = $req->is('post');
	$resp->addHeader('X-Robots-Tag', 'noindex, nofollow');
	$resp->addHeader('Cache-Control', 'no-store');

	[ $task, $email ] = \models\wf\WfTask::byGuestToken((string)($req->query['id'] ?? '')) ?? [ null, null ];
	$account = $task && !\models\Account::isSuspended($task->aid) ? \V::app()->om->acrossAccounts(fn() => \V::app()->om->findById('Account', (string)$task->aid)) : null;
	if (!$account || !$account->guestsEnabled($task->project))
	    $this->fail(404, \V::t('This link does not exist, or it no longer works.'));
	//the page is of the task's account, also for a user signed in to another one
	\V::app()->var('rt.account', $account);

	$open = $task->canComplete() && $task->guestUntil() > time();
	if (!$post) {
	    $this->render('open', compact('task', 'open', 'account') + [ 'url' => '/guest/' . $req->query['id'] ]);
	    return;
	}
	if (!$open)
	    $this->fail(409, $task->state === 'done' ? \V::t('This task was already completed.') : \V::t('This task is no longer open.'));

	[ $answers, $errors ] = \util\SmartForm::answers(\util\SmartForm::normalize($task->form ?? []), is_array($req->data['answers'] ?? null) ? $req->data['answers'] : []);
	if ($errors)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('Some fields need attention.'), 'errors' => $errors ], true, 422);
	if (!$task->complete($answers, null, $email))
	    $this->fail(409, \V::t('This task was already completed.'));
	$resp->sendJSON([ 'ok' => true, 'message' => \V::t('Done, thank you.') ]);
    }

    //refused with $status: a JSON answer to the form's post, else the error page
    private function fail($status, $message) {
	if (\V::app()->request->is('post'))
	    \V::app()->response->sendJSON([ 'ok' => false, 'error' => $message ], true, $status);
	\V::app()->error($status, $message);
    }
}
