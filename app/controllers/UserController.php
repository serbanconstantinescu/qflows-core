<?php

namespace controllers;

class UserController extends \sys\SignedInController {
    use DataTrait;

    public function list($req, $resp) {
	if (!\V::app()->user->can('User::list'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	if (!empty($req->query['data'])) {
	    $response = $this->__data('User');
	    $resp->sendJSON($response);
	}

	$this->render('list');
    }

    public function profile($req, $resp) {
	$user = \V::app()->om->findById('User', \V::app()->user->_id);
	if (empty($user))
	    \V::app()->error(404, \V::t('Not found'));

	if ($req->is('post') && !\V::app()->user->can('User::update', [ 'object' => $user ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	if ($req->is('post')) {
	    //the role is a form field (create) the user may update on itself (User::update scope own): left out here, explicitly
	    $data = is_array($req->data) ? $req->data : [];
	    unset($data['role']);
	    $user->assign($data, true);

	    if ($user->validates()) {
		$user->save();
		//CLD: 2026-12-20T14:00:00+02:00: a changed language applies to this page already (empty: the account's)
		\V::app()->translate->use((string)$user->language ?: (string)\V::app()->config('rt.account')->language);
		$this->addToast('success', \V::t('OK'), \V::t('User saved!'));
	    } else {
		$this->addToast('error', \V::t('ERROR'), \V::t('Error on save!'));
	    }
	}

	$this->render('profile', compact('user'));
    }

    //edit a user of the account: name, email, role, state, for who may update users (User::update on it);
    //one's own user is the profile (no role / state change on oneself); the account keeps an active Owner (checked on the role and the state); a disabled user's sessions end.
    //A modal (as create), back to the list
    public function update($req, $resp) {
	$user = $this->accountUser();
	if ((string)$user->_id === (string)\V::app()->user->_id)
	    return $this->redirect('/user/profile');

	if ($req->is('post')) {
	    $before = [ 'role' => (string)$user->role, 'state' => (string)$user->state ];
	    $data = is_array($req->data) ? array_intersect_key($req->data, array_flip([ 'firstname', 'lastname', 'email', 'role', 'state' ])) : [];
	    $user->assign($data, true);
	    //the state is not a form field (the profile and create forms have none): set here, with its update permission, one of its choices
	    if (isset($data['state']) && $user->schema['state']->checkAccess(\V::app()->user->_id, 'update') && isset($user->schema['state']->choices[(string)$data['state']]))
		$user->state = (string)$data['state'];

	    if (!empty($user->role) && empty(\V::app()->om->findOne('Role', [ '_id' => $user->role ])))
		\V::app()->error(400, \V::t('malformed request: unknown role'));

	    $valid = $user->validates();
	    //the last active Owner keeps the role and stays active
	    if ($valid && $this->isActiveOwner($before['role'], $before['state']) && !$this->isActiveOwner((string)$user->role, (string)$user->state)
		&& $this->activeOwners($user->_id) === 0) {
		$user->errors('role', 'The account needs an active Owner: give another user the Owner role first');
		$valid = false;
	    }
	    if ($valid && !$this->canGiveRole($user)) {
		$user->errors('role', \V::t('Only an Owner can give the Owner role'));
		$valid = false;
	    }

	    if ($valid) {
		$user->save();
		if ($before['state'] === 'active' && $user->state !== 'active')
		    \V::app()->session->endFor($user->_id);
		$this->addToast('success', \V::t('OK'), \V::t('User saved!'));
		return $this->redirect('/user/list');
	    }
	}

	//CLD: 2026-12-13T12:00:00+02:00: a user who signs in with a password here gets a sign-in link by email, or, when the installation sends no email, a temporary
	//password (set_password) from who may change other users' passwords
	$local = $user->state === 'active' && \sys\Identity::passwordSource($user) === null;
	$mail = \util\EmailSend::installationServer() !== null;
	$this->render('update', [ 'user' => $user, 'canSendLink' => $local && $mail,
	    'canSetPassword' => $local && !$mail && \V::app()->user->can('User::change-password', [ 'object' => $user ]) ]);
    }

    //CLD: 2026-12-13T12:00:00+02:00: a temporary password for a user of the account (User::setTemporaryPassword), when the installation sends no email; POST,
    //User::update and User::change-password (scope global: not one's own) on it, a user who signs in with a password here. Shown once (the password dialog); the user's
    //other sessions end, a new password is chosen at the next sign-in
    public function set_password($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$user = $this->accountUser();
	if ((string)$user->_id === (string)\V::app()->user->_id || !\V::app()->user->can('User::change-password', [ 'object' => $user ]))
	    \V::app()->error(403, \V::t('Unauthorized'));
	if (\util\EmailSend::installationServer() !== null) {
	    $this->addToast('error', \V::t('Not set'), \V::t('This installation sends email: send the user a sign-in link instead'));
	    return $this->redirect('/user/list');
	}
	if ($user->state !== 'active' || \sys\Identity::passwordSource($user) !== null) {
	    $this->addToast('error', \V::t('Not set'), \V::t('This user does not sign in with a password here, or is not active'));
	    return $this->redirect('/user/list');
	}
	$password = $user->setTemporaryPassword();
	if ($password === false)
	    throw new \ErrorException('set_password: the password was not saved: ' . json_encode($user->errors()));
	\V::app()->session->endFor($user->_id);
	\models\AuditLog::record('user.password.set', $user, 'a temporary password, to be changed at the next sign-in; the user\'s sessions ended, their MCP server tokens revoked');
	$this->render('password', [ 'user' => $user, 'password' => $password, 'created' => false ]);
    }

    //email a user of the account a link to choose a password (the welcome email again: e.g. its link expired); POST, User::update on it
    public function send_link($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$user = $this->accountUser();
	//CLD: 2026-12-13T12:00:00+02:00: not when the installation sends no email (set_password then)
	if (\util\EmailSend::installationServer() === null)
	    $this->addToast('error', \V::t('Not sent'), \V::t('This installation sends no email: set a temporary password instead'));
	elseif (self::sendPasswordLink($user, \V::app()->user))
	    $this->addToast('success', \V::t('Sent'), \V::t('An email with a link to choose a password was sent to {:email}', [ 'email' => $user->email ]));
	else
	    $this->addToast('error', \V::t('Not sent'), \V::t('This user does not sign in with a password here, or is not active'));
	return $this->redirect('/user/list');
    }

    //a link to choose a password, emailed to $user (a new user's first one, or again on request): data\SysEmails `user_welcome`, by $by (who
    //created the user); false when the user has no password here (e.g. LDAP / SSO) or is not active
    protected static function sendPasswordLink(\models\User $user, $by = null) {
	if ($user->state !== 'active' || \sys\Identity::passwordSource($user) !== null)
	    return false;
	$token = $user->startPasswordReset(\V::app()->request->userIP ?? null, \data\Constants::WELCOME_VALID);
	$account = \V::app()->om->findById('Account', (string)$user->aid);
	//CLD: 2026-12-21T12:00:00+02:00: in the new user's language (User::language: the account's until they choose one)
	$lang = $user->language($account);
	\util\EmailSend::system('user_welcome', (string)$user->email, [
	    'inviter' => trim((string)($by->firstname ?? '') . ' ' . (string)($by->lastname ?? '')) ?: \V::app()->translate->with($lang, fn() => \V::t('An administrator')),
	    'account' => (string)($account->name ?? '') ?: (string)($account->hostname ?? ''),
	    'email' => (string)$user->email,
	    'days' => intdiv(\data\Constants::WELCOME_VALID, 86400),
	    'link' => \V::app()->createAbsoluteUrl('/site/reset', [ 't' => $token ]),
	], $lang);
	return true;
    }

    //the user ?id of the current account, if the current user may update it (404 / 403 otherwise)
    protected function accountUser() {
	$id = $this->getOidOrError('id');
	$user = \V::app()->om->findOne('User', [ '_id' => new \MongoDB\BSON\ObjectId($id) ]);
	if (empty($user))
	    \V::app()->error(404, \V::t('Not found'));
	if (!\V::app()->user->can('User::update', [ 'object' => $user ]))
	    \V::app()->error(403, \V::t('Unauthorized'));
	//CLD: 2027-01-02T14:00:00+02:00: an Owner is changed by Owners only (Account::manage): another email and a sign-in link, or a temporary password, would give their account away
	if (!$this->canGiveRole($user))
	    \V::app()->error(403, \V::t('Only an Owner can change an Owner'));
	return $user;
    }

    //whether role id $roleId is the account's Owner role and $state is active
    protected function isActiveOwner($roleId, $state) {
	if ($state !== 'active' || $roleId === '')
	    return false;
	$role = \V::app()->om->findById('Role', $roleId);
	return ($role->iname ?? null) === 'owner';
    }

    //CLD: 2027-01-02T13:00:00+02:00: whether the signed-in user may give $user the role it has now, or change a user who has it: the built-in Owner role only for an Owner (Account::manage)
    protected function canGiveRole($user) {
	return (\V::app()->om->findById('Role', (string)$user->role)->iname ?? null) !== 'owner' || \V::app()->user->can('Account::manage');
    }

    //the account's active users with the Owner role, other than $exceptId
    protected function activeOwners($exceptId) {
	$owner = \V::app()->om->findOne('Role', [ 'iname' => 'owner' ]);
	if (empty($owner))
	    return 0;
	return (int)\V::app()->om->count('User', [ 'role' => $owner->_id, 'state' => 'active', '_id' => [ '$ne' => $exceptId ] ]);
    }

    public function create($req, $resp) {
	if (!\V::app()->user->can('User::create'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	$user = \V::app()->om->create('User', [ 'aid' => $this->account->_id ]);

	if ($req->is('post')) {
	    $user->assign($req->data, true);

	    //the role must belong to this account; roles are looked up by id only when checking permissions
	    if (!empty($user->role) && empty(\V::app()->om->findOne('Role', [ '_id' => $user->role ])))
		\V::app()->error(400, \V::t('malformed request: unknown role'));

	    $valid = $user->validates();
	    if ($valid && !$this->canGiveRole($user)) {
		$user->errors('role', \V::t('Only an Owner can give the Owner role'));
		$valid = false;
	    }

	    if ($valid) {
		$user->save();
		//CLD: 2026-12-13T12:00:00+02:00: the new user gets a link to choose a password; when the installation sends no email, a temporary password shown
		//once to its creator, if they may change other users' passwords (User::change-password, scope global), else none yet (one is set later from Edit)
		$local = $user->state === 'active' && \sys\Identity::passwordSource($user) === null;
		if (!$local)
		    $this->addToast('success', \V::t('OK'), \V::t('User saved!'));
		elseif (\util\EmailSend::installationServer() !== null) {
		    self::sendPasswordLink($user, \V::app()->user);
		    $this->addToast('success', \V::t('OK'), \V::t('User created. An email with a link to choose a password was sent to {:email}', [ 'email' => $user->email ]));
		} elseif (\V::app()->user->can('User::change-password', [ 'object' => $user ])) {
		    $password = $user->setTemporaryPassword();
		    if ($password === false)
			throw new \ErrorException('create: the password was not saved: ' . json_encode($user->errors()));
		    \models\AuditLog::record('user.password.set', $user, 'a temporary password, to be changed at the first sign-in');
		    return $this->render('password', [ 'user' => $user, 'password' => $password, 'created' => true ]);
		} else
		    $this->addToast('warning', \V::t('No password yet'), \V::t('User created. This installation sends no email: someone who may change users\' passwords sets a temporary one (Edit user)'));
		$this->redirect('/user/list');
	    }
	}

	$this->render('create', compact('user'));
    }

    public function self_change_password($req, $resp) {
	$user = \V::app()->om->findById('User', \V::app()->user->_id);
	if (empty($user))
	    \V::app()->error(404, \V::t('Not found'));

	if ($req->is('post') && !\V::app()->user->can('User::change-password', [ 'object' => $user ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	//a password kept elsewhere (e.g. an LDAP user's: the directory's) is changed there
	if (($source = \sys\Identity::passwordSource($user)) !== null) {
	    $this->addToast('error', \V::t('Not here'), \V::t('Your password is your {:source} password: change it there', [ 'source' => $source ]));
	    $this->redirect('/user/profile');
	}

	$form = \models\user\ChangePasswordForm::create();

	if ($req->is('post')) {
	    $form->assign($req->data);
	    if ($form->validates()) {
		$user->password = \V::app()->security->generatePasswordHash($form->new_password);
		$user->save();
		//CLD: 2027-01-02T16:00:00+02:00: an unused "forgot password" or welcome link no longer works
		$user->clearPasswordReset();
		\V::app()->session->endFor($user->_id);
		$this->addToast('success', \V::t('OK'), \V::t('Password changed!'));
		$this->redirect('/user/profile');
	    }
	}

	//clear values, keep errors
	$form->crt_password = '';
	$form->new_password = '';
	$form->confirm_password = '';
	$this->render('self_change_password', compact('form'));
    }

    public function tfa_activate($req, $resp) {
	$user = \V::app()->om->findById('User', \V::app()->user->_id);
	if (empty($user))
	    \V::app()->error(404, \V::t('Not found'));

	$totp = new \util\TOTP();
	if ($req->is('get')) {
	    $secret = $totp->createSecret();
	    $_SESSION['totp_secret'] = $secret;
	    $this->render('tfa_activate', compact('totp', 'secret', 'user'));
	    return;
	}
	
	//if here, we have a post and we should validate secret
	$secret = $_SESSION['totp_secret'];
	unset($_SESSION['totp_secret']);
	$code = $req->data['code'] ?? null;
	if (empty($code))
	    \V::app()->error(400, \V::t('malformed request: missing code'));

	if (!empty($secret) && $user->useTfaCode($code, $secret)) {
	    $user->tfa_secret = $secret;
	    $user->save();
	    $this->addToast('success', \V::t('OK'), \V::t('2FA Activated!'));
	} else {
	    $this->addToast('error', \V::t('ERROR'), \V::t('There was an error activating 2FA'));
	}
	$this->redirect('/user/profile');
    }

    public function tfa_deactivate($req, $resp) {
	$user = \V::app()->om->findById('User', \V::app()->user->_id);
	if (empty($user))
	    \V::app()->error(404, \V::t('Not found'));

	if (!empty($this->account->enforce_mfa))
	    \V::app()->error(403, \V::t('Two-factor authentication is required by your account'));

	if ($req->is('get')) {
	    $this->render('tfa_deactivate', compact('user'));
	    return;
	}

	$code = $req->data['code'] ?? null;
	if (empty($code))
	    \V::app()->error(400, \V::t('malformed request: missing code'));

	//a code is accepted once (User::useTfaCode)
	if ($user->useTfaCode($code)) {
	    $user->tfa_secret = null;
	    $user->save();
	    $this->addToast('success', \V::t('OK'), \V::t('2FA Deactivated!'));
	} else {
	    $this->addToast('error', \V::t('ERROR'), \V::t('There was an error deactivating 2FA'));
	}
	$this->redirect('/user/profile');



    }

}