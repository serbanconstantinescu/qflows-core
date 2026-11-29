<?php

/*
    CLD: 2026-11-29T15:00:00+02:00: the public endpoints of the vendor triggers: `/trigger/<endpoint>/<32 hex token>` -> TriggerController::receive (route in sys\Boot).
    Vendors call them, not users: no session, no CSRF token; the URL's token (and each vendor's signature or secret) is the credential.
    The endpoint is a registered step's $endpoint (models\wf\WfNode::endpoints: the core's, the enabled plugins'; none: 404), its type the trigger's; handled by
	the core's steps     their trait here (controllers\triggers\<Vendor>: <endpoint>Receive)
	a plugin's steps     the plugin's triggers/<endpoint>.php, a PHP file returning function($req, $resp, $type), run as a method of this controller (bound to it)
    The handlers share: open (the trigger, POST, the body within its limit), json, startRun; refusals as HookController's, logged for the workflow (<endpoint>.refused)
*/

namespace controllers;

class TriggerController extends \sys\APIController {

    use triggers\Shopify, triggers\Infobip, triggers\Yousign, triggers\Slack, triggers\S3, triggers\Github, triggers\Gitlab, triggers\Entra, triggers\Okta;

    //when the request came: the runs' received_at (as a date, and as text in their variables)
    protected $received = null;
    protected $receivedAt = '';

    //called by the vendors
    public function receive($req, $resp) {
	$endpoint = (string)($req->query['vendor'] ?? '');
	$class = \models\wf\WfNode::endpoints()[$endpoint] ?? null;
	if (!$class)
	    $this->refuse(404, 'Not found');
	$this->refused = "{$endpoint}.refused";
	$this->received = new \MongoDB\BSON\UTCDateTime();
	$this->receivedAt = $this->received->toDateTime()->format(DATE_ATOM);
	$type = $class::$type . '::' . $class::$name;
	//a plugin's step: plugins\<Plugin>\...
	$ns = explode('\\', ltrim($class, '\\'));
	if (method_exists($this, $endpoint . 'Receive'))
	    $this->{$endpoint . 'Receive'}($req, $resp, $type);
	elseif ($ns[0] === 'plugins' && is_file($file = BASE . "/app/plugins/{$ns[1]}/triggers/{$endpoint}.php"))
	    \Closure::bind(require $file, $this, self::class)($req, $resp, $type);
	else
	    $this->refuse(404, 'Not found');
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
