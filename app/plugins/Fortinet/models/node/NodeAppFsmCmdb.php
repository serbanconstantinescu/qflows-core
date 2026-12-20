<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: FortiSIEM CMDB - the devices FortiSIEM knows, its organizations, discovery. Operations (setting `operation`):
	devices        the devices, short (GET cmdbDeviceInfo/devices: name, access IP, vendor, model, ...; an address range: includeIps / excludeIps; an organization's)
	device         one device in full, by its access IP (GET cmdbDeviceInfo/device, loadDepend; a section: applications, interfaces, processors, storages)
	find           devices by access IP or name (GET device/list, FortiSIEM 6.5+: id, orgId, orgName, hostName, accessIp, deviceType)
	monitored      the monitored devices and what is monitored on them (GET deviceInfo/monitoredDevices)
	organizations  the organizations (GET config/Domain)
	discover       a discovery of an address range started (POST deviceMon/discover: its task id)
	discovery      a discovery's result (GET deviceMon/status?taskId=)
    The answers are XML, given as objects (attributes and child elements by name, an element's text as `value`: FortiSiem::plain); the lists: the `device` / `domain` elements
*/

namespace plugins\Fortinet\models\node;

class NodeAppFsmCmdb extends NodeAppFortiSiem {
    public static $name = 'fsm-cmdb';
    public static $label = 'FortiSIEM CMDB';
    public static $icon = 'bi-hdd-network';
    public static $defaultOperation = 'devices';
    public static $defaultVariable = 'devices';

    const OPERATIONS = [
	'devices' => 'List devices',
	'device' => 'Get a device',
	'find' => 'Find devices',
	'monitored' => 'Monitored devices',
	'organizations' => 'List organizations',
	'discover' => 'Discover devices',
	'discovery' => 'Discovery result',
    ];
    const WRITES = [ 'discover' ];
    const LISTS = [ 'devices', 'find', 'monitored', 'organizations' ];
    const SECTIONS = [ '' => 'Everything', 'applications' => 'Applications', 'interfaces' => 'Interfaces', 'processors' => 'Processors', 'storages' => 'Storage' ];
    //an IP set of FortiSIEM: addresses and ranges a-b, separated by commas
    const IP_SET = '/^[0-9A-Fa-f.:]+(-[0-9A-Fa-f.:]+)?(,[0-9A-Fa-f.:]+(-[0-9A-Fa-f.:]+)?)*$/';

    protected static function operationFields() {
	return [
	    self::field('includeIps', 'Addresses', [ 'devices', 'discover' ], [ 'help' => 'IPs and ranges separated by commas, e.g. 10.1.1.1-10.1.1.100,10.2.0.5; empty (List devices): all',
		'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('excludeIps', 'Except', [ 'devices', 'discover' ], [ 'help' => 'IPs and ranges left out', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('ip', 'Device', [ 'device' ], [ 'required' => true, 'help' => 'Its access IP', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('section', 'Section', [ 'device' ], [ 'type' => 'select', 'choices' => self::SECTIONS, 'ui' => [ 'width' => 6 ] ]),
	    self::field('accessIp', 'Access IP', [ 'find' ], [ 'help' => 'An exact match; or give a Name instead', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('hostName', 'Name', [ 'find' ], [ 'help' => 'Part of the host name; or give an Access IP instead', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('orgId', 'Organization id', [ 'find' ], [ 'default' => '1', 'help' => '1: Super (Enterprise)', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('organization', 'Organization', [ 'devices', 'device' ], [ 'help' => 'Service Provider: its name; empty: the credential\'s', 'ui' => [ 'expression' => 'text', 'width' => 6, 'advanced' => true ] ]),
	    self::field('taskId', 'Task', [ 'discovery' ], [ 'required' => true, 'help' => 'The task id of Discover devices ({{ discovery.taskId }})', 'ui' => [ 'expression' => 'text' ] ]),
	];
    }

    //an IP set setting ('' when empty)
    protected static function ipSet($value, $label) {
	$v = preg_replace('/\s+/', '', \util\Expression::toText(is_array($value) ? implode(',', \models\wf\WfNode::textList($value, [ 'ip', 'accessIp' ])) : $value));
	if ($v !== '' && (strlen($v) > 4000 || !preg_match(self::IP_SET, $v)))
	    throw new \RuntimeException("{$label}: not IPs or ranges: `" . mb_substr($v, 0, 64) . '`');
	return $v;
    }

    //the discovery request's XML (a range; ping first)
    public static function discoverXml($include, $exclude) {
	$x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<discoverRequest><type>RANGE</type><rootIPs></rootIPs>'
	    . '<includeRange>' . $x($include) . '</includeRange><excludeRange>' . $x($exclude) . '</excludeRange><noPing>false</noPing><onlyPing>false</onlyPing></discoverRequest>';
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$F = \plugins\Fortinet\util\FortiSiem::class;
	$org = $text('organization') === '' ? [] : [ 'organization' => $text('organization') ];
	switch($operation) {
	    case 'devices':
		$query = array_filter([ 'includeIps' => self::ipSet($value('includeIps'), 'Addresses'), 'excludeIps' => self::ipSet($value('excludeIps'), 'Except') ], fn($v) => $v !== '') + $org;
		return $this->listResult($F::plain($F::find($this->get('/phoenix/rest/cmdbDeviceInfo/devices', $query), 'device')), 'device');
	    case 'device':
		$ip = trim(\util\Expression::toText(is_array($v = $value('ip')) ? ($v['accessIp'] ?? $v['ip'] ?? '') : $v));
		if (!filter_var($ip, FILTER_VALIDATE_IP))
		    throw new \RuntimeException("Device: not an IP address: `" . mb_substr($ip, 0, 64) . '`');
		$section = (string)$this->cfg('section', '');
		$d = $this->get('/phoenix/rest/cmdbDeviceInfo/device', [ 'ip' => $ip, 'loadDepend' => 'true' ] + (isset(self::SECTIONS[$section]) && $section !== '' ? [ 'fields' => $section ] : []) + $org);
		$device = $F::find($d, 'device')[0] ?? null;
		if (!is_array($device))
		    throw new \RuntimeException("no device {$ip}");
		$device = $F::plain($device);
		return [ $device, ($device['name'] ?? $ip) . ($section !== '' ? " ({$section})" : '') ];
	    case 'find':
		$ip = $text('accessIp');
		$name = $text('hostName');
		if ($ip === '' && $name === '')
		    throw new \RuntimeException('Access IP or Name: one is needed');
		$d = $this->get('/phoenix/rest/device/list', [ 'orgId' => self::id($text('orgId') === '' ? '1' : $text('orgId'), 'Organization id') ] + array_filter([ 'accessIp' => $ip, 'name' => $name ], fn($v) => $v !== ''));
		return $this->listResult(is_array($d) && array_is_list($d) ? $d : (is_array($d) ? [ $d ] : []), 'device');
	    case 'monitored':
		return $this->listResult($F::plain($F::find($this->get('/phoenix/rest/deviceInfo/monitoredDevices'), 'device')), 'device');
	    case 'organizations':
		return $this->listResult($F::plain($F::find($this->get('/phoenix/rest/config/Domain'), 'domain')), 'organization');
	    case 'discover':
		$include = self::ipSet($value('includeIps'), 'Addresses');
		if ($include === '')
		    throw new \RuntimeException('Addresses: empty');
		$d = $this->fsm->request('POST', '/phoenix/rest/deviceMon/discover', [], self::discoverXml($include, self::ipSet($value('excludeIps'), 'Except')));
		$task = is_array($d) ? ($F::find($d, 'taskId')[0] ?? null) : $d;
		$task = is_array($task) ? \util\Xml::text($task) : trim((string)$task);
		return [ [ 'taskId' => $task, 'answer' => $F::plain($d) ], "discovery of {$include} started" . ($task !== '' ? " (task {$task})" : '') ];
	    case 'discovery':
		$task = self::id($value('taskId'), 'Task', 'taskId');
		return [ $F::plain($this->get('/phoenix/rest/deviceMon/status', [ 'taskId' => $task ])), "discovery task {$task}" ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }
}
