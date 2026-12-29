<?php

/*
    CLD: 2026-12-29T12:00:00+02:00: the OAuth apps an account connects its credentials through (Google, Microsoft, ...), one document per account and provider: client id, secret, the
    provider's own settings (`settings`, e.g. Microsoft's tenant). Set by the account's owners (Account settings, OAuth apps: OauthappsController) and used only where the account has
    apps of its own (ofAccount()): without the MultiTenant plugin. With it the apps are the installation's, in app.env (models\credential\CredentialOAuth2::envApp).
    The providers are what the registered credential types say (CredentialOAuth2::$oauthApp): a plugin that adds one needs nothing here.
*/

namespace models;

class OAuthApp extends \sys\BaseModel {
    protected static $collection = 'oauth_apps';
    public static $indexes = [
	[ [ 'aid' => 1, 'provider' => 1 ], [ 'unique' => true ] ],
    ];

    //whether the accounts have apps of their own; null: as the installation says; set by the check suite to try both ways
    public static $ofAccount = null;

    public function getSchema() {
	$hidden = [ 'perm:read' => 'nobody', 'perm:update' => 'nobody', 'showInForms' => false ];
	return array_merge([
	    $hidden + [ 'key' => 'provider', 'type' => 'text', 'label' => 'Provider', 'required' => true ],
	    [
		'key' => 'clientId',
		'type' => 'text',
		'label' => 'Client ID',
		'default' => '',
		'required' => true,
		'help' => 'Of the OAuth app (web application) at the provider',
	    ],
	    [
		'key' => 'clientSecret',
		'type' => 'password',
		'label' => 'Client secret',
		'encrypt' => true,
		'required' => true,
	    ],
	    //the values of the provider's `fields`: [ key => text ]
	    $hidden + [ 'key' => 'settings', 'type' => 'array', 'label' => 'Settings' ],
	], $this->getSystemSchema());
    }

    public function __toString() {
	return self::providers()[(string)$this->provider]['label'] ?? (string)$this->provider;
    }

    public static function ofAccount() {
	return self::$ofAccount ?? !\util\Services::adminPlugin();
    }

    //the providers of the registered credential types, by label: [ provider => its $oauthApp + `types` => [ object name => class ] ]
    public static function providers() {
	$providers = [];
	foreach(\V::app()->om->getVariants('Credential') as $name => $class) {
	    if (!$class::isOAuth() || !$class::$oauthApp)
		continue;
	    $id = $class::$oauthApp['provider'];
	    $providers[$id] ??= $class::$oauthApp + [ 'types' => [] ];
	    $providers[$id]['types'][$name] = $class;
	}
	uasort($providers, fn($a, $b) => strcasecmp($a['label'], $b['label']));
	return $providers;
    }

    public static function find($aid, $provider) {
	return empty($aid) ? null : \V::app()->om->findOne('OAuthApp', [ 'aid' => \V::app()->om->to_oid($aid), 'provider' => (string)$provider ]);
    }

    //the app to sign in with: [ id, secret, + the provider's settings ]
    public function app() {
	return [ 'id' => (string)$this->clientId, 'secret' => (string)$this->clientSecret ] + (array)$this->settings;
    }

    //the account's credentials of $types signed in through an app of OAuth apps: [ with client id $clientId, with another one (they need Connect again) ]
    public static function connected($aid, array $types, $clientId) {
	$count = fn($id) => \V::app()->om->count('Credential', [ 'aid' => \V::app()->om->to_oid($aid), '__variant' => [ '$in' => array_keys($types) ], 'appClientId' => $id ]);
	return [ $clientId === '' ? 0 : $count($clientId), $count([ '$nin' => [ null, '', $clientId ] ]) ];
    }
}
