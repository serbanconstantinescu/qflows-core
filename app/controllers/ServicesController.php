<?php

/*
    the installation's services, at /services/<action>:
	index      their status and health (util\Services::services, status)
	control    POST id, verb: start / stop / restart one (util\Services::control); in the audit log
    without the MultiTenant plugin the services are a tab of the account's settings (AccountController::settings, views/account/_services.php): index goes there,
    control returns there (util\Services::pageUrl)
    Who may: with the MultiTenant plugin, its super-admins with 2FA (plugins\MultiTenant\Plugin::require, as before); without it, the account's owners (util\Services::ownerSignedIn)
*/

namespace controllers;

use util\Services;

class ServicesController extends \sys\SignedInController {

    protected function _init() {
	parent::_init();

	//the administration's own check (util\Services::admin, hook services:admin)
	if (($admin = Services::admin()) !== null)
	    ($admin['require'])();
	elseif (!Services::ownerSignedIn())
	    \V::app()->error(403, \V::t('Unauthorized'));
    }

    public function index($req, $resp) {
	//without the MultiTenant plugin: the account settings' tab
	if (!Services::adminPlugin()) {
	    \V::app()->response->redirect(Services::pageUrl());
	    return;
	}
	$services = Services::withStatus();
	$this->render('index', compact('services'));
    }

    public function control($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$id = (string)($req->data['id'] ?? '');
	$verb = (string)($req->data['verb'] ?? '');
	$s = Services::services()[$id] ?? null;
	if (!$s)
	    \V::app()->error(404, \V::t('Not found'));
	[ $ok, $message ] = Services::control($s, $verb);
	$who = Services::adminPlugin() ? 'super-admin' : 'owner';
	\V::app()->log->info("Services: {$verb} {$id} by {$who} " . \V::app()->user->name . ': ' . ($ok ? 'ok' : $message));
	\models\AuditLog::record('service_' . $verb, null, "{$who}: {$verb} {$s['label']} (" . ($ok ? 'done' : 'failed: ' . mb_substr($message, 0, 200)) . ')');
	$this->addToast($ok ? 'success' : 'error', $ok ? \V::t('Done') : \V::t('Failed'), $message);
	//back where the services are (the account settings' tab without the MultiTenant plugin)
	\V::app()->response->redirect(Services::pageUrl());
    }
}
