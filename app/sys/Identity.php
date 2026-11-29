<?php

namespace sys;

class Identity {

    public $reason = null;
    public $data = [];
    //users of a suspended account may sign in (only a super-admin's "view as": plugins\MultiTenant)
    public $allowSuspended = false;
    //the users (of several accounts) the name and password of authenticate() fit, when more than one
    public $choices = [];

    public function data() {
	return $this->data;
    }

    public function __construct() {
	$this->reason = \V::t('User or password is incorrect');
    }

    //common function for both authenticate and for authenticatebyID
    public function __auth($user) {
	if ($user->state != 'active')
	    return false;
	//the account suspended (models\Account::isSuspended): no sign-in
	if (!$this->allowSuspended && \models\Account::isSuspended($user->aid)) {
	    $this->reason = \V::t('This account is suspended: contact the administrator');
	    return false;
	}

	$this->data = $user->data();
	//never the encrypted fields (e.g. tfa_secret), password or "forgot password" data:
	//the identity data goes into the session (stored in the database)
	foreach($user->encryptedFields() as $key)
	    unset($this->data[$key]);
	unset($this->data['password'], $this->data['reset_token_hash'], $this->data['reset_expires_at'], $this->data['reset_ip']);
	$this->data['name'] = (string)$user;
	$this->data['id'] = (string)$user->_id;
	$this->data['aid'] = $user->aid;
	
	return true;
    }

    // form
    public function authenticate($username = null, $password = null) {
	if (empty($password))
	    return false;

	//the plugins' sign-in first (hook identity:authenticate: util\ldap\Auth, util\saml\Auth): a plugin that handles the name sets `handled`, then `user` (the
	//user signed in) or `reason` (why not: shown on the login page); not handled: the password stored here, below
	$ctx = new \ArrayObject([ 'login' => (string)$username, 'password' => (string)$password, 'handled' => false, 'user' => null, 'reason' => null ]);
	\V::app()->hooks->applyHook('identity:authenticate', [ $ctx ]);
	if ($ctx['handled']) {
	    if (empty($ctx['user'])) {
		if (!empty($ctx['reason']))
		    $this->reason = \V::t((string)$ctx['reason']);
		return false;
	    }
	    $this->reason = null;
	    return $this->__auth($ctx['user']);
	}

	//usernames and emails are unique within an account only:
	//the password is checked against every active user of that name
	//One match signs in;
	//several (the same name and password in several accounts) are left in $choices for the user to pick (SiteController::choose_account), after the password was checked
	//CLD: 2026-11-17T22:30:00+02:00: the emails are stored in lower case (User: 'transform' => 'tolower'): the name typed is matched as an email in lower case
	$matched = [];
	foreach(\V::app()->om->acrossAccounts(fn() => iterator_to_array(\V::app()->om->find('User', [
	    '$or' => [
		[ 'username' => $username ],
		[ 'email' => mb_strtolower(trim((string)$username)) ],
	    ],
	    'state' => 'active',
	]), false)) as $user) {
	    //prevent login with no password
	    if (empty($user->password))
		continue;
	    if (\V::app()->security->validatePasswordHash($password, $user->password))
		$matched[] = $user;
	}

	if (count($matched) > 1) {
	    $this->choices = $matched;
	    $this->reason = null;
	    return false;
	}
	if (empty($matched))
	    return false;

	$this->reason = null;
	return $this->__auth($matched[0]);
    }


    //the system that keeps user $user's password when it is not this application (hook identity:password-source: e.g. 'LDAP' for util\ldap\Auth's users),
    //else null; such a user has no password reset or change here
    public static function passwordSource($user) {
	if (empty($user))
	    return null;
	$ctx = new \ArrayObject([ 'user' => $user, 'source' => null ]);
	\V::app()->hooks->applyHook('identity:password-source', [ $ctx ]);
	return $ctx['source'];
    }

    //from cli
    public function authenticateById($id, $source = null) {
	$user = \V::app()->om->findById('User', $id);
	if (!$user)
	    return false;

	return $this->__auth($user);
    }
}