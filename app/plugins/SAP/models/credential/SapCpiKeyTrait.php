<?php

/*
    what the two SAP Cloud Integration credentials share (CredentialSapCpiRuntime: plan integration-flow, CredentialSapCpiApi: plan api): a service key of a Process Integration
    Runtime instance, pasted whole (Service key: its JSON fills the fields and is not kept) or field by field:
	authMode       oauth (client id and secret, a token of the token URL), certificate (the key's certificate and private key: mutual TLS), basic (user and password: Neo;
	               on Cloud Foundry an integration-flow key's client id and secret)
	url            the service key's url (scheme and host)
	tokenUrl       the token URL (oauth)
	clientId       the client id (oauth), the user (basic)
	clientSecret   the client secret (oauth), the password (basic); encrypted
	certificate    the client certificate, PEM with its chain (certificate)
	privateKey     its private key, PEM (certificate); encrypted
	caCerts        CAs trusted besides the system's (PEM), e.g. a corporate proxy's
    The server's certificate is always verified. Addresses: https only, public ones (a private network address when the account allows it)
*/

namespace plugins\SAP\models\credential;

trait SapCpiKeyTrait {
    public static $icon = 'bi-diagram-3';
    public static $group = 'SAP';
    public static $testable = true;

    const AUTH_MODES = [
	'oauth' => 'OAuth: client id and secret',
	'certificate' => 'Client certificate (key type Certificate)',
	'basic' => 'Basic: user and password (Neo)',
    ];

    //the fields of the service key; $urlHelp: what `url` is for this plan
    protected function keySchema($urlLabel, $urlHelp, $urlPlaceholder) {
	return [
	    [
		'key' => 'serviceKey',
		'type' => 'textarea',
		'label' => 'Service key (JSON)',
		'default' => '',
		'encrypt' => true,
		'help' => 'Paste the whole service key (SAP BTP cockpit > Instances and Subscriptions > the instance > its key): it fills the fields below and is not kept',
		'ui' => [ 'rows' => 4, 'spellcheck' => false ],
	    ],
	    [
		'key' => 'authMode',
		'type' => 'select',
		'label' => 'Sign-in',
		'required' => true,
		'default' => 'oauth',
		'choices' => self::AUTH_MODES,
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'url',
		'type' => 'text',
		'label' => $urlLabel,
		'default' => '',
		'transform' => 'trim',
		'help' => $urlHelp,
		'validate' => [ [ 'regex', 'pattern' => '^https://[^\s?#/]+(:\d+)?(/[^\s?#]*)?$', 'skipEmpty' => true, 'message' => 'https://<host>' ] ],
		'ui' => [ 'width' => 6, 'placeholder' => $urlPlaceholder ],
	    ],
	    [
		'key' => 'tokenUrl',
		'type' => 'text',
		'label' => 'Token URL',
		'default' => '',
		'transform' => 'trim',
		'help' => 'The service key\'s tokenurl',
		'validate' => [ [ 'regex', 'pattern' => '^https://[^\s?#/]+(:\d+)?(/[^\s?#]*)?$', 'skipEmpty' => true, 'message' => 'https://<host>/oauth/token' ] ],
		'ui' => [ 'width' => 12, 'placeholder' => 'https://<subdomain>.authentication.<region>.hana.ondemand.com/oauth/token',
		    'showIf' => [ 'key' => 'authMode', 'operator' => 'eq', 'value' => 'oauth' ] ],
	    ],
	    [
		'key' => 'clientId',
		'type' => 'text',
		'label' => 'Client id / user',
		'default' => '',
		'transform' => 'trim',
		'help' => 'The service key\'s clientid; Basic: the user',
		'ui' => [ 'width' => 6, 'showIf' => [ 'key' => 'authMode', 'operator' => 'in', 'value' => [ 'oauth', 'basic' ] ] ],
	    ],
	    [
		'key' => 'clientSecret',
		'type' => 'password',
		'label' => 'Client secret / password',
		'encrypt' => true,
		'help' => 'The service key\'s clientsecret; Basic: the password',
		'ui' => [ 'width' => 6, 'showIf' => [ 'key' => 'authMode', 'operator' => 'in', 'value' => [ 'oauth', 'basic' ] ] ],
	    ],
	    [
		'key' => 'certificate',
		'type' => 'textarea',
		'label' => 'Client certificate',
		'default' => '',
		'help' => 'The service key\'s certificate: -----BEGIN CERTIFICATE----- ... (PEM, with its chain)',
		'ui' => [ 'rows' => 4, 'spellcheck' => false, 'showIf' => [ 'key' => 'authMode', 'operator' => 'eq', 'value' => 'certificate' ] ],
	    ],
	    [
		'key' => 'privateKey',
		'type' => 'textarea',
		'label' => 'Private key',
		'encrypt' => true,
		'help' => 'The service key\'s key: -----BEGIN RSA PRIVATE KEY----- ... (PEM, unencrypted)',
		'ui' => [ 'rows' => 4, 'spellcheck' => false, 'showIf' => [ 'key' => 'authMode', 'operator' => 'eq', 'value' => 'certificate' ] ],
	    ],
	    [
		'key' => 'caCerts',
		'type' => 'textarea',
		'label' => 'Trusted CA certificates',
		'default' => '',
		'help' => 'Only when the server\'s certificate is issued by a CA the system does not trust (e.g. a corporate proxy): PEM; the system\'s CAs stay trusted',
		'ui' => [ 'rows' => 3, 'spellcheck' => false, 'advanced' => true ],
	    ],
	];
    }

    //the fields of a pasted service key ({ oauth: { ... } } as Cloud Integration gives it, or the fields at the top): [ field => value ], or an error (text)
    public static function parseServiceKey($json) {
	$d = json_decode(trim((string)$json), true);
	if (!is_array($d))
	    return 'not JSON: paste the whole service key, { ... }';
	foreach([ 'oauth', 'credentials', 'uaa' ] as $wrap) {
	    if (isset($d[$wrap]) && is_array($d[$wrap]) && (isset($d[$wrap]['url']) || isset($d[$wrap]['clientid'])))
		$d = $d[$wrap] + $d;
	}
	$url = trim((string)($d['url'] ?? ''));
	if ($url === '')
	    return 'the service key has no url';
	$out = [ 'url' => $url ];
	$cert = trim((string)($d['certificate'] ?? ''));
	$key = trim((string)($d['key'] ?? ''));
	if ($cert !== '' && $key !== '') {
	    $out += [ 'authMode' => 'certificate', 'certificate' => \plugins\SAP\util\Cpi::pemText($cert), 'privateKey' => \plugins\SAP\util\Cpi::pemText($key) ];
	} else {
	    $id = trim((string)($d['clientid'] ?? ''));
	    $secret = (string)($d['clientsecret'] ?? '');
	    $token = trim((string)($d['tokenurl'] ?? ''));
	    if ($id === '' || $secret === '' || $token === '')
		return 'the service key has neither a client id, secret and token URL nor a certificate and key';
	    $out += [ 'authMode' => 'oauth', 'clientId' => $id, 'clientSecret' => $secret, 'tokenUrl' => $token ];
	}
	if (isset($d['clientid']) && !isset($out['clientId']))
	    $out['clientId'] = trim((string)$d['clientid']);
	return $out;
    }

    //a pasted service key fills the fields (and is dropped); what each sign-in needs is required
    public function validates($options = []) {
	$errors = [];
	if (trim((string)$this->serviceKey) !== '') {
	    $fields = self::parseServiceKey($this->serviceKey);
	    if (is_string($fields))
		$errors['serviceKey'] = $fields;
	    else {
		foreach($fields as $k => $v)
		    $this->{$k} = $v;
		$this->serviceKey = '';
	    }
	}
	$valid = parent::validates($options);
	$mode = (string)$this->authMode;
	$need = [ 'url' => 'the service key\'s url' ];
	if ($mode === 'oauth')
	    $need += [ 'tokenUrl' => 'required', 'clientId' => 'required', 'clientSecret' => 'required' ];
	elseif ($mode === 'basic')
	    $need += [ 'clientId' => 'required', 'clientSecret' => 'required' ];
	elseif ($mode === 'certificate')
	    $need += [ 'certificate' => 'required', 'privateKey' => 'required' ];
	foreach($need as $k => $message) {
	    if (trim((string)$this->{$k}) === '' && !isset($errors[$k]))
		$errors[$k] = $message === 'required' ? 'required' : "required: {$message}";
	}
	if ($mode === 'certificate' && trim((string)$this->certificate) !== '' && trim((string)$this->privateKey) !== '') {
	    try {
		\util\Certificate::privateKey(\plugins\SAP\util\Cpi::pemText($this->privateKey), '', \util\Certificate::certificates(\plugins\SAP\util\Cpi::pemText($this->certificate))[0] ?? null);
	    } catch (\RuntimeException $e) {
		$errors['privateKey'] = $e->getMessage();
	    }
	}
	if (trim((string)$this->caCerts) !== '') {
	    $cas = \util\Certificate::certificates((string)$this->caCerts);
	    if (!$cas || array_filter($cas, fn($p) => @openssl_x509_read($p) === false))
		$errors['caCerts'] = 'not PEM certificates (-----BEGIN CERTIFICATE-----)';
	    \util\Certificate::opensslError();
	}
	foreach($errors as $k => $m) {
	    $this->errors($k, $m);
	    $valid = false;
	}
	return $valid;
    }

    public function client($aid, $timeout = 60) {
	return new \plugins\SAP\util\Cpi($this, $aid, $timeout);
    }

    //the sign-in, for Test: "a token (valid until ...)" / "the client certificate (valid until ...)" / "Basic"
    protected function signInText(\plugins\SAP\util\Cpi $c) {
	switch((string)$this->authMode) {
	    case 'certificate':
		$info = @openssl_x509_parse(\util\Certificate::certificates(\plugins\SAP\util\Cpi::pemText($this->certificate))[0] ?? '');
		\util\Certificate::opensslError();
		return 'the client certificate' . (!empty($info['validTo_time_t']) ? ' (valid until ' . gmdate('Y-m-d', (int)$info['validTo_time_t']) . ')' : '');
	    case 'basic':
		return 'Basic sign-in';
	}
	[ , $expires ] = $c->token(true);
	$minutes = max(0, (int)round(($expires - time()) / 60));
	return 'a token, valid for ' . ($minutes >= 120 ? round($minutes / 60) . ' hours' : "{$minutes} minutes") . ' (until ' . gmdate('Y-m-d H:i', $expires) . ' UTC)';
    }
}
