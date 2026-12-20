<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: a FortiSIEM Supervisor (REST API: plugins\Fortinet\util\FortiSiem), for the FortiSIEM steps and incident trigger: the Supervisor's address, the
    organization (`super` in Enterprise deployments; in Service Provider ones `super` for every organization, or an organization's name for its own users), a FortiSIEM user and its
    password (encrypted), the certificate trusted or not (a default installation's is self-signed). Basic authentication as <organization>/<user>. A Supervisor on a private address needs
    the account's "Integrations may connect to private network addresses". Test: the organizations the user sees (config/Domain). Provides `fortisiem`
*/

namespace plugins\Fortinet\models\credential;

class CredentialFortiSiem extends \models\Credential {
    public static $label = 'FortiSIEM';
    public static $icon = 'bi-shield-shaded';
    public static $group = 'Security';
    public static $provides = [ 'fortisiem' ];
    public static $testable = true;

    public function getSchema() {
	return array_merge(parent::getSchema(), [
	    [
		'key' => 'serverUrl',
		'type' => 'text',
		'label' => 'Supervisor',
		'required' => true,
		'default' => '',
		'transform' => 'trim',
		'help' => 'Its HTTPS address (the GUI\'s), with the port when it is not 443',
		'validate' => [ [ 'regex', 'pattern' => '^https://[^\s?#/]+(:\d+)?/?$', 'skipEmpty' => true, 'message' => 'https://<supervisor>[:port], without a path' ] ],
		'ui' => [ 'placeholder' => 'https://siem.example.local' ],
	    ],
	    [
		'key' => 'organization',
		'type' => 'text',
		'label' => 'Organization',
		'required' => true,
		'default' => 'super',
		'transform' => 'trim',
		'help' => 'super (Enterprise; or every organization of a Service Provider), or an organization\'s name for its own user',
		'validate' => [ [ 'regex', 'pattern' => '^[^/\s:]{1,64}$', 'skipEmpty' => true, 'message' => 'An organization name, without / or :' ] ],
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'username',
		'type' => 'text',
		'label' => 'User',
		'required' => true,
		'default' => '',
		'transform' => 'trim',
		'help' => 'A FortiSIEM user whose role allows what the steps do',
		'validate' => [ [ 'regex', 'pattern' => '^[^/\s:]{1,128}$', 'skipEmpty' => true, 'message' => 'A user name, without / or :' ] ],
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'password',
		'type' => 'password',
		'label' => 'Password',
		'required' => true,
		'encrypt' => true,
	    ],
	    [
		'key' => 'trustCertificate',
		'type' => 'switch',
		'label' => 'Trust the Supervisor\'s certificate',
		'default' => false,
		'help' => 'For a self-signed certificate (a default installation\'s)',
	    ],
	]);
    }

    public function client($aid, $timeout = 60) {
	return new \plugins\Fortinet\util\FortiSiem($this, $aid, $timeout);
    }

    public function test() {
	try {
	    $d = $this->client($this->aid, 20)->request('GET', '/phoenix/rest/config/Domain');
	} catch (\RuntimeException $e) {
	    throw new \Exception($e->getMessage());
	}
	$F = \plugins\Fortinet\util\FortiSiem::class;
	$names = [];
	foreach($F::find($d, 'domain') as $o)
	    if (is_array($o) && ($n = trim((string)($o['name'] ?? $o['@name'] ?? ''))) !== '')
		$names[] = $n;
	return 'connected to ' . parse_url((string)$this->serverUrl, PHP_URL_HOST) . ' as ' . $F::user($this)
	    . ($names ? ', ' . \util\Format::plural(count($names), 'organization') . ': ' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ', …' : '') : '');
    }
}
