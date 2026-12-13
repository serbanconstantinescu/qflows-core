<?php

/*
    SAP Cloud Integration (iFlows): calling the iFlows deployed on a Cloud Integration tenant (the Call an iFlow step), with a service key of a Process Integration Runtime instance of
    plan integration-flow (role ESBMessaging.send, or the custom role of the iFlows' sender adapters): its url is the runtime's address (https://<...>-rt.cfapps.<region>.hana.ondemand.com),
    the iFlows are at <url>/http/<their address>. Fields and sign-in: SapCpiKeyTrait. Test: the sign-in (a token and when it expires; the certificate's validity), and, with
    Test iFlow, a GET of that iFlow (any answer but 401 / 403 means signed in). Provides `sapcpi_runtime`
*/

namespace plugins\SAP\models\credential;

class CredentialSapCpiRuntime extends \models\Credential {
    use SapCpiKeyTrait;

    public static $label = 'SAP Cloud Integration (iFlows)';
    public static $provides = [ 'sapcpi_runtime' ];

    public function getSchema() {
	return array_merge(parent::getSchema(), $this->keySchema('Runtime URL', 'The service key\'s url: the iFlows\' address, without /http', 'https://<...>-rt.cfapps.<region>.hana.ondemand.com'), [
	    [
		'key' => 'testPath',
		'type' => 'text',
		'label' => 'Test iFlow',
		'default' => '',
		'transform' => 'trim',
		'help' => 'Optional: an iFlow\'s address after /http/ that Test calls (GET)',
		'validate' => [ [ 'regex', 'pattern' => '^/?[A-Za-z0-9_~$*.\-/]+$', 'skipEmpty' => true, 'message' => 'its address after /http/, e.g. ping' ] ],
		'ui' => [ 'width' => 6, 'placeholder' => 'ping' ],
	    ],
	]);
    }

    public function test() {
	try {
	    $c = $this->client($this->aid, 20);
	    $text = 'signed in with ' . $this->signInText($c);
	    $path = trim((string)$this->testPath);
	    if ($path !== '') {
		$r = $c->iflow('GET', $path);
		if (in_array($r['status'], [ 401, 403 ], true))
		    throw new \RuntimeException(\plugins\SAP\util\Cpi::errorText($r, "the iFlow {$path}"));
		$text .= "; the iFlow {$path} answered HTTP {$r['status']}" . (($id = \plugins\SAP\util\Cpi::messageId($r)) ? " (message {$id})" : '');
	    }
	} catch (\RuntimeException $e) {
	    throw new \Exception($e->getMessage());
	}
	return $text;
    }
}
