<?php

/*
    the pages of the Form triggers (models\node\NodeTriggerForm):
//  /form/<token>   GET: the form (project members: the app's layout, login required; public: a page of its own, no login); POST (JSON { answers }): the answers
//                  checked on the server (util\SmartForm::answers) -> { ok, message } and the workflow's published version started (after the answer), or
//                  422 { errors: { key: message } }
//  /form/list      the forms of the current project (members)
*/
namespace controllers;

use \models\node\NodeTriggerForm;

class FormController extends \sys\BaseController {

    public function list($req, $resp) {
	if (\V::app()->user->isGuest)
	    $this->redirect(\V::app()->user->getLoginUrl());
	$account = \V::app()->config('rt.account');
	//the forms of every project of the account the user may open: public ones, and members ones of
	//the projects the user is a member of (as FormController::open)
	$aid = $account->_id ?? null;
	$forms = [];
	$projects = [];
	$member = [];
	//CLD: 2026-12-01T12:00:00Z: the workflows whose published trigger is a Form (Workflow.live_trigger)
	foreach(\V::app()->om->find('Workflow', [ 'aid' => $aid, 'live_trigger.fqname' => 'trigger::form' ], [ 'sort' => [ 'live_trigger.title' => 1 ] ]) as $wf) {
	    $pid = (string)$wf->project;
	    if (!array_key_exists($pid, $member))
		$member[$pid] = \models\Project::isMember($wf->project, $wf->aid, \V::app()->user->_id);
	    if (($wf->live_trigger['data']['access'] ?? 'members') !== 'public' && !$member[$pid])
		continue;
	    if (!isset($projects[$pid]))
		$projects[$pid] = (string)(\V::app()->om->findOne('Project', [ '_id' => $wf->project, 'aid' => $wf->aid ])->name ?? '');
	    $forms[] = $wf;
	}
	$this->render('list', compact('forms', 'projects'));
    }

    public function open($req, $resp) {
	$token = (string)($req->query['id'] ?? '');
	$post = $req->is('post');


	//the published step of the token (Workflow.live_trigger); it may be of another account than a signed-in user's: looked up across the accounts (ObjectManager
	//account guard)
	$wf = \models\TriggerToken::isToken($token, 'hex')
	    ? \V::app()->om->acrossAccounts(fn() => \V::app()->om->findOne('Workflow', [ 'live_trigger.fqname' => 'trigger::form', 'live_trigger.token' => $token ])) : null;
	$version = $wf ? $wf->publishedVersion() : null;
	$live = $version ? $wf->forVersion($version) : null;
	$node = null;
	foreach((is_array($live->nodes ?? null) ? $live->nodes : []) as $n) {
	    if (($n['wfid'] ?? null) === $wf->live_trigger['wfid'])
		$node = $n;
	}
	if (empty($node))
	    $this->fail(404, 'This form does not exist.');
	//CLD: 2026-12-05T12:00:00+02:00: a suspended account's form is neither shown nor sent (as a Chat's)
	if (\models\Account::isSuspended($wf->aid))
	    $this->fail(404, 'This form is not available now.');

	$cfg = $node['config'];
	$public = ($cfg['access'] ?? 'members') === 'public';

	//who may fill it in
	$guest = \V::app()->user->isGuest;
	if (!$public) {
	    if ($guest) {
		if ($post)
		    $this->fail(401, 'Log in to send this form.');
		\V::app()->user->setReturnUrl('/form/' . $token);
		$this->redirect(\V::app()->user->getLoginUrl());
	    }
	    if ((string)(\V::app()->config('rt.account')->_id ?? '') !== (string)$wf->aid || !\models\Project::isMember($wf->project, $wf->aid, \V::app()->user->_id))
		$this->fail(403, 'This form is for the members of its project.');
	}
	//also for a signed-in user of another account (a public form: the members-only ones were refused above): the form runs in its own account
	if ($guest || (string)(\V::app()->config('rt.account')->_id ?? '') !== (string)$wf->aid)
	    \V::app()->var('rt.account', \V::app()->om->findById('Account', $wf->aid));
	if ($wf->status !== \models\Workflow::PUBLISHED)
	    $this->fail(409, 'This form is not available now.');

	$form = \util\SmartForm::normalize($cfg['form'] ?? []);
	$title = trim((string)($node['title'] ?? '')) !== '' ? (string)$node['title'] : 'Form';
	if (!$post) {
	    if ($guest)
		$this->layout = 'form';
	    $this->render('open', [ 'title' => $title, 'inApp' => !$guest, 'form' => $form, 'url' => '/form/' . $token, 'submitLabel' => (string)($cfg['submitLabel'] ?? 'Send') ]);
	    return;
	}

	//the answers
	$data = is_array($req->data['answers'] ?? null) ? $req->data['answers'] : [];
	[ $answers, $errors ] = \util\SmartForm::answers($form, $data);
	if ($errors)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('Some fields need attention.'), 'errors' => $errors ], true, 422);

	$variable = \util\Validator::isIdentifier((string)($cfg['variable'] ?? '')) ? (string)$cfg['variable'] : 'form';
	$user = $guest ? null : [ 'id' => (string)\V::app()->user->_id, 'name' => (string)\V::app()->user->name, 'email' => (string)\V::app()->user->email ];
	$exe = \models\wf\WfExecution::startFor($live, 'form', [ 'form' => $token, 'user' => $user['id'] ?? null, 'received_at' => new \MongoDB\BSON\UTCDateTime(),
	    'vars' => [ $variable => $answers, $variable . '_user' => $user ] ]);
	$exe->log($node['wfid'], 'form sent' . ($user ? ' by ' . $user['name'] : ''));
	//queued for the daemon (saved)
	$exe->queue();

	$resp->sendJSON([ 'ok' => true, 'message' => (string)($cfg['message'] ?? 'Thank you, your answers were sent.') ]);
    }

    //refused with $status: a JSON answer to the form's post, else the error page
    private function fail($status, $message) {
	if (\V::app()->request->is('post'))
	    \V::app()->response->sendJSON([ 'ok' => false, 'error' => $message ], true, $status);
	\V::app()->error($status, $message);
    }
}
