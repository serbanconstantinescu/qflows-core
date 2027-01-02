<?php

namespace controllers;

class CredentialController extends \sys\SignedInController {

    use DataTrait;

    //session key of a pending OAuth consent; the consent must come back within this many seconds
    const OAUTH_STATE = 'credential_oauth';
    const OAUTH_TTL = 600;

    public $project = null;
    //CLD: 2026-11-19T12:00:00+02:00: the OAuth consent was started from a popup (Connect of app.credentialDialog): back() answers the opener and closes it
    private $popup = false;
    //CLD: 2026-12-27T17:00:00+02:00: and of a new credential: the opener's word, sent back with the answer (it has no id to know it by)
    private $nonce = '';

    protected function _init() {
	parent::_init();

	$this->project = $this->currentProjectOrError();
    }

    //credential `id` of the current account and project, if the user has $permName
    private function findOrError($permName) {
	$oid = $this->getOidOrError();
	$cred = \V::app()->om->findOne('Credential', [
	    '_id' => $oid,
	    'project' => $this->project->_id,
	]);
	if (empty($cred))
	    \V::app()->error(404, \V::t('Not found'));
	if (!\V::app()->user->can($permName, [ 'object' => $cred ]))
	    \V::app()->error(403, \V::t('Unauthorized'));
	return $cred;
    }

    //a credential of a feature the account's tier does not have (util\Tiers): not changed, tested nor connected (it may be deleted)
    private function requireFeatureOf($cred) {
	if (!\util\Tiers::allows($this->account, $cred->getObjectName()))
	    \V::app()->error(403, \util\Tiers::featureMessage($this->account, \V::app()->om->registry[$cred->getObjectName()]['feature']));
    }

    public function list($req, $resp) {
	if (!\V::app()->user->can('Credential::list'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	//?shared=1: the credentials other projects share with this one: name, type, project (the page's second list)
	if (!empty($req->query['data']) && !empty($req->query['shared'])) {
	    $data = array_map(fn($c) => [ '_id' => (string)$c->_id, 'name' => (string)$c->name, 'type' => (string)$c::$label, 'project' => (string)\V::app()->om->findById('Project', $c->project) ], $this->sharedHere());
	    $resp->sendJSON([ 'nRecords' => count($data), 'data' => $data ]);
	}

	if (!empty($req->query['data'])) {
	    //CLD: 2026-12-27T20:36:04+02:00: one still on an app of its own (CredentialOAuth2::usesOldApp) says to connect it again, unless its last error is shown
	    $response = $this->__data('Credential', [ 'project' => $this->project->_id ], [], fn($c) => $c::isOAuth() && $c->usesOldApp() && $c->status !== 'error'
		? [ 'status_message' => \V::t('Connect again: it still uses an app of its own, not this installation\'s') ] : []);
	    $resp->sendJSON($response);
	}

	$sharedCount = count($this->sharedHere());
	$canShare = !$this->project->personal && \V::app()->user->can('Credential::share');
	$this->render('list', compact('sharedCount', 'canShare'));
    }

    //the credentials other projects share with the current one, by name
    private function sharedHere() {
	return iterator_to_array(\V::app()->om->find('Credential', [ 'shares.project' => $this->project->_id ], [ 'sort' => [ 'name' => 1 ] ]), false);
    }

    //a new credential of $type in the project, when the user may create one, else an error page
    private function newOrError($type) {
	if (!\V::app()->om->isDefined($type))
	    \V::app()->error(400, \V::t('Unknown credential type'));
	//a type of a feature the account's tier does not have (util\Tiers)
	if (!\util\Tiers::allows($this->account, $type))
	    \V::app()->error(403, \util\Tiers::featureMessage($this->account, \V::app()->om->registry[$type]['feature']));
	//a type this PHP cannot use (Credential::available(): e.g. a database type without its PDO driver)
	$class = \V::app()->om->getObjectClass($type);
	if (!$class::available())
	    \V::app()->error(409, $class::isOAuth() ? \V::t('This installation does not offer this credential type') : \V::t('This credential type is not available: the server lacks the PHP extension it needs'));

	$cred = \V::app()->om->create($type, [ 'aid' => $this->account->_id, 'project' => $this->project->_id ]);
	if (!\V::app()->user->can('Credential::create', [ 'object' => $cred ]))
	    \V::app()->error(403, \V::t('Unauthorized'));
	return $cred;
    }

    public function create($req, $resp) {
	$cred = $this->newOrError((string)($req->query['type'] ?? ''));

	//CLD: 2026-11-19T12:00:00+02:00: ?inline=1: created from a step's dialog (app.credentialDialog), answered { id, label, oauth, testable } (the step's new choice)
	$inline = !empty($req->query['inline']);
	//CLD: 2026-12-27T20:36:04+02:00: a type that signs in through the installation's app: only Connect, or what is not set yet
	if ($cred::isOAuth() && $cred::$oauthApp) {
	    $this->render('connect', compact('cred', 'inline'));
	    return;
	}
	if ($req->is('post') && $this->saveForm($cred, $req->data)) {
	    if ($inline)
		$resp->sendJSON([ 'id' => (string)$cred->_id, 'label' => $cred->choiceLabel($this->project->_id), 'oauth' => $cred::isOAuth(), 'testable' => (bool)$cred::$testable ]);
	    $this->addToast('success', \V::t('OK'), $cred::isOAuth() ? \V::t('Credential created: use Connect to sign in at the provider') : \V::t('Credential created'));
	    $this->addEvent('object::created', [ 'object' => 'Credential', 'oid' => (string)$cred->_id ]);
	    $this->sendEvents();
	}

	$this->render('form', compact('cred', 'inline'));
    }

    public function update($req, $resp) {
	$cred = $this->findOrError('Credential::update');
	$this->requireFeatureOf($cred);
	//a stored variant that is no longer registered loads as a plain Credential
	if (\V::app()->om->isVariant($cred->getObjectName()) !== 'Credential')
	    \V::app()->error(409, \V::t('The type of this credential is not available (plugin disabled?)'));

	if ($req->is('post') && $this->saveForm($cred, $req->data)) {
	    $this->addToast('success', \V::t('OK'), \V::t('Credential saved'));
	    $this->addEvent('object::updated', [ 'object' => 'Credential', 'oid' => (string)$cred->_id ]);
	    $this->sendEvents();
	}

	$this->render('form', compact('cred'));
    }

    //name + the variant's values; the variant never changes; false when invalid
    //the credential is the form model: its form fields are assigned (with the field permissions) and validated together
    private function saveForm($cred, $data) {
	$data = is_array($data) ? $data : [];
	$before = $cred::isOAuth() ? (string)$cred->clientId : null;

	$cred->assign($data, true);
	if (!$cred->validates())
	    return false;

	//another OAuth app: the tokens of the old one do not apply
	if ($cred::isOAuth() && $cred->exists() && $before !== (string)$cred->clientId) {
	    $cred->disconnect();
	    $cred->email = '';
	    $cred->status = 'new';
	    $cred->status_message = 'the app changed: use Connect again';
	}

	$cred->save();
	return true;
    }

    public function delete($req, $resp) {
	$cred = $this->findOrError('Credential::delete');

	if ($req->is('post')) {
	    //not while it is shared: ending each share (the Share dialog) shows which workflows of the other project use it
	    if (!empty((array)$cred->shares)) {
		$this->addToast('error', \V::t('Not deleted'), \V::t('This credential is shared with other projects: stop sharing it first'));
		$this->sendEvents();
	    }
	    $cred->delete();
	    $this->addToast('success', \V::t('OK'), \V::t('Credential deleted'));
	    $this->addEvent('object::deleted', [ 'object' => 'Credential', 'oid' => null ]);
	    $this->sendEvents();
	}
    }

    //the variant's connection test; the result is kept on the credential
    public function test($req, $resp) {
	$cred = $this->findOrError('Credential::update');
	$this->requireFeatureOf($cred);
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));

	//CLD: 2026-11-19T12:00:00+02:00: ?inline=1 (app.credentialDialog: Create and test): answered { ok, message }, no toast
	$inline = !empty($req->query['inline']);
	try {
	    if (!$cred::$testable)
		throw new \Exception('this credential type has no connection test');
	    $message = $cred->test();
	    $cred->setStatus('ok', $message);
	    \models\AuditLog::record('credential.test', $cred, 'passed: ' . $message);
	    if ($inline)
		$resp->sendJSON([ 'ok' => true, 'message' => (string)$message ]);
	    $this->addToast('success', \V::t('Test passed'), \V::app()->html->escape($message));
	} catch (\Exception $e) {
	    if ($cred::$testable)
		$cred->setStatus('error', $e->getMessage());
	    \models\AuditLog::record('credential.test', $cred, 'failed: ' . $e->getMessage());
	    if ($inline)
		$resp->sendJSON([ 'ok' => false, 'message' => $e->getMessage() ]);
	    $this->addToast('danger', \V::t('Test failed'), \V::app()->html->escape($e->getMessage()));
	}
	$this->addEvent('object::updated', [ 'object' => 'Credential', 'oid' => (string)$cred->_id ]);
	$this->sendEvents();
    }

    //OAuth: go to the provider's consent page
    //CLD: 2026-11-19T12:00:00+02:00: ?popup=1: opened in a popup by app.credentialDialog; the callback answers the opener (back()) instead of going to the list
    //CLD: 2026-12-27T17:00:00+02:00: ?type=: a new credential with the installation's app, made by oauth_callback once signed in (&nonce=: with a popup)
    public function connect($req, $resp) {
	$this->popup = !empty($req->query['popup']);
	$type = (string)($req->query['type'] ?? '');
	if ($type !== '') {
	    $nonce = (string)($req->query['nonce'] ?? '');
	    $this->nonce = preg_match('/^[A-Za-z0-9-]{1,64}$/', $nonce) ? $nonce : '';
	    $cred = $this->newOrError($type);
	    if (!$cred::isOAuth() || !$cred::installationApp($this->account->_id))
		$this->back('danger', \V::t('Not connected'), \V::t('This installation has no app for this type'));
	} else {
	    $cred = $this->findOrError('Credential::update');
	    $this->requireFeatureOf($cred);
	    if (!$cred::isOAuth())
		$this->back('danger', \V::t('Not connected'), \V::t('This credential does not sign in at a provider'));
	}

	$state = bin2hex(random_bytes(16));
	$verifier = \util\OAuth2::newVerifier();
	try {
	    $url = $cred->authUrl($state, $verifier);
	} catch (\Exception $e) {
	    $this->back('danger', \V::t('Not connected'), $e->getMessage());
	}
	\V::app()->session->setState(self::OAUTH_STATE, [
	    'state' => $state,
	    'verifier' => $verifier,
	    'credential' => $type === '' ? (string)$cred->_id : '',
	    'type' => $type,
	    'project' => (string)$this->project->_id,
	    'nonce' => $this->nonce,
	    'popup' => $this->popup,
	    'expires' => time() + self::OAUTH_TTL,
	]);

	$resp->redirect($url);
    }

    //OAuth: the provider sends the user back here with ?code&state (or ?error)
    public function oauth_callback($req, $resp) {
	$pending = \V::app()->session->getState(self::OAUTH_STATE);
	\V::app()->session->setState(self::OAUTH_STATE, null);
	$this->popup = is_array($pending) && !empty($pending['popup']);
	$this->nonce = (string)($pending['nonce'] ?? '');

	$state = (string)($req->query['state'] ?? '');
	if (!is_array($pending) || $state === '' || !hash_equals((string)$pending['state'], $state) || $pending['expires'] < time()) {
	    $this->back('danger', \V::t('Not connected'), \V::t('The sign-in expired or did not start here; use Connect again'));
	}

	$type = (string)($pending['type'] ?? '');
	if ($type !== '') {
	    //the credential goes in the project it was started in
	    if ((string)$pending['project'] !== (string)$this->project->_id)
		$this->back('danger', \V::t('Not connected'), \V::t('The current project has changed since: use Connect again'));
	    $cred = $this->newOrError($type);
	} else {
	    $cred = \V::app()->om->findOne('Credential', [
		'_id' => \V::app()->om->to_oid($pending['credential']),
		'project' => $this->project->_id,
	    ]);
	    if (empty($cred) || !$cred::isOAuth() || !\V::app()->user->can('Credential::update', [ 'object' => $cred ]))
		$this->back('danger', \V::t('Not connected'), \V::t('Credential not found'));
	}

	if (!empty($req->query['error'])) {
	    $this->back('danger', \V::t('Not connected'), \V::t('The provider refused: {:error}', [ 'error' => mb_substr((string)($req->query['error_description'] ?? $req->query['error']), 0, 300) ]));
	}

	try {
	    $cred->exchangeCode((string)($req->query['code'] ?? ''), $pending['verifier']);
	    if ($type !== '')
		$cred = $this->connectedCredential($cred);
	    $cred->status = 'new';
	    $cred->status_message = 'signed in, not tested yet';
	    if (!$cred->save())
		throw new \Exception('the credential was not saved: ' . \util\JSON::encode($cred->errors()));
	} catch (\Exception $e) {
	    $cred->setStatus('error', $e->getMessage());
	    $this->back('danger', \V::t('Not connected'), \V::t('Sign-in failed: {:error}', [ 'error' => $e->getMessage() ]));
	}
	$this->back('success', \V::t('Connected'), \V::t('Connected {:name}', [ 'name' => $cred->email ?: $cred->name ]), $cred);
    }

    //the new credential $cred, signed in: the project's one of the same type and account when there is one (its tokens replaced: the steps that use it go on), else itself,
    //named after its type and account
    private function connectedCredential($cred) {
	$om = \V::app()->om;
	$inProject = [ 'aid' => $this->account->_id, 'project' => $this->project->_id ];
	$email = (string)$cred->email;
	$same = $email === '' ? null : $om->findOne('Credential', $inProject + [ '__variant' => $cred->getObjectName(), 'email' => $email ]);
	if ($same && \V::app()->user->can('Credential::update', [ 'object' => $same ])) {
	    $same->takeTokens($cred);
	    return $same;
	}
	$base = preg_replace('/ \([^)]*\)$/', '', $cred::$label) . ($email !== '' ? ", {$email}" : '');
	$name = $base;
	for ($i = 2; $om->findOne('Credential', $inProject + [ 'name' => $name ]); $i++)
	    $name = "{$base} ({$i})";
	$cred->name = $name;
	return $cred;
    }

    //back to the list with a toast
    //a toast (addToast, kept across the redirect by BaseController::redirect) and redirect()
    //CLD: 2026-11-19T12:00:00+02:00: from a popup (Connect of app.credentialDialog): a page that sends the opener { ok, message, id, label } (the connected
    //credential's new label) and closes
    private function back($type, $title, $message, $cred = null) {
	if ($this->popup) {
	    $result = [ 'ok' => $type === 'success', 'message' => $message, 'nonce' => $this->nonce ]
		+ ($cred ? [ 'id' => (string)$cred->_id, 'label' => $cred->choiceLabel($this->project->_id) ] : []);
	    $this->layout = 'bare';
	    $this->render('oauth_popup', compact('result'));
	    \V::app()->end();
	}
	$this->addToast($type, $title, \V::app()->html->escape($message));
	$this->redirect('/credential/list');
    }
}
