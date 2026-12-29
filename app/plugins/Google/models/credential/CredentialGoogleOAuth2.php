<?php

//base of the Google OAuth credential types (Gmail, Drive, ...): Google endpoints, offline access, instance methods; subclasses
//give the scopes. The installation's OAuth client (web application) is created in Google Cloud Console > APIs & Services > Credentials

namespace plugins\Google\models\credential;

abstract class CredentialGoogleOAuth2 extends \models\credential\CredentialOAuth2 {
    public static $group = 'Google';
    public static $icon = 'bi-google';
    //CLD: 2026-12-29T12:00:00+02:00: the app at Google (CredentialOAuth2: $oauthApp); a public app needs Google's yearly security assessment for Gmail and Drive
    public static $oauthApp = [
	'provider' => 'google',
	'label' => 'Google',
	'icon' => 'bi-google',
	'env' => 'GOOGLE',
	'services' => [ 'mail', 'drive', 'calendar', 'sheets', 'docs' ],
	'fields' => [],
	'hosts' => [ '*.googleapis.com' ],
	'setup' => 'In the Google Cloud Console: enable the API of each type you use, add its scopes to the consent screen (Data access), then create an OAuth client of type Web application. An Internal app of your Google Workspace needs no verification by Google.',
	'docs' => 'building-workflows/integrations/google',
    ];

    //the service scopes (space separated); openid email are added for the account address
    abstract public static function serviceScope();

    public function authEndpoint() {
	return 'https://accounts.google.com/o/oauth2/v2/auth';
    }

    public function tokenEndpoint() {
	return 'https://oauth2.googleapis.com/token';
    }

    public function scope() {
	return static::serviceScope() . ' openid email';
    }

    //refresh token every time (prompt=consent), else Google sends it only on the first consent
    public function authParams() {
	return [ 'access_type' => 'offline', 'prompt' => 'consent' ];
    }

    protected function missingScopes(array $tokens) {
	return isset($tokens['scope']) ? array_values(array_diff(explode(' ', static::serviceScope()), explode(' ', (string)$tokens['scope']))) : [];
    }
}
