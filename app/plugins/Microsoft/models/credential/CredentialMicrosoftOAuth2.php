<?php

//base of the Microsoft identity platform credential types (Microsoft 365 / Outlook.com): endpoints, instance methods;
//subclasses give the scopes. The installation's app is registered in Microsoft Entra admin center > App registrations (platform: Web)

namespace plugins\Microsoft\models\credential;

abstract class CredentialMicrosoftOAuth2 extends \models\credential\CredentialOAuth2 {
    public static $group = 'Microsoft';
    public static $icon = 'bi-microsoft';
    //CLD: 2026-12-29T12:00:00+02:00: the app at Microsoft (CredentialOAuth2: $oauthApp)
    public static $oauthApp = [
	'provider' => 'microsoft',
	'label' => 'Microsoft 365',
	'icon' => 'bi-microsoft',
	'env' => 'AZURE',
	'services' => [ 'mail', 'calendar', 'files', 'teams', 'imap' ],
	'fields' => [
	    [ 'key' => 'tenant', 'label' => 'Tenant', 'placeholder' => 'common', 'help' => 'For a single-tenant app: the tenant\'s ID or domain. Empty: any Microsoft account' ],
	],
	'hosts' => [ 'graph.microsoft.com' ],
	'setup' => 'In the Microsoft Entra admin center, App registrations: register an app with the platform Web, add the delegated permissions of each type you use, then create a client secret and copy its Value.',
	'docs' => 'building-workflows/integrations/microsoft-365',
    ];

    //the service scopes (space separated); offline_access openid email profile are added
    abstract public static function serviceScope();

    protected function base() {
	return 'https://login.microsoftonline.com/' . rawurlencode($this->oauthApp()['tenant'] ?: 'common') . '/oauth2/v2.0';
    }

    public function authEndpoint() {
	return $this->base() . '/authorize';
    }

    public function tokenEndpoint() {
	return $this->base() . '/token';
    }

    public function scope() {
	return static::serviceScope() . ' offline_access openid email profile';
    }

    public function authParams() {
	return [ 'response_mode' => 'query', 'prompt' => 'select_account' ];
    }

    public function refreshParams() {
	return [ 'scope' => $this->scope() ];
    }
}
