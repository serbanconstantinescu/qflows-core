<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: a Stripe account's API key, for the Stripe steps and event trigger (plugins\Stripe\util\Stripe): a secret key (sk_…) or, better, a restricted
    key (rk_…) with the permissions the workflows need; test (sandbox) or live by the key itself. Connected account, optional (Stripe Connect): the platform's key acts on that
    account (Stripe-Account). Encrypted. Test: the account, test or live. Provides `stripe`
*/

namespace plugins\Stripe\models\credential;

class CredentialStripe extends \models\Credential {
    public static $label = 'Stripe';
    public static $icon = 'bi-stripe';
    public static $group = 'E-commerce';
    public static $provides = [ 'stripe' ];
    public static $testable = true;

    const KEY = '/^(sk|rk)_(live|test)_[A-Za-z0-9_]{8,}$/';

    public function getSchema() {
	return array_merge(parent::getSchema(), [
	    [
		'key' => 'secretKey',
		'type' => 'password',
		'label' => 'API key',
		'encrypt' => true,
		'required' => true,
		'help' => 'A restricted key (rk_…) with only the permissions the workflows need, or the secret key (sk_…): Stripe\'s Dashboard > Developers > API keys. A test key works on test data',
	    ],
	    [
		'key' => 'account',
		'type' => 'text',
		'label' => 'Connected account',
		'default' => '',
		'transform' => 'trim',
		'help' => 'Only for Stripe Connect platforms: the account the steps act on. Empty: the key\'s own account',
		'validate' => [ [ 'regex', 'pattern' => '^acct_[A-Za-z0-9]{6,64}$', 'skipEmpty' => true, 'message' => 'acct_…' ] ],
		'ui' => [ 'placeholder' => 'acct_…' ],
	    ],
	]);
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	$key = trim((string)$this->secretKey);
	if ($key !== '' && !preg_match(self::KEY, $key)) {
	    $this->errors('secretKey', str_starts_with($key, 'pk_') ? 'This is the publishable key: a secret (sk_…) or restricted (rk_…) key is needed' : 'sk_live_…, sk_test_…, rk_live_… or rk_test_…');
	    $valid = false;
	}
	return $valid;
    }

    public function isLive() {
	return (bool)preg_match('/^(sk|rk)_live_/', trim((string)$this->secretKey));
    }

    public function client($timeout = 60, $account = true) {
	return new \plugins\Stripe\util\Stripe($this, $timeout, $account);
    }

    public function test() {
	$mode = $this->isLive() ? 'live' : 'test mode';
	try {
	    $a = $this->client(20)->get('account');
	} catch (\RuntimeException $e) {
	    //a restricted key without the permission to read the account: Stripe knows it
	    if (str_starts_with($e->getMessage(), 'HTTP status 403') && str_starts_with(trim((string)$this->secretKey), 'rk_') && trim((string)$this->account) === '')
		return "the restricted key is accepted ({$mode}); it may not read the account's details, so its permissions were not checked";
	    throw new \Exception($e->getMessage());
	}
	$name = (string)($a['business_profile']['name'] ?? '') ?: (string)($a['settings']['dashboard']['display_name'] ?? '');
	return 'connected to ' . ($name !== '' ? "{$name} (" . ($a['id'] ?? '?') . ')' : ($a['id'] ?? '?')) . ", {$mode}" . (!empty($a['default_currency']) ? ', ' . strtoupper($a['default_currency']) : '')
	    . (isset($a['charges_enabled']) && !$a['charges_enabled'] ? '; it cannot take payments yet' : '');
    }
}
