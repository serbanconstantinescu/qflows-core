<?php

/*
    CLD: 2026-11-29T12:00:00+02:00: the public endpoints of the vendor triggers: `/<vendor>/<32 hex token>` -> TriggerController::receive. Vendors call them, not users:
    no session, no CSRF token; the URL's token (and each vendor's signature or secret) is the credential.
	VENDORS            the core's: vendor (the address's first segment) => trigger (the step's type), label (the execution log's action <vendor>.refused);
	                   handled by its trait (controllers\triggers\<Vendor>: <vendor>Receive)
	hook trigger:vendors  the plugins' (an \ArrayObject, added to in their constructors): vendor => trigger, label, file: a PHP file returning
	                   function($req, $resp, $type), run as a method of this controller (bound to it: its helpers, refuse, clean)
    register (on:init, before the session opens): the labels in the execution log's actions; in the web, one route for them all and no session for their paths.
    The handlers share: open (the trigger, POST, the body within its limit), json, startRun; refusals as HookController's, logged for the workflow (<vendor>.refused)
*/

namespace controllers;

class TriggerController extends \sys\APIController {

    use triggers\Shopify, triggers\Infobip, triggers\Yousign, triggers\Slack, triggers\S3, triggers\Github, triggers\Gitlab, triggers\Entra, triggers\Okta;

    const VENDORS = [
	'shopify' => [ 'trigger' => 'trigger::shopify', 'label' => 'Shopify event refused' ],
	'infobip' => [ 'trigger' => 'trigger::infobip', 'label' => 'Infobip message refused' ],
	'yousign' => [ 'trigger' => 'trigger::yousign', 'label' => 'Yousign event refused' ],
	'slack' => [ 'trigger' => 'trigger::slack', 'label' => 'Slack event refused' ],
	's3' => [ 'trigger' => 'trigger::s3', 'label' => 'S3 event notification refused' ],
	'github' => [ 'trigger' => 'trigger::github', 'label' => 'GitHub event refused' ],
	'gitlab' => [ 'trigger' => 'trigger::gitlab', 'label' => 'GitLab event refused' ],
	'entra' => [ 'trigger' => 'trigger::entra', 'label' => 'Entra ID notification refused' ],
	'okta' => [ 'trigger' => 'trigger::okta', 'label' => 'Okta event refused' ],
    ];

    private static $vendors = null;

    //when the request came: the runs' received_at (as a date, and as text in their variables)
    protected $received = null;
    protected $receivedAt = '';

    //the core's vendors and the plugins'
    public static function vendors() {
	if (self::$vendors === null) {
	    $added = new \ArrayObject();
	    \V::app()->hooks->applyHook('trigger:vendors', [ $added ]);
	    self::$vendors = self::VENDORS + $added->getArrayCopy();
	}
	return self::$vendors;
    }

    //on:init (sys\Boot), before the session opens
    public static function register() {
	$vendors = self::vendors();
	foreach($vendors as $vendor => $def)
	    \models\ExecutionLog::$pluginActions["{$vendor}.refused"] = $def['label'];
	if (\V::app()->config('app.mode') != 'web')
	    return;
	foreach(array_keys($vendors) as $vendor)
	    \V::app()->session->noSessionFor("/{$vendor}/");
	\V::app()->router->add_rule('<vendor:(' . implode('|', array_keys($vendors)) . ')>/<id:[a-f0-9]{32}>', 'trigger/receive', true);
    }

    //called by the vendors
    public function receive($req, $resp) {
	$vendor = (string)($req->query['vendor'] ?? '');
	$def = self::vendors()[$vendor] ?? null;
	if (!$def)
	    $this->refuse(404, 'Not found');
	$this->refused = "{$vendor}.refused";
	$this->received = new \MongoDB\BSON\UTCDateTime();
	$this->receivedAt = $this->received->toDateTime()->format(DATE_ATOM);
	if (isset($def['file']))
	    \Closure::bind(require $def['file'], $this, self::class)($req, $resp, $def['trigger']);
	else
	    $this->{$vendor . 'Receive'}($req, $resp, $def['trigger']);
    }

    //the trigger of $type with the address's token, a POST, its body (as sent: signatures are of these bytes) within $max, also without a Content-Length (chunked):
    //[ its TriggerToken, the workflow, its published version, the step, the step's config, the body ]
    protected function open($req, $type, $max = \data\Constants::MAX_REQUEST_BODY) {
	[ $entry, $wf, $live, $node ] = $this->triggerOf($type, (string)($req->query['id'] ?? ''));
	$this->requirePost();
	return [ $entry, $wf, $live, $node, (array)$node['config'], $this->body($req, $max) ];
    }

    //refused with 405 unless a POST ($allow: the Allow header's methods)
    protected function requirePost($allow = 'POST') {
	if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
	    \V::app()->response->addHeader('Allow', $allow);
	    $this->refuse(405, $allow === 'POST' ? 'Method not allowed, use POST' : 'Method not allowed');
	}
    }

    //the body as sent (sys\http\Request); refused with 413 over $max
    protected function body($req, $max = \data\Constants::MAX_REQUEST_BODY) {
	if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $max)
	    $this->refuse(413, 'Request body too large');
	$raw = $req->body();
	if (strlen($raw) > $max)
	    $this->refuse(413, 'Request body too large');
	return $raw;
    }

    //$raw decoded (an object or a list); refused with 400 otherwise
    protected function json($raw, $error = 'Not JSON') {
	$data = json_decode($raw, true);
	if (!is_array($data))
	    $this->refuse(400, $error);
	return $data;
    }

    //a run of the published version from the step, $value in its variable (Variable, else $default), $log its first line; queued
    protected function startRun($live, $entry, $source, array $cfg, $default, $value, $log) {
	$name = \util\Validator::isIdentifier((string)($cfg['variable'] ?? '')) ? (string)$cfg['variable'] : $default;
	$exe = \models\wf\WfExecution::startFor($live, $source, [ 'received_at' => $this->received, 'vars' => [ $name => $value ] ], $entry->node);
	$exe->log($entry->node, $log);
	$exe->queue();
	return $exe;
    }
}
