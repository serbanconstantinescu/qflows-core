<?php

/*
    the end of every sign-in, once the person is known (the password, an invitation, a reset link, the sign-up, a plugin's single sign-on: controllers\SiteController, the MultiTenant
    plugin's RegisterController, the Saml plugin's SsoController)
*/

namespace util;

class SignIn {
    //CLD: 2026-12-13T12:00:00+02:00: session key of a user signing in with a temporary password (User::must_change_password: complete, SiteController::new_password), and how long the
    //new password is waited for (seconds)
    const PW_CHANGE = 'login_pw_change';
    const PW_CHANGE_TTL = 600;

    //signs user $user in and goes to the app:
    //first the 2FA step when the user has one (unless $tfaDone),
    //CLD: 2026-12-13T12:00:00+02:00: then, for a temporary password (must_change_password), the new password (SiteController::new_password: it signs in after it),
    //else the login (persistent: $remember) and its audit entry ($details)
    public static function complete($user, $remember = false, $details = null, $tfaDone = false) {
	if (!$tfaDone && !empty($user->tfa_secret)) {
	    $_SESSION['tfa_user_id'] = (string)$user->_id;
	    //carry the "remember me" choice over the 2FA step
	    $_SESSION['tfa_remember'] = $remember;
	    \V::app()->response->redirect('/site/tfa');
	}
	if (!empty($user->must_change_password)) {
	    $_SESSION[self::PW_CHANGE] = [ 'user' => (string)$user->_id, 'remember' => $remember, 'expires' => time() + self::PW_CHANGE_TTL ];
	    \V::app()->response->redirect('/site/new_password');
	}
	$identity = new \sys\Identity();
	if (!$identity->authenticateById((string)$user->_id))
	    \V::app()->response->redirect('/site/login');
	\V::app()->user->login($identity, $remember);
	\models\AuditLog::record('login', $user, $details);
	//CLD: 2026-11-23T23:30:00+02:00: back to the page that asked for the sign-in (sys\User::loginRequired, ?return= of the sign-in page), else the home page
	\V::app()->response->redirect(\V::app()->user->getReturnUrl('/site/index'));
    }
}
