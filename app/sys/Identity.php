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

	//the plugins' sign-in first (hook identity:authenticate: plugins\Ldap\util\Auth, plugins\Saml\util\Auth): a plugin that handles the name sets `handled`, then `user` (the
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
	    if (\V::app()->security->validatePasswordHash($password, $user->password) && self::lockedSource($user) === null)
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


    //the system that keeps user $user's password when it is not this application (hook identity:password-source: e.g. 'LDAP' for plugins\Ldap\util\Auth's users),
    //else null; such a user has no password reset or change here
    public static function passwordSource($user) {
	if (empty($user))
	    return null;
	$ctx = new \ArrayObject([ 'user' => $user, 'source' => null ]);
	\V::app()->hooks->applyHook('identity:password-source', [ $ctx ]);
	return $ctx['source'] ?? self::lockedSource($user);
    }

    //CLD: 2026-12-27T14:24:06+02:00: the sign-ins kept in plugins: the object of an account's settings (the plugin registers it), their collection, the users' links (core), the source's name
    const EXTERNAL = [
	[ 'LdapSettings', 'ldap_settings', 'LdapLink', 'LDAP' ],
	[ 'SamlSettings', 'saml_settings', 'SamlLink', 'SSO' ],
    ];

    //CLD: 2026-12-27T14:24:06+02:00: the source ('LDAP', 'SSO') of a user linked to a directory or an identity provider whose plugin is off or missing, while the account's settings still have that
    //sign-in on; else null. Such a user is not given a password here because a plugin is not loaded: someone removed from the directory would get in again. The way out: the plugin
    //on again, then the account's sign-in turned off (or the user unlinked) in its settings
    public static function lockedSource($user) {
	if (empty($user->_id) || empty($user->aid))
	    return null;
	$om = \V::app()->om;
	foreach(self::EXTERNAL as [ $settings, $collection, $link, $source ]) {
	    //the plugin is loaded: its hooks have answered
	    if ($om->isDefined($settings))
		continue;
	    if (!$om->acrossAccounts(fn() => $om->findOne($link, [ 'aid' => $user->aid, 'user' => $user->_id ])))
		continue;
	    $class = $om->getObjectClass($link);
	    if (\V::app()->mongo->selectCollection($class::_database(), $collection)->countDocuments([ 'aid' => $om->to_oid($user->aid), 'enabled' => true ], [ 'limit' => 1 ]))
		return $source;
	}
	return null;
    }

    //from cli
    public function authenticateById($id, $source = null) {
	$user = \V::app()->om->findById('User', $id);
	if (!$user)
	    return false;

	return $this->__auth($user);
    }
}