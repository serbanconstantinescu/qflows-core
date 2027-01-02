<?php

/*
    CLD: 2026-12-05T18:00:00+02:00: the controllers of a signed-in browser (the app's pages; APIController: the callers without a session). A guest is sent to the
    sign-in page (an ajax request: 401 with X-Login, app.session says the session has ended: sys\http\Response::redirect); $account is the request's account (rt.account,
    set at sign-in by Boot), 403 without one. The controllers working in the current project set $project in their _init ($this->currentProjectOrError())
*/

namespace sys;

class SignedInController extends BaseController {
    //the request's account
    protected $account = null;
    //the current project, for the controllers that set it
    protected $project = null;

    protected function _init() {
	parent::_init();

	if (\V::app()->user->isGuest)
	    \V::app()->response->redirect(\V::app()->user->getLoginUrl());
	$this->account = \V::app()->config('rt.account');
	if (empty($this->account->_id))
	    \V::app()->error(403, \V::t('No account'));
    }
}
