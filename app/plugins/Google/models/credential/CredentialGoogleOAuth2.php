<?php

//base of the Google OAuth credential types (Gmail, Drive, ...): Google endpoints, offline access, instance methods; subclasses
//give the scopes. The credential's own OAuth client (web application) is created in Google Cloud Console > APIs & Services > Credentials

namespace plugins\Google\models\credential;

abstract class CredentialGoogleOAuth2 extends \models\credential\CredentialOAuth2 {
    public static $group = 'Google';
    public static $icon = 'bi-google';
    //CLD: 2026-12-27T17:00:00+02:00: the installation's app offers, unless GOOGLE_SERVICES says otherwise, the services Google approves without the yearly security
    //assessment of the Gmail and Drive scopes
    public static $appEnv = [ 'prefix' => 'GOOGLE', 'services' => [ 'calendar', 'sheets', 'docs' ] ];
    public static $appHosts = [ '*.googleapis.com' ];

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
