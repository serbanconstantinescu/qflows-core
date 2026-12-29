<?php

/*
    base of the OAuth 2.0 credential types (authorization code + PKCE). CLD: 2026-12-29T12:00:00+02:00: the OAuth app of a provider ($oauthApp: Google, Microsoft) is the installation's, one for each
    provider (installationApp(); never copied into a credential, shown or exported): people only sign in. It is set in app.env with the MultiTenant plugin, by the account's owners in
    Account settings, OAuth apps without it (models\OAuthApp). A type without $oauthApp (ANAF) has the app's client id / secret in each credential. A Google / Microsoft credential connected before that, through an app of its own, goes on with it (usesOldApp(): its client id is still stored, not shown)
    until the next Connect.
    Connect (/credential/connect) sends the user to the provider,
    /credential/oauth_callback stores the tokens (secrets access_token, refresh_token, expires_at) and the account address (config `email`, from the id_token).
    Subclasses set the endpoints and scopes (e.g. CredentialTypeGoogleOAuth2 + a scope); not registered itself
*/

namespace models\credential;

abstract class CredentialOAuth2 extends \models\Credential {
    public static $testable = true;

    //CLD: 2026-12-29T12:00:00+02:00: the provider whose app the type signs in with, declared by the provider's base class (null: each credential has its own app):
    // provider   its key in the stored settings (models\OAuthApp)
    // label, icon
    // env        the prefix in app.env: <env>_CLIENT_ID, _CLIENT_SECRET, _SERVICES, and one for each of `fields` (_TENANT)
    // services   the $appService of its types, those offered when _SERVICES is empty
    // fields     more settings of the app: [ [ key, label, help, placeholder ] ], given to oauthApp()
    // hosts      where a token may be sent (HTTP Request, Download File)
    // setup      what to do at the provider (a sentence, shown with the types' scopes)
    // docs       the documentation's page: <section>/<page>/<child>
    public static $oauthApp = null;
    public static $appService = '';
    //what a credential with an app of its own holds: not of use with the installation's
    const OLD_APP = [ 'clientId', 'clientSecret', 'tenant' ];

    protected static function appSetting($name) {
	return trim((string)\V::env(static::$oauthApp['env'] . '_' . $name, ''));
    }

    //a type _SERVICES leaves out is not offered; an account with apps of its own has them all
    public static function available() {
	if (!static::$oauthApp || \models\OAuthApp::ofAccount())
	    return true;
	$services = preg_split('/[\s,;]+/', strtolower(static::appSetting('SERVICES')), -1, PREG_SPLIT_NO_EMPTY) ?: static::$oauthApp['services'];
	return in_array(static::$appService, $services, true);
    }

    //the provider's app in app.env: [ id, secret, + `fields` ], null: not set
    public static function envApp() {
	if (!static::$oauthApp || static::appSetting('CLIENT_ID') === '' || static::appSetting('CLIENT_SECRET') === '')
	    return null;
	$app = [ 'id' => static::appSetting('CLIENT_ID'), 'secret' => static::appSetting('CLIENT_SECRET') ];
	foreach(static::$oauthApp['fields'] as $f)
	    $app[$f['key']] = static::appSetting(strtoupper($f['key']));
	return $app;
    }

    //the app account $aid signs in with (as envApp()), when it is set and offers this type; else null. One source only: where the owners set it, app.env is not read
    public static function installationApp($aid) {
	if (!static::$oauthApp || !static::available())
	    return null;
	if (!\models\OAuthApp::ofAccount())
	    return static::envApp();
	$app = \models\OAuthApp::find($aid, static::$oauthApp['provider'])?->app();
	return $app && $app['id'] !== '' && $app['secret'] !== '' ? $app : null;
    }

    //the settings of app.env the installation's app needs
    public static function appSettings() {
	return static::$oauthApp ? [ static::$oauthApp['env'] . '_CLIENT_ID', static::$oauthApp['env'] . '_CLIENT_SECRET' ] : [];
    }

    //why there is no app: who sets it, and where
    public static function appMissing() {
	return \models\OAuthApp::ofAccount()
	    ? 'no OAuth app is set for ' . static::$label . ': an owner of the account sets it in Account settings, OAuth apps'
	    : 'this installation has no app for ' . static::$label . ': its administrator sets ' . implode(' and ', static::appSettings()) . ' in app.env';
    }

    //connected through an app of its own, before the installation's was the only one
    public function usesOldApp() {
	return static::$oauthApp && (string)$this->clientId !== '';
    }

    public function usesInstallationApp() {
	return static::$oauthApp && !$this->usesOldApp();
    }

    //the app it signs in with: [ id, secret, + the provider's `fields` (tenant) ]
    protected function oauthApp() {
	if (!$this->usesInstallationApp())
	    return [ 'id' => (string)$this->clientId, 'secret' => (string)$this->clientSecret, 'tenant' => (string)$this->tenant ];
	return static::installationApp($this->aid) ?? throw new \Exception(static::available() ? static::appMissing() : 'this installation does not offer ' . static::$label);
    }

    //Connect is always through the installation's app: the credential's old one is dropped (kept in the database until the sign-in succeeds and the credential is saved)
    protected function dropOldApp() {
	if (!$this->usesOldApp())
	    return;
	$this->clientId = '';
	$this->tenant = '';
	//a password field keeps its value when an empty one is set
	unset($this->clientSecret);
    }

    //left out of an export: another installation has its own app, the tokens work with this one's only (util\Transfer)
    public static function transferSkip() {
	return static::$oauthApp ? array_merge(self::OLD_APP, [ 'appClientId', 'access_token', 'refresh_token', 'expires_at' ]) : [];
    }

    //the redirect URI to register in the provider's app (same for every OAuth credential)
    public static function redirectUri() {
	return \V::app()->createAbsoluteUrl('/credential/oauth_callback');
    }

    //a field not shown nor posted
    const HIDDEN = [ 'perm:read' => 'nobody', 'perm:update' => 'nobody', 'showInForms' => false ];

    abstract public function authEndpoint();
    abstract public function tokenEndpoint();
    abstract public function scope();

    //more parameters of the consent page (e.g. access_type=offline)
    public function authParams() {
	return [];
    }

    //more parameters of a refresh request (e.g. scope for Microsoft)
    public function refreshParams() {
	return [];
    }

    //more parameters of every token request, the code's and the refreshes' (e.g. token_content_type=jwt for ANAF)
    public function tokenParams() {
	return [];
    }

    public static function isOAuth() {
	return true;
    }

    //the OAuth app (the installation's: its client id and secret are not the credential's); the account is set from the provider (perm:update nobody)
    public function getSchema() {
	$own = static::$oauthApp ? self::HIDDEN : [ 'required' => true ];
	return array_merge(parent::getSchema(), static::$oauthApp ? [
	    //the installation's app it signed in with: its tokens work with that one only
	    self::HIDDEN + [ 'key' => 'appClientId', 'type' => 'text', 'label' => 'Connected app', 'default' => '' ],
	    self::HIDDEN + [ 'key' => 'tenant', 'type' => 'text', 'label' => 'Tenant', 'default' => '' ],
	] : [], [
	    $own + [
		'key' => 'clientId',
		'type' => 'text',
		'label' => 'Client ID',
		'default' => '',
		'help' => 'Of the OAuth app (web application) at the provider',
	    ],
	    $own + [
		'key' => 'clientSecret',
		'type' => 'password',
		'label' => 'Client secret',
		'encrypt' => true,
	    ],
	    [
		'key' => 'email',
		'type' => 'text',
		'label' => 'Account',
		'default' => '',
		'help' => 'Filled in after Connect',
		'perm:update' => 'nobody',
	    ],
	    //set by Connect / refresh; never shown or posted
	    [
		'key' => 'access_token',
		'type' => 'text',
		'label' => 'Access token',
		'encrypt' => true,
		'perm:read' => 'nobody',
		'perm:update' => 'nobody',
		'showInForms' => false
	    ],
	    [
		'key' => 'refresh_token',
		'type' => 'text',
		'label' => 'Refresh token',
		'encrypt' => true,
		'perm:read' => 'nobody',
		'perm:update' => 'nobody',
		'showInForms' => false
	    ],
	    [
		'key' => 'expires_at',
		'type' => 'number',
		'label' => 'Access token expires',
		'encrypt' => true,
		'perm:read' => 'nobody',
		'perm:update' => 'nobody',
		'showInForms' => false
	    ],
	]);
    }

    //the redirect URI to register at the provider, after the client secret (a note, not a value); with the installation's app there is nothing to register here
    public function formFields() {
	$fields = parent::formFields();
	if (static::$oauthApp)
	    return $fields;
	$at = array_search('clientSecret', array_column($fields, 'key'), true);
	array_splice($fields, $at === false ? count($fields) : $at + 1, 0, [ [
	    'type' => 'title', 'key' => '__redirect', 'level' => 'h6', 'label' => 'Redirect URI',
	    'subtitle' => static::redirectUri() . ' (add it to the app at the provider; after saving, use Connect to sign in)',
	] ]);
	return $fields;
    }

    //a token of the installation's app goes to the provider only, over https (a workflow cannot send it to a server of its own); besides, to a share's hosts
    public function hostLockedIn($projectId) {
	return $this->usesInstallationApp() || parent::hostLockedIn($projectId);
    }

    public function allowsUrlIn($projectId, $url) {
	if ($this->usesInstallationApp() && (stripos((string)$url, 'https://') !== 0 || !self::hostIn($url, static::$oauthApp['hosts'])))
	    return false;
	return parent::hostLockedIn($projectId) ? parent::allowsUrlIn($projectId, $url) : true;
    }

    public function hostsMessage($projectId) {
	return $this->usesInstallationApp() ? 'signs in with the app of this installation: it goes only to https://' . implode(', https://', static::$oauthApp['hosts']) . ($this->isHome($projectId) ? '' : ' (and the hosts of its share)')
	    : parent::hostsMessage($projectId);
    }

    public function authUrl($state, $verifier) {
	$this->dropOldApp();
	return \util\OAuth2::authUrl($this->authEndpoint(), [
	    'client_id' => $this->oauthApp()['id'],
	    'redirect_uri' => static::redirectUri(),
	    'response_type' => 'code',
	    'scope' => $this->scope(),
	    'state' => $state,
	    'code_challenge' => \util\OAuth2::challenge($verifier),
	    'code_challenge_method' => 'S256',
	    'login_hint' => (string)$this->email,
	] + $this->authParams());
    }

    //code from the callback -> tokens + account address stored on the credential (not saved)
    public function exchangeCode($code, $verifier) {
	$this->dropOldApp();
	$app = $this->oauthApp();
	$tokens = \util\OAuth2::token($this->tokenEndpoint(), [
	    'grant_type' => 'authorization_code',
	    'code' => $code,
	    'redirect_uri' => static::redirectUri(),
	    'code_verifier' => $verifier,
	    'client_id' => $app['id'],
	    'client_secret' => $app['secret'],
	//and tokenParams()
	] + $this->tokenParams());
	if (empty($tokens['refresh_token']))
	    throw new \Exception('the provider sent no refresh token (offline access)');
	if ($missing = $this->missingScopes($tokens))
	    throw new \Exception('not all the permissions were given (' . implode(', ', $missing) . '): Connect again and leave them all ticked');
	if ($this->usesInstallationApp())
	    $this->appClientId = $app['id'];
	$this->storeTokens($tokens);
	$email = \util\OAuth2::emailFromIdToken($tokens['id_token'] ?? null);
	if (!empty($email))
	    $this->email = $email;
    }

    //the scopes asked for that $tokens (the token endpoint's answer) does not give: at Google people may untick them
    protected function missingScopes(array $tokens) {
	return [];
    }

    //a valid access token, refreshed (and saved) when it expires within a minute
    public function accessToken() {
	$app = $this->oauthApp();
	if ($this->usesInstallationApp() && !empty($this->refresh_token) && (string)$this->appClientId !== $app['id'])
	    throw new \Exception('the OAuth app has changed: use Connect again on the credential');
	if (!empty($this->access_token) && (int)$this->expires_at > time() + 60)
	    return $this->access_token;
	if (empty($this->refresh_token))
	    throw new \Exception('the credential is not connected: use Connect on it');

	try {
	    $tokens = \util\OAuth2::token($this->tokenEndpoint(), [
		'grant_type' => 'refresh_token',
		'refresh_token' => $this->refresh_token,
		'client_id' => $app['id'],
		'client_secret' => $app['secret'],
	    //and tokenParams()
	    ] + $this->refreshParams() + $this->tokenParams());
	} catch (\Exception $e) {
	    //the access was taken back, or expired: the list says what to do
	    if (!str_contains($e->getMessage(), 'invalid_grant'))
		throw $e;
	    $message = 'the provider no longer accepts this sign-in: use Connect again on the credential (' . $e->getMessage() . ')';
	    $this->setStatus('error', $message);
	    throw new \Exception($message);
	}
	$this->storeTokens($tokens);
	$this->save();
	return $this->access_token;
    }

    protected function storeTokens(array $tokens) {
	$this->access_token = (string)$tokens['access_token'];
	$this->expires_at = time() + (int)($tokens['expires_in'] ?? 3600);
	//providers may rotate the refresh token
	if (!empty($tokens['refresh_token']))
	    $this->refresh_token = (string)$tokens['refresh_token'];
    }

    //forget the consent (e.g. the app changed)
    public function disconnect() {
	foreach([ 'access_token', 'refresh_token', 'expires_at' ] as $key)
	    $this->$key = null;
    }

    //signed in again as the same account (CredentialController::oauth_callback): the tokens of $other
    public function takeTokens($other) {
	$this->dropOldApp();
	foreach([ 'access_token', 'refresh_token', 'expires_at', 'appClientId', 'email' ] as $key)
	    $this->$key = $other->$key;
    }

    //default test: a token can be obtained
    public function test() {
	$this->accessToken();
	return 'access token obtained' . ($this->email ? ' for ' . $this->email : '');
    }

    //HTTP use: bearer access token
    public function httpAuth() {
	return [ 'headers' => [ 'Authorization' => 'Bearer ' . $this->accessToken() ], 'query' => [] ];
    }
}
