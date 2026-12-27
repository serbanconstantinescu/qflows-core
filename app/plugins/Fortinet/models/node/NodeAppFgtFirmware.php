<?php

/*
    CLD: 2026-12-27T21:00:00+02:00: FortiGate Firmware - FortiOS upgraded from FortiGuard, one version at a time. Operations (setting `operation`):
	check    the version installed and the newer ones FortiGuard offers for the model (monitor/system/firmware)
	path     the versions to install, in order, to get to a target (monitor/system/firmware/upgrade-paths: the upgrades FortiOS supports, [ { from, to } ]; the fewest)
	upgrade  one version installed: POST monitor/system/firmware/upgrade { source: fortiguard, filename: <the image's id in the list> }; the firewall restarts. Before it: the
	         version must be newer, offered and one FortiOS upgrades to directly from the one installed; the configuration is saved in Files (no backup: no upgrade).
	         Never sent twice: no Retry on failure; already on that version: nothing sent; the connection lost after sending (the firewall may restart at once): taken as
	         started, `confirmed` false
	wait     sleeps, asking every CHECK_EVERY s, until the firewall runs the version (and its HA cluster has its members again), at most waitMinutes
    A cluster upgrades its secondary members first, then changes the primary: until then it answers with the old version. The upgrade needs the super_admin profile
*/

namespace plugins\Fortinet\models\node;

use plugins\Fortinet\util\FortiGate;

class NodeAppFgtFirmware extends NodeAppFortiGate {
    public static $name = 'fgt-firmware';
    public static $label = 'FortiGate Firmware';
    public static $icon = 'bi-box-arrow-in-up';
    public static $retries = false;
    public static $defaultOperation = 'check';
    public static $defaultVariable = 'firmware';

    const OPERATIONS = [
	'check' => 'Check for updates',
	'path' => 'Get the upgrade path',
	'upgrade' => 'Upgrade to a version',
	'wait' => 'Wait until it runs a version',
    ];
    const WRITES = [ 'upgrade' ];
    //an AI step does not sleep in the middle of a tool: it checks again instead
    const NOT_TOOLS = [ 'wait' ];
    const TARGETS = [ 'branch' => 'The latest of the same branch (e.g. 7.4.x)', 'latest' => 'The latest offered', 'version' => 'A version' ];

    //seconds between checks (the daemon wakes the sleeping runs once a minute), of one check, at least for an upgrade (the image is downloaded first); minutes at most
    const CHECK_EVERY = 60;
    const CHECK_TIMEOUT = 20;
    const UPGRADE_TIMEOUT = 300;
    const MAX_WAIT = 720;

    protected static function operationFields() {
	return [
	    self::field('target', 'Upgrade to', [ 'path' ], [ 'type' => 'select', 'default' => 'branch', 'choices' => self::TARGETS, 'required' => true ]),
	    self::field('targetVersion', 'Version', [ 'path' ], [ 'help' => 'e.g. 7.4.8; for: A version', 'ui' => [ 'expression' => 'text', 'width' => 6, 'placeholder' => '7.4.8' ] ]),
	    self::field('version', 'Version', [ 'upgrade', 'wait' ], [ 'required' => true, 'help' => 'e.g. 7.4.8, or the next one of an upgrade path: {{ path.next }}',
		'ui' => [ 'expression' => 'text', 'width' => 6, 'placeholder' => '{{ path.next }}' ] ]),
	    self::field('haMembers', 'HA members', [ 'wait' ], [ 'help' => 'Also wait until the cluster has as many members, e.g. {{ upgrade.ha_members }}; empty or 0: not checked',
		'ui' => [ 'expression' => 'text', 'width' => 6, 'placeholder' => '{{ upgrade.ha_members }}' ] ]),
	    self::field('waitMinutes', 'Wait at most (minutes)', [ 'wait' ], [ 'type' => 'number', 'default' => 45, 'required' => true,
		'help' => 'A restart takes 3 to 8 minutes, a cluster longer', 'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => self::MAX_WAIT, 'skipEmpty' => true, 'message' => 'from 1 to ' . self::MAX_WAIT ] ],
		'ui' => [ 'step' => 1, 'width' => 6 ] ]),
	    self::filesFolderField([ 'ops' => [ 'upgrade' ], 'help' => 'Where the configuration is saved before the upgrade; made when missing; empty: the top level', 'ui' => [ 'placeholder' => 'Backups/FortiGate' ] ]),
	];
    }

    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? static::$defaultVariable) : static::$defaultVariable;
	if (!\util\Validator::isIdentifier($name))
	    return [];
	$text = fn($info) => [ 'type' => 'string', 'info' => $info ];
	$version = [ 'type' => 'object', 'fields' => [ 'version' => $text('e.g. 7.4.8'), 'build' => [ 'type' => 'number' ], 'id' => $text('the image\'s id in FortiGuard (null: not offered now)') ] ];
	$common = [ 'hostname' => $text('the firewall\'s name'), 'current' => $text('the version installed') ];
	$fields = match(is_array($config) ? (string)($config['operation'] ?? static::$defaultOperation) : static::$defaultOperation) {
	    'check' => $common + [ 'up_to_date' => [ 'type' => 'boolean', 'info' => 'no newer version offered; null: FortiGuard offers no list' ], 'latest' => $text('the newest version offered (null: none newer)'),
		'latest_in_branch' => $text('the newest one of the same branch (null: none newer)'), 'available' => [ 'type' => 'array', 'info' => 'the newer versions, the newest first', 'items' => $version ] ],
	    'path' => $common + [ 'target' => $text('the version to get to'), 'up_to_date' => [ 'type' => 'boolean', 'info' => 'it runs the target already' ],
		'next' => $text('the version to install first (null: none)'), 'steps' => [ 'type' => 'array', 'info' => 'the versions to install, in order', 'items' => $version ], 'count' => [ 'type' => 'number' ] ],
	    'upgrade' => [ 'hostname' => $common['hostname'], 'from' => $text('the version before'), 'to' => $text('the version installed'),
		'started' => [ 'type' => 'boolean', 'info' => 'false: it ran that version already' ], 'confirmed' => [ 'type' => 'boolean', 'info' => 'false: the connection was lost before the firewall answered' ],
		'ha_members' => [ 'type' => 'number', 'info' => 'the cluster\'s members before (0: no cluster)' ],
		'backup' => [ 'type' => 'object', 'info' => 'the configuration saved in Files', 'fields' => [ 'id' => $text('its id in Files'), 'filename' => $text('') ] ] ],
	    'wait' => $common + [ 'ha_members' => [ 'type' => 'number' ], 'minutes' => [ 'type' => 'number', 'info' => 'how long it waited' ] ],
	    default => [],
	};
	return [ $name => [ 'type' => 'object', 'info' => 'null on error', 'fields' => $fields ] ];
    }

    protected function timeoutOf($operation) {
	$t = parent::timeoutOf($operation);
	return $operation === 'wait' ? min($t, self::CHECK_TIMEOUT) : ($operation === 'upgrade' ? max($t, self::UPGRADE_TIMEOUT) : $t);
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	switch($operation) {
	    case 'check':
		[ $host, $current, $offered ] = $this->firmware();
		$newer = self::newer($offered, $current);
		$branch = self::latest($newer, self::branch($current));
		$latest = self::latest($newer);
		return [ [ 'hostname' => $host, 'current' => $current, 'up_to_date' => $offered ? !$newer : null, 'latest' => $latest, 'latest_in_branch' => $branch, 'available' => array_values($newer) ],
		    "{$host} runs {$current}, " . ($latest ? "{$latest} is offered" : ($offered ? 'none newer is offered' : 'FortiGuard offers no list of versions')) ];
	    case 'path':
		[ $host, $current, $offered ] = $this->firmware();
		$newer = self::newer($offered, $current);
		$target = match($text('target')) {
		    'version' => self::version($text('targetVersion'), 'Version'),
		    'latest' => self::latest($newer) ?? $current,
		    default => self::latest($newer, self::branch($current)) ?? $current,
		};
		if (!$offered && $text('target') !== 'version')
		    throw new \RuntimeException('FortiGuard offers no list of versions (is the firewall connected to it, with a firmware contract?)');
		if (version_compare($target, $current, '<'))
		    throw new \RuntimeException("{$host} runs {$current}, newer than {$target}: this step does not downgrade");
		$path = $target === $current ? [] : self::pathOf($this->upgradePaths(), $current, $target);
		if ($path === null)
		    throw new \RuntimeException("FortiOS knows no upgrade path from {$current} to {$target}");
		$steps = array_map(fn($v) => $offered[$v] ?? [ 'version' => $v, 'build' => null, 'id' => null ], $path);
		return [ [ 'hostname' => $host, 'current' => $current, 'target' => $target, 'up_to_date' => !$path, 'next' => $path[0] ?? null, 'steps' => $steps, 'count' => count($path) ],
		    $host . ': ' . ($path ? implode(' -> ', array_merge([ $current ], $path)) : "already on {$current}") ];
	    case 'upgrade':
		return $this->upgrade(self::version($text('version'), 'Version'));
	    case 'wait':
		return $this->waitFor(self::version($text('version'), 'Version'), $text('haMembers'));
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }

    // ------------------------------------------------------------------------------------

    private function upgrade($to) {
	[ $host, $current, $offered ] = $this->firmware();
	$result = [ 'hostname' => $host, 'from' => $current, 'to' => $to, 'started' => false, 'confirmed' => true, 'ha_members' => $this->haMembers(), 'backup' => null ];
	if ($to === $current)
	    return [ $result, "{$host} runs {$current} already, nothing sent" ];
	if (version_compare($to, $current, '<'))
	    throw new \RuntimeException("{$host} runs {$current}, newer than {$to}: this step does not downgrade");
	if (self::pathOf($this->upgradePaths(), $current, $to) !== [ $to ])
	    throw new \RuntimeException("FortiOS does not upgrade directly from {$current} to {$to}: install the versions of Get the upgrade path one by one");
	if (empty($offered[$to]['id']))
	    throw new \RuntimeException("FortiGuard does not offer {$to} to this firewall");
	try {
	    [ $result['backup'], ] = $this->backupToFiles();
	} catch (\RuntimeException $e) {
	    throw new \RuntimeException('not upgraded, the configuration could not be saved first: ' . $e->getMessage());
	}
	$this->exec->log($this->wfid, static::$label . ": {$host}: configuration saved as `{$result['backup']['filename']}`, upgrading from {$current} to {$to}");
	try {
	    //what the step decides is not changed by Other parameters
	    $r = $this->fgt->request('POST', '/api/v2/monitor/system/firmware/upgrade', [], [ 'source' => 'fortiguard', 'filename' => $offered[$to]['id'] ] + $this->extraParams());
	} catch (\RuntimeException $e) {
	    if ($e->getCode() !== FortiGate::NO_ANSWER)
		throw new \RuntimeException($e->getMessage() . (str_contains($e->getMessage(), 'status 403') ? ' (an upgrade needs the super_admin profile)' : ''));
	    $result['confirmed'] = false;
	    $r = null;
	}
	if (is_array($r) && strtolower((string)($r['status'] ?? '')) === 'error')
	    throw new \RuntimeException('the firewall refused the upgrade: ' . mb_substr(\util\Expression::toText($r['error'] ?? $r['message'] ?? 'no reason given'), 0, 300));
	$result['started'] = true;
	return [ $result, "{$host}: upgrade from {$current} to {$to} started" . ($result['confirmed'] ? '' : ' (the connection was lost before the answer: Wait tells whether it was)') ];
    }

    //resume_at is empty at a new visit (nor kept when it ends): `waiting` = { from, until (ms), seen: what the log last said }
    private function waitFor($version, $members) {
	if ($members !== '' && !ctype_digit($members))
	    throw new \RuntimeException('HA members: not a number');
	$now = (int)(microtime(true) * 1000);
	if (!($this->resume_at instanceof \MongoDB\BSON\UTCDateTime) || !is_array($this->waiting))
	    $this->waiting = [ 'from' => $now, 'until' => $now + max(1, min(self::MAX_WAIT, (int)$this->cfg('waitMinutes', 45))) * 60000, 'seen' => '' ];
	$waiting = $this->waiting;
	$count = 0;
	try {
	    [ $host, $current ] = $this->installed();
	    $seen = "{$host} runs {$current}";
	    if ($current === $version) {
		$count = $this->haMembers();
		if ($count >= (int)$members) {
		    $this->resume_at = $this->waiting = null;
		    return [ [ 'hostname' => $host, 'current' => $current, 'ha_members' => $count, 'minutes' => round(($now - $waiting['from']) / 60000, 1) ], $seen . ($count ? ", {$count} HA members" : '') ];
		}
		$seen .= ", {$count} of {$members} HA members";
	    }
	} catch (\RuntimeException $e) {
	    $seen = $e->getMessage();
	}
	if ($now >= $waiting['until']) {
	    $this->resume_at = $this->waiting = null;
	    throw new \RuntimeException("not on {$version} after " . round(($now - $waiting['from']) / 60000) . " minutes: {$seen}");
	}
	if ($seen !== $waiting['seen'])
	    $this->exec->log($this->wfid, static::$label . ": waiting for {$version}: {$seen}");
	$this->waiting = [ 'seen' => $seen ] + $waiting;
	$this->resume_at = new \MongoDB\BSON\UTCDateTime(min($now + self::CHECK_EVERY * 1000, $waiting['until']));
	return [ self::SLEEP, '' ];
    }

    // ------------------------------------------------------------------------------------
    //the firewall

    //[ hostname, the version it runs ]
    private function installed() {
	$d = $this->fgt->request('GET', '/api/v2/monitor/system/status', [], null, true);
	return [ (string)($d['results']['hostname'] ?? $d['serial'] ?? 'the firewall'), self::version($d['version'] ?? '', 'the firewall\'s answer') ];
    }

    //[ hostname, the version it runs, the versions FortiGuard offers: [ version => { version, build, id, maturity } ] ]
    private function firmware() {
	[ $host, $current ] = $this->installed();
	$r = $this->fgt->request('GET', '/api/v2/monitor/system/firmware');
	$offered = [];
	foreach((array)($r['available'] ?? []) as $a) {
	    $v = is_array($a) ? self::versionOf($a) : null;
	    if ($v !== null && (!isset($offered[$v]) || (int)($a['build'] ?? 0) > (int)$offered[$v]['build']))
		$offered[$v] = [ 'version' => $v, 'build' => isset($a['build']) ? (int)$a['build'] : null, 'id' => isset($a['id']) ? (string)$a['id'] : null, 'maturity' => $a['maturity'] ?? null ];
	}
	uksort($offered, fn($a, $b) => version_compare($b, $a));
	return [ $host, $current, $offered ];
    }

    private function upgradePaths() {
	$r = $this->fgt->request('GET', '/api/v2/monitor/system/firmware/upgrade-paths');
	if (!is_array($r) || !$r)
	    throw new \RuntimeException('the firewall gives no upgrade paths (is it connected to FortiGuard?)');
	return $r;
    }

    //0: no cluster (or it does not say)
    private function haMembers() {
	try {
	    $r = $this->fgt->request('GET', '/api/v2/monitor/system/ha-peer');
	} catch (\RuntimeException $e) {
	    if ($e->getCode() === FortiGate::NO_ANSWER)
		throw $e;
	    return 0;
	}
	return is_array($r) && array_is_list($r) ? count($r) : 0;
    }

    // ------------------------------------------------------------------------------------
    //versions, as `major.minor.patch`

    //of a text (v7.4.8, 7.4.8 build 2795) or an object with one ({{ path.steps[0] }}); \RuntimeException when there is none
    public static function version($value, $label) {
	$text = trim(\util\Expression::toText(is_array($value) ? ($value['version'] ?? '') : $value));
	if (!preg_match('/^v?(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?![\d.])/i', $text, $m))
	    throw new \RuntimeException($label . ($text === '' ? ': empty (a FortiOS version is expected, e.g. 7.4.8)' : ': not a FortiOS version (e.g. 7.4.8): `' . mb_substr($text, 0, 60) . '`'));
	return (int)$m[1] . '.' . (int)$m[2] . '.' . (int)$m[3];
    }

    //of FortiOS's { major, minor, patch } (else its `version`); null: none
    private static function versionOf(array $a) {
	if (isset($a['major'], $a['minor'], $a['patch']))
	    return (int)$a['major'] . '.' . (int)$a['minor'] . '.' . (int)$a['patch'];
	return preg_match('/^v?(\d+\.\d+\.\d+)/i', (string)($a['version'] ?? ''), $m) ? $m[1] : null;
    }

    private static function branch($version) {
	return substr($version, 0, strrpos($version, '.') + 1);
    }

    private static function newer(array $offered, $current) {
	return array_filter($offered, fn($v) => version_compare($v, $current, '>'), ARRAY_FILTER_USE_KEY);
    }

    //the first of $newer (the newest first), of branch $branch
    private static function latest(array $newer, $branch = '') {
	foreach(array_keys($newer) as $v)
	    if ($branch === '' || str_starts_with($v, $branch))
		return $v;
	return null;
    }

    //the versions to install to get from $from to $to by FortiOS's table $table ([ { from: { major, minor, patch }, to } ]), the fewest, never past $to; null: no way
    public static function pathOf(array $table, $from, $to) {
	$next = [];
	foreach($table as $row) {
	    $a = is_array($row['from'] ?? null) ? self::versionOf($row['from']) : null;
	    $b = is_array($row['to'] ?? null) ? self::versionOf($row['to']) : null;
	    if ($a !== null && $b !== null && version_compare($b, $a, '>') && version_compare($b, $to, '<='))
		$next[$a][$b] = true;
	}
	$paths = [ $from => [] ];
	$queue = [ $from ];
	while ($queue) {
	    $at = array_shift($queue);
	    if ($at === $to)
		return $paths[$at];
	    foreach(array_keys($next[$at] ?? []) as $v) {
		if (!isset($paths[$v])) {
		    $paths[$v] = array_merge($paths[$at], [ $v ]);
		    $queue[] = $v;
		}
	    }
	}
	return null;
    }
}
