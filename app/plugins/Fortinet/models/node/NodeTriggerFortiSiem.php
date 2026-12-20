<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: FortiSIEM notification - starts the workflow when FortiSIEM sends an incident notification over HTTPS: a notification policy whose action sends the
    incident's XML (AONotification.xsd) by HTTP(S) POST to the step's address /trigger/fortisiem/<token> (triggers/fortisiem.php), signing in with the step's user and password (Basic;
    `Authorization: Bearer <password>` accepted too). Both are made when the step is added. Runs on the notifications of the statuses chosen (New, Update, Clear; others answered 200,
    no run). The variable: notification(): the incident's attributes (incidentId, ruleType, severity, repeatCount, organization, status), name, description, displayTime, its source,
    target and details as { attribute: value }, affectedBizSrvc, identityLocation, plus received_at; a JSON body (an integration that sends JSON) as it is
*/

namespace plugins\Fortinet\models\node;

class NodeTriggerFortiSiem extends \models\wf\WfNode {
    //static data/structure
    public static $type = 'trigger';
    public static $name = 'fortisiem';
    public static $label = 'FortiSIEM notification';
    public static $icon = 'bi-shield-shaded';
    public static $inputs = 0;
    public static $outputs = 1;

    const USER = 'qflows';
    //CLD: 2026-12-21T10:00:00+02:00: Cleared, not Clear: one catalog for all, where Clear is the button that empties a field
    const STATUSES = [ 'new' => 'New', 'update' => 'Update', 'clear' => 'Cleared' ];

    public static function tokenData(array $node) {
	return [];
    }

    public static function initConfig() {
	$token = \models\TriggerToken::newToken('hex');
	return [ 'token' => $token, 'url' => \V::app()->createAbsoluteUrl('/trigger/fortisiem/' . $token), 'user' => self::USER, 'secret' => bin2hex(random_bytes(24)) ];
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	if (!\util\Validator::rule('hex', (string)$this->cfg('secret', ''), 'any', [ 'length' => 48 ])) {
	    $this->errors('config', 'missing password (remove the step and add it again)');
	    $valid = false;
	}
	if (!array_intersect(array_keys(self::STATUSES), (array)$this->cfg('statuses', []))) {
	    $this->errors('config', 'FortiSIEM notification: choose at least one status');
	    $valid = false;
	}
	return \models\TriggerToken::checkToken($this, 'hex') && $valid;
    }

    public static function configSchema() {
	return [
	    [
		'key' => 'url',
		'type' => 'text',
		'label' => 'Address',
		'perm:update' => 'nobody',
		'help' => 'Where FortiSIEM sends the incident notifications (HTTPS, POST); active once the workflow is published',
		'ui' => [ 'placeholder' => 'Generating…' ],
	    ],
	    [
		'key' => 'user',
		'type' => 'text',
		'label' => 'User',
		'perm:update' => 'nobody',
		'default' => self::USER,
		'help' => 'FortiSIEM signs in with it and the password',
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'secret',
		'type' => 'text',
		'label' => 'Password',
		'perm:update' => 'nobody',
		'help' => 'Generated; give it to FortiSIEM with the user',
		'ui' => [ 'width' => 6, 'type' => 'password' ],
	    ],
	    [
		'key' => 'statuses',
		'type' => 'select',
		'multiple' => true,
		'label' => 'Notifications',
		'required' => true,
		'default' => [ 'new' ],
		'choices' => self::STATUSES,
		'help' => 'Of incidents that are new, updated (they occurred again) or cleared',
	    ],
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Incident variable',
		'required' => true,
		'default' => 'incident',
		'help' => 'e.g. {{ incident.incidentId }}, {{ incident.name }}, {{ incident.severity }}, {{ incident.source.srcIpAddr }}',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'variableName' => 'write' ],
	    ],
	];
    }

    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? 'incident') : 'incident';
	return \util\Validator::isIdentifier($name) ? [ $name => [ 'type' => 'object', 'info' => 'the incident FortiSIEM sent, plus received_at', 'fields' => [
	    'incidentId' => [ 'type' => 'number' ], 'name' => [ 'type' => 'string', 'info' => 'the rule' ], 'description' => [ 'type' => 'string', 'info' => 'the rule\'s' ],
	    'severity' => [ 'type' => 'string', 'info' => 'HIGH, MEDIUM or LOW (or 0-10)' ], 'status' => [ 'type' => 'string', 'info' => 'New, Update or Clear' ],
	    'organization' => [ 'type' => 'string' ], 'repeatCount' => [ 'type' => 'number' ], 'ruleType' => [ 'type' => 'string' ], 'displayTime' => [ 'type' => 'string' ],
	    'source' => [ 'type' => 'object', 'info' => '{ attribute: value }, e.g. srcIpAddr' ], 'target' => [ 'type' => 'object', 'info' => '{ attribute: value }, e.g. hostIpAddr, hostName' ],
	    'details' => [ 'type' => 'object', 'info' => '{ attribute: value }: why the rule triggered' ], 'affectedBizSrvc' => [ 'type' => 'string', 'info' => 'business services, separated by commas' ],
	    'received_at' => [ 'type' => 'string', 'info' => 'ISO 8601 (added by qflows)' ],
	] ] ] : [];
    }

    //the entries of a section (<entry attribute="srcIpAddr" name="Source IP">198.51.100.7</entry>) as { attribute (else name): value }; a section that is only text: { text }
    protected static function entries($section) {
	if (!is_array($section))
	    return trim((string)$section) === '' ? [] : [ 'text' => trim((string)$section) ];
	$out = [];
	foreach(\util\Xml::children($section, 'entry') as $e) {
	    $key = is_array($e) ? (string)($e['@attribute'] ?? $e['@name'] ?? '') : '';
	    if ($key !== '' && !str_contains($key, '.') && $key[0] !== '$')
		$out[$key] = \util\Xml::text($e);
	}
	return $out;
    }

    //a notification's body (XML or JSON) as the variable's value (without received_at)
    public static function notification($raw) {
	$t = trim((string)$raw);
	if ($t !== '' && $t[0] === '{') {
	    $d = json_decode($t, true);
	    if (is_array($d) && !array_is_list($d))
		return $d;
	}
	try {
	    $tree = \util\Xml::toArray($t);
	} catch (\RuntimeException $e) {
	    return [ 'raw' => mb_substr($t, 0, 100000) ];
	}
	$i = \plugins\Fortinet\util\FortiSiem::find($tree, 'incident')[0] ?? null;
	if (!is_array($i))
	    return [ 'raw' => mb_substr($t, 0, 100000) ];
	$v = [];
	foreach(\util\Xml::attributes($i) as $k => $a)
	    $v[$k] = in_array($k, [ 'incidentId', 'repeatCount' ], true) && preg_match('/^\d{1,18}$/', (string)$a) ? (int)$a : $a;
	foreach([ 'name', 'description', 'displayTime', 'affectedBizSrvc', 'identityLocation' ] as $k)
	    if (array_key_exists($k, $i))
		$v[$k] = is_array($i[$k]) ? \util\Xml::text($i[$k]) : (string)$i[$k];
	$v['source'] = self::entries($i['incidentSource'] ?? null);
	$v['target'] = self::entries($i['incidentTarget'] ?? null);
	$v['details'] = self::entries($i['incidentDetails'] ?? null);
	return $v;
    }
}
