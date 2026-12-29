<?php

/*
    CLD: 2026-12-27T17:00:00+02:00: an OAuth credential type for the check suites only (registered by suiteOauth, in no installation's list): its provider is HttpTestServer.php
    (/oauth/token), the installation's app the environment's CHECKOAUTH_*
*/

namespace commands\tests;

class CredentialCheckOAuth extends \models\credential\CredentialOAuth2 {
    public static $label = 'Check (OAuth)';
    public static $provides = [ 'http' ];
    public static $oauthApp = [ 'provider' => 'checkoauth', 'label' => 'Check', 'icon' => 'bi-key', 'env' => 'CHECKOAUTH', 'services' => [ 'one' ],
	'fields' => [ [ 'key' => 'tenant', 'label' => 'Tenant' ] ], 'hosts' => [ '*.provider.example' ], 'setup' => '', 'docs' => '' ];
    public static $appService = 'one';

    //the test server's address
    public static $server = '';

    public function authEndpoint() {
	return self::$server . '/oauth/auth';
    }

    public function tokenEndpoint() {
	return self::$server . '/oauth/token';
    }

    public function scope() {
	return 'files openid';
    }

    protected function missingScopes(array $tokens) {
	return array_values(array_diff([ 'files' ], explode(' ', (string)($tokens['scope'] ?? ''))));
    }
}
