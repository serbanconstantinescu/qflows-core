<?php

/*
    the settings pages of the SAML sign-in, served at /Saml/saml/<action>, for who may change the account (Account::update, as AccountController::settings):
	settings   the account's SAML settings (plugins\Saml\models\SamlSettings; posted as JSON: `settings_json`, the form's app.smartform data), the service provider's details for the IdP,
		   the account's SSO users. Made (and saved, off) at the first visit: the SP's key pair and metadata exist before the IdP is set up
	import     POST, JSON: the IdP's metadata (`url`, read here, or the pasted `xml`) read: { ok, values (the form's IdP fields), lines }; nothing saved
	test       a sign-in at the IdP with the saved settings (on or off), whose result is shown instead of signing in (plugins\Saml\util\Auth::begin, SsoController::acs)
	renew      POST: a new SP key pair (the IdP must get the new metadata / certificate)
	unlink     POST ?id=<user>: the user is no longer an SSO user (signs in with a password of this application: "forgot password" sets one)
*/

namespace plugins\Saml\controllers;

use plugins\Saml\util\Auth;
use plugins\Saml\util\SamlException;
use plugins\Saml\util\Sp;

class SamlController extends \sys\SignedInController {

    //signed-in people who may change the account
    protected function _init() {
	parent::_init();

	if (!\V::app()->user->can('Account::update'))
	    \V::app()->error(403, \V::t('Unauthorized'));
    }

    //saved, or made now (off) with its key pair
    protected function settingsOfAccount() {
	$s = \V::app()->om->findOne('SamlSettings') ?: \V::app()->om->create('SamlSettings', [ 'aid' => $this->account->_id ]);
	if (empty($s->_id) || trim((string)$s->spCert) === '') {
	    $s->keys();
	    if (!$s->save())
		throw new \ErrorException('SAML: the settings were not saved: ' . json_encode($s->errors()));
	}
	return $s;
    }

    public function settings($req, $resp) {
	$settings = $this->settingsOfAccount();
	if ($req->is('post')) {
	    $data = json_decode((string)($req->data['settings_json'] ?? ''), true);
	    if (!is_array($data))
		\V::app()->error(400, \V::t('malformed request: settings_json'));
	    $settings->assign($data, true);
	    if ($settings->validates() && $settings->save()) {
		Auth::reset();
		$this->addToast('success', \V::t('OK'), \V::t('SAML single sign-on settings saved!'));
	    } else {
		$this->addToast('error', \V::t('Not saved'), \V::t('Check the settings marked in the form'));
	    }
	}

	//the account's SSO users
	$om = \V::app()->om;
	$links = [];
	foreach($om->find('SamlLink', [ 'aid' => $settings->aid ], [ 'sort' => [ 'subject' => 1 ] ]) as $l) {
	    $u = $om->findOne('User', [ '_id' => $l->user, 'aid' => $settings->aid ]);
	    if ($u)
		$links[] = [ 'link' => $l, 'user' => $u ];
	}
	$this->render('settings', compact('settings', 'links'));
    }

    public function import($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$url = trim((string)($req->data['url'] ?? ''));
	$xml = trim((string)($req->data['xml'] ?? ''));
	try {
	    if ($xml === '' && $url === '')
		throw new SamlException('give the metadata URL, or paste the metadata');
	    $values = Sp::idpMetadata($xml !== '' ? $xml : Sp::fetch($url));
	} catch (SamlException $e) {
	    $resp->sendJSON([ 'ok' => false, 'lines' => [ 'Not imported: ' . $e->getMessage() ] ]);
	}
	$formats = $values['nameIdFormats'];
	unset($values['nameIdFormats']);
	$lines = [ 'IdP: ' . $values['idpEntityId'], 'Sign-on URL: ' . $values['idpSsoUrl'], 'Certificates: ' . substr_count($values['idpCerts'], 'BEGIN CERTIFICATE') ];
	if ($formats)
	    $lines[] = 'NameID formats: ' . implode(', ', $formats);
	$lines[] = 'Filled in the form: check, then Save';
	\models\AuditLog::record('saml.import', null, 'IdP metadata read: ' . $values['idpEntityId']);
	$resp->sendJSON([ 'ok' => true, 'values' => $values, 'lines' => $lines ]);
    }

    public function test($req, $resp) {
	$s = $this->settingsOfAccount();
	foreach([ 'idpEntityId', 'idpSsoUrl', 'idpCerts' ] as $key) {
	    if (trim((string)$s->$key) === '')
		\V::app()->error(400, \V::t('Save the identity provider\'s settings first (entity ID, sign-on URL, certificates)'));
	}
	\models\AuditLog::record('saml.test', $s, 'sign-in test started');
	Auth::begin($s, \V::app()->user->_id);
    }

    public function renew($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$s = $this->settingsOfAccount();
	$s->keys(true);
	if (!$s->save())
	    throw new \ErrorException('SAML: the settings were not saved: ' . json_encode($s->errors()));
	\models\AuditLog::record('saml.renew', $s, 'new service provider certificate');
	$this->addToast('success', \V::t('OK'), \V::t('New certificate: give the IdP the new metadata (or certificate)'));
	$this->redirect('/Saml/saml/settings');
    }

    public function unlink($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$oid = $this->getOidOrError();
	$user = \V::app()->om->findOne('User', [ '_id' => $oid ]);
	if (empty($user))
	    \V::app()->error(404, \V::t('Not found'));
	foreach(\V::app()->om->find('SamlLink', [ 'user' => $user->_id ]) as $l)
	    $l->delete();
	\models\AuditLog::record('saml.unlink', $user, 'no longer an SSO user');
	$this->addToast('success', \V::t('OK'), \V::t('{:user} is no longer an SSO user: "Forgot username or password?" sets a password', [ 'user' => \V::app()->html->escape((string)$user) ]));
	$this->redirect('/Saml/saml/settings');
    }
}
