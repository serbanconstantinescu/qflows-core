<?php

namespace sys;

// Implements a basic controller functionallity.
class BaseController extends \sys\BaseObject {
    public $layout = null;

    public $events = [];

    //the events (e.g. toasts) of a full-page redirect, kept in the session for the next page (redirect / render)
    const FLASH_EVENTS = 'flash.events';

    protected function _init() {
	parent::_init();

	if (\V::app()->config('app.mode') == 'web')
    	    \V::app()->hooks->addHook('on:before-action', $this->validateRequest(...));
    }

    protected function validateRequest() {
	if (empty(\V::app()->csrf) || \V::app()->request->is('get'))
	    return;

	//if ajax or pjax get CSRF token from server header instead of post
	if (\V::app()->request->is('ajax') || \V::app()->request->is('pjax')) {
	    $csrf_token = \V::app()->request->headers['x-csrf-token'] ?? null;
	} else {
	    $csrf_token = \V::app()->request->data[\V::app()->csrf->getKey()] ?? null;
	}
	\V::app()->request->removeDataParam(\V::app()->csrf->getKey());

	//constant-time, type-strict comparison in CSRF::validate
	if (!\V::app()->csrf->validate($csrf_token))
	    \V::app()->error(401, \V::t('Unable to validate your request'));
    }

    public function run() {
	echo "function run should be implemented\n";
    }

    //--------------------------------------------------
    protected function addToast($type, $title, $body) {
	$this->events[] = [ 'type' => 'toast::add', 'data' => [ 'type' => $type, 'title' => $title, 'body' => $body ] ];
    }

    protected function addEvent($type, $data = []) {
	$this->events[] = [ 'type' => $type, 'data' => $data ?? [] ];
	//CLD: 2026-11-28T10:00:00Z: what changes this sidebar (workflows, projects, members) changes the others of the account too: their open pages told (app.live: sidebar::changed)
	if ($type === 'sidebar::refresh' && !empty(\V::app()->var('rt.account')->_id))
	    \util\Daemon::push('sidebar::changed', [ 'aid' => \V::app()->var('rt.account')->_id ]);
    }

    //send events and stop
    protected function sendEvents() {
	\V::app()->response->sendJSON(['meta' => $this->events]);
    }

    //render a template
    protected function render($template, $data = []) {
    	//should append controllerid in front of view
    	if(!empty($template) && $template[0] != '/')
    	    $template = $this->id . '/' . $template;

	if ($this->layout === null && \V::app()->request->is('pjax'))
	    $this->layout = 'pjax';
	
	if ($this->layout === null && \V::app()->request->is('ajax'))
	    $this->layout = 'ajax';

	//CLD: 2026-11-28T18:00:00+02:00: a page of its own layout (bare: the sign-in, 2FA, password reset pages; form) asked by pjax (a link, or X-Pjax-Redirect to the sign-in
	//page when the session ended) cannot be shown in the app's page: X-Pjax-Location, app.pjax loads it as a full page. GET only (a POST is not asked again)
	if (\V::app()->request->is('pjax') && \V::app()->request->is('get') && !in_array($this->layout, [ 'pjax', 'ajax', false ], true)) {
	    \V::app()->response->addHeader('X-Pjax-Location', \V::app()->request->requestUri);
	    \V::app()->response->write('', true);
	    \V::app()->end();
	}

	//the events kept by a full-page redirect (redirect()), before this request's own; only on a page that shows them (pjax, or a full page; not
	//an ajax fragment)
	$shows = \V::app()->request->is('pjax') || !\V::app()->request->is('ajax');
	$flash = $shows && \V::app()->session->hasState(self::FLASH_EVENTS) ? \V::app()->session->getState(self::FLASH_EVENTS) : null;
	if (is_array($flash)) {
	    \V::app()->session->setState(self::FLASH_EVENTS, null);
	    $this->events = array_merge($flash, $this->events);
	}

	//render the template
	\V::app()->view->meta = $this->events;
	//a full page has no meta (pjax only): its events are dispatched by a page script, after app.js has set up app.events (toasts, ...)
	if ($this->events && !\V::app()->request->is('pjax') && !\V::app()->request->is('ajax'))
	    \V::app()->cs->addPageScript('if (window.app && app.events) ' . \util\JSON::encode($this->events) . '.forEach((e) => app.events.dispatch(e));');
	return \V::app()->view->render($template, $data, $this->layout);
    }

    // Performs redirect
    protected function redirect($route, $params = []) {
	$url = \V::app()->createUrl($route, $params);

	//if request is pjax, render the `pjax` layout with redirect event in meta
	if (\V::app()->request->is('pjax')) {
	    $this->addEvent('pjax::redirect', [ 'url' => $url ]);

	    //render with no view(template)
	    $this->render(false, [ 'content' => 'OK' ]);
	    \V::app()->end();
	}

	//a full-page redirect: the events (e.g. toasts) are kept for the next page
	if ($this->events)
	    \V::app()->session->setState(self::FLASH_EVENTS, array_merge((array)\V::app()->session->getState(self::FLASH_EVENTS), $this->events));
	return \V::app()->response->redirect($url);
    }

    //---------------------------------------------------------
    //CLD: 2026-12-04T10:00:00Z: the user's current project (crtProject, of the request's account), else 404: the controllers working in it call this in _init
    //(after the sign-in redirect), so their actions use $this->project without checking it
    protected function currentProjectOrError() {
	$crt = \V::app()->user->crtProject ?? null;
	$project = empty($crt) ? null : \V::app()->om->findOne('Project', [ '_id' => $crt, 'aid' => \V::app()->config('rt.account')->_id ?? null ]);
	if (empty($project))
	    \V::app()->error(404, \V::t('No current project'));
	return $project;
    }

    protected function getOidOrError($key = 'id') {
	$id = \V::app()->request->query[$key] ?? '';

	if (empty($id))
	    \V::app()->error(400, "malformed request: $key missing");
	if (!\util\Validator::rule('oid', $id))
	    \V::app()->error(400, "malformed request: $key not oid");

	return $id;
    }

    protected function getAlphanumericParam($key, $default = null) {
	$value = \V::app()->request->query[$key] ?? $default;
	if (!empty($value) && !\util\Validator::rule('alphanumeric', $value))
	    \V::app()->error(400, \V::t('malformed request: not alphanumeric'));

	return (string)$value;
    }

    protected function getOidParam($key, $default = null) {
	$value = \V::app()->request->query[$key] ?? $default;
	if (!empty($value) && !\util\Validator::rule('oid', $value))
	    \V::app()->error(400, \V::t('malformed request: not oid'));

	return (string)$value;
    }
}
