<?php

/*
    CLD: 2026-12-29T12:00:00+02:00: the OAuth apps the account's credentials connect through (models\OAuthApp), at /oauthapps/<action>; the list is a tab of the account's settings
    (AccountController::settings, views/account/_oauthapps.php):
	edit       GET ?provider=: the dialog; POST: saves it
	remove     POST ?provider=
    Who may: the account's owners, without the MultiTenant plugin (with it the apps are in app.env: not found)
*/

namespace controllers;

use models\OAuthApp;

class OauthappsController extends \sys\SignedInController {

    //the longest value of a provider's own setting
    const MAX_SETTING = 200;

    private $providerId = '';
    private $provider = null;

    protected function _init() {
	parent::_init();

	if (!OAuthApp::ofAccount())
	    \V::app()->error(404, \V::t('Not found'));
	if (!\util\Services::ownerSignedIn())
	    \V::app()->error(403, \V::t('Unauthorized'));
	$this->providerId = (string)(\V::app()->request->query['provider'] ?? '');
	$this->provider = OAuthApp::providers()[$this->providerId] ?? null;
	if (!$this->provider)
	    \V::app()->error(404, \V::t('Not found'));
    }

    public function edit($req, $resp) {
	$aid = $this->account->_id;
	$app = OAuthApp::find($aid, $this->providerId) ?? \V::app()->om->create('OAuthApp', [ 'aid' => $aid, 'provider' => $this->providerId ]);
	$settings = (array)$app->settings;
	[ $connected ] = OAuthApp::connected($aid, $this->provider['types'], (string)$app->clientId);
	$errors = [];

	if ($req->is('post')) {
	    $data = array_map(fn($v) => is_string($v) ? trim($v) : '', is_array($req->data) ? $req->data : []);
	    foreach($this->provider['fields'] as $f)
		$settings[$f['key']] = mb_substr($data[$f['key']] ?? '', 0, self::MAX_SETTING);
	    $before = (string)$app->clientId;
	    $app->assign($data, true);
	    $app->settings = $settings;
	    //the secret kept is the other client's
	    if ($app->exists() && $before !== (string)$app->clientId && ($data['clientSecret'] ?? '') === '')
		$errors['clientSecret'] = \V::t('Enter the secret of this client ID');
	    if (!$errors && $app->validates() && $app->save()) {
		$this->addToast('success', \V::t('Saved'), \V::t('{:provider} app saved', [ 'provider' => $this->provider['label'] ]));
		$this->redirect('/account/settings', [ '__tab' => 'oauthapps' ]);
		return;
	    }
	    foreach((array)$app->errors() as $key => $messages)
		$errors[$key] ??= is_array($messages) ? (string)reset($messages) : (string)$messages;
	}
	$this->render('edit', [ 'provider' => $this->provider, 'providerId' => $this->providerId ] + compact('app', 'settings', 'connected', 'errors'));
    }

    public function remove($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$app = OAuthApp::find($this->account->_id, $this->providerId);
	if ($app) {
	    $app->delete();
	    $this->addToast('success', \V::t('Removed'), \V::t('{:provider} app removed', [ 'provider' => $this->provider['label'] ]));
	}
	$this->redirect('/account/settings', [ '__tab' => 'oauthapps' ]);
    }
}
