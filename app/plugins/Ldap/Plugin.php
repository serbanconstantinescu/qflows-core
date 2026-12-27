<?php

/*
    the LDAP sign-in: per account (Settings menu: LDAP sign-in), the people of the account sign in with their directory (Active Directory, OpenLDAP, ...) name and password;
    users created on their first sign-in, their role from their directory groups. An LDAP user has no password here; the 2FA of the application still applies.
      util/Auth.php                  the sign-in, through the core's hooks identity:authenticate and identity:password-source (sys\Identity)
      models/LdapSettings.php        an account's settings
      controllers/LdapController     /Ldap/ldap/<settings|test|unlink> (views/ldap/settings.php), for who may change the account
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    In the core: the LDAP client (util\ldap), the server's settings (models\credential\LdapServerTrait), the LDAP step and its credential; and the users' links
    (models\LdapLink), so that a user of an account with the LDAP sign-in on stays refused with a password here while this plugin is off (sys\Identity::lockedSource)
*/

namespace plugins\Ldap;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'LdapSettings' => [
		'class' => __NAMESPACE__ . '\\models\\LdapSettings',
	    ],
	]);

	//in every mode: the check suite signs in from the console. Before the SAML sign-in's (priority 10): an SSO user's password stays refused
	\V::app()->hooks->addHook('identity:authenticate', [ util\Auth::class, 'onAuthenticate' ], 5);
	\V::app()->hooks->addHook('identity:password-source', [ util\Auth::class, 'onPasswordSource' ], 5);

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: ldapsignin; checks.php)
	if (\V::app()->config('app.mode') != 'web') {
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
	    return;
	}

	\V::app()->hooks->addHook('layout:settings-menu', function() {
	    if (\V::app()->user->can('Account::update'))
		echo '<a href="' . \V::app()->createUrl('/Ldap/ldap/settings') . '" class="nav-link"><i class="bi bi-diagram-3"></i> ' . \V::app()->html->escape(\V::t('LDAP sign-in')) . '</a>';
	});
    }
}
