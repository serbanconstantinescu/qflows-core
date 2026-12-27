<?php

/*
    the SAML 2.0 single sign-on (Microsoft Entra ID, Okta, Google Workspace, ADFS, Keycloak, ...): per account (Settings menu: SAML single sign-on), the people of the account
    sign in at the account's identity provider (IdP); users created on their first sign-in, their role from their IdP groups. An SSO user has no password here. "Sign in with
    SSO" on the login page finds the account by the email; signing out ends the session here only (not the IdP's).
      util/Auth.php                  the sign-in, and the core's hooks identity:authenticate and identity:password-source (sys\Identity)
      util/Sp.php, Xml.php           the protocol; the XML security (signatures, encryption) with PHP's DOM and openssl
      models/SamlSettings.php        an account's settings and its service provider key pair
      models/SamlRequest.php         a request waiting for its response; models/SamlReplay.php: the assertions used
      controllers/SamlController     /Saml/saml/<settings|import|test|renew|unlink>, for who may change the account
      controllers/SsoController      public: /sso/<login|start|acs|metadata>
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    In the core: the users' links (models\saml\SamlLink), so that a user of an account with the single sign-on on stays refused with a password here while this plugin is off
    (sys\Identity::lockedSource)
*/

namespace plugins\Saml;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'SamlSettings' => [
		'class' => __NAMESPACE__ . '\\models\\SamlSettings',
	    ],
	    'SamlRequest' => [
		'class' => __NAMESPACE__ . '\\models\\SamlRequest',
		'auditLog' => false,
	    ],
	    'SamlReplay' => [
		'class' => __NAMESPACE__ . '\\models\\SamlReplay',
		'auditLog' => false,
	    ],
	]);

	//in every mode: the check suite signs in from the console
	\V::app()->hooks->addHook('identity:authenticate', [ util\Auth::class, 'onAuthenticate' ]);
	\V::app()->hooks->addHook('identity:password-source', [ util\Auth::class, 'onPasswordSource' ]);

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: saml; checks.php)
	if (\V::app()->config('app.mode') != 'web') {
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
	    return;
	}

	\V::app()->hooks->addHook('on:after-router', function() {
	    \V::app()->config('rt.route', self::route((string)\V::app()->config('rt.route')));
	});

	\V::app()->hooks->addHook('layout:settings-menu', function() {
	    if (\V::app()->user->can('Account::update'))
		echo '<a href="' . \V::app()->createUrl('/Saml/saml/settings') . '" class="nav-link"><i class="bi bi-shield-lock"></i> ' . \V::app()->html->escape(\V::t('SAML single sign-on')) . '</a>';
	});

	//"Sign in with SSO", when an account of the installation has it on
	\V::app()->hooks->addHook('site:login-links', function() {
	    if (util\Auth::anyEnabled())
		echo \V::app()->html->link(\V::t('Sign in with SSO'), '/sso/login', [ 'class' => 'pt-1' ]);
	});
    }

    //the public pages stay at /sso/...: the IdPs have these addresses (the ACS and metadata URLs, the default entity ID), so they are not this plugin's usual /Saml/sso/...
    public static function route($route) {
	return preg_match('#^sso(/|$)#i', $route) ? 'Saml/' . $route : $route;
    }
}
