<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: FortiSIEM Watch lists - FortiSIEM's watch lists (groups of values its rules add to and match: IPs, users, hashes, ...; FortiSIEM 6.3+). The API answers
    { response, status: Success | Failed }: the result is `response`. Operations (setting `operation`):
	list     the watch lists, with their entries (GET watchlist/all)
	get      one, by its id (GET watchlist/<id>)
	lookup   the watch lists holding a value (GET watchlist/value?entryValue=)
	add      values added to a watch list (POST watchlist/addTo?watchlistId=: one entry each, with a description and an age out)
	remove   values taken out of a watch list (its entries of those values: POST watchlist/entry/delete; a value not in it: fine)
	state    values' entries enabled or disabled (POST watchlist/entry/active?watchlistId=&value=&state=)
    An entry: { id, entryValue, state Enabled / Disabled, description, ageOut, count, firstSeen, lastSeen, expiredTime (ms), triggeringRules, ... }
*/

namespace plugins\Fortinet\models\node;

class NodeAppFsmWatchlists extends NodeAppFortiSiem {
    public static $name = 'fsm-watchlists';
    public static $label = 'FortiSIEM Watch lists';
    public static $icon = 'bi-eye';
    public static $defaultOperation = 'add';
    public static $defaultVariable = 'watchlist';

    const OPERATIONS = [
	'list' => 'List watch lists',
	'get' => 'Get a watch list',
	'lookup' => 'Find a value',
	'add' => 'Add values',
	'remove' => 'Remove values',
	'state' => 'Enable or disable values',
    ];
    const WRITES = [ 'add', 'remove', 'state' ];
    const LISTS = [ 'list', 'lookup' ];
    const STATES = [ 'enable' => 'Enable', 'disable' => 'Disable' ];
    const MAX_VALUES = 1000;

    protected static function operationFields() {
	return [
	    self::field('watchlistId', 'Watch list', [ 'get', 'add', 'remove', 'state' ], [ 'required' => true, 'help' => 'Its id (List watch lists)', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('values', 'Values', [ 'add', 'remove', 'state' ], [ 'type' => 'textarea', 'required' => true, 'help' => 'A list, or separated by commas / lines (IPs, users, domains, hashes, ...)',
		'ui' => [ 'rows' => 2, 'expression' => true ] ]),
	    self::field('value', 'Value', [ 'lookup' ], [ 'required' => true, 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('description', 'Description', [ 'add' ], [ 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('ageOut', 'Age out', [ 'add' ], [ 'default' => '1w', 'help' => 'How long an entry stays: e.g. 1h, 1d, 1w; empty: the watch list\'s', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('enabled', 'Make them', [ 'state' ], [ 'type' => 'select', 'default' => 'disable', 'choices' => self::STATES, 'ui' => [ 'width' => 6 ] ]),
	];
    }

    //the values setting: texts (a list, objects with entryValue / value, or separated by commas / lines)
    protected static function values($value) {
	$list = \models\wf\WfNode::textList($value, [ 'entryValue', 'value', 'ip', 'name' ]);
	if (!$list)
	    throw new \RuntimeException('Values: none given');
	if (count($list) > self::MAX_VALUES)
	    throw new \RuntimeException('Values: more than ' . self::MAX_VALUES);
	foreach($list as $v)
	    if (mb_strlen($v) > 1024)
		throw new \RuntimeException('Values: one is longer than 1024 characters');
	return $list;
    }

    //FortiSIEM's `response`
    protected static function response($d) {
	return is_array($d) && array_key_exists('response', $d) ? $d['response'] : $d;
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	switch($operation) {
	    case 'list':
		$lists = (array)self::response($this->get('/phoenix/rest/watchlist/all'));
		return $this->listResult(array_is_list($lists) ? $lists : [ $lists ], 'watch list');
	    case 'lookup':
		$v = $text('value');
		if ($v === '')
		    throw new \RuntimeException('Value: empty');
		$d = $this->fsm->request('GET', '/phoenix/rest/watchlist/value', array_replace([ 'entryValue' => $v ], $this->extraParams()));
		$lists = self::response($d);
		return $this->listResult(is_array($lists) ? (array_is_list($lists) ? $lists : [ $lists ]) : [], 'watch list');
	}
	$id = self::id($value('watchlistId'), 'Watch list');
	switch($operation) {
	    case 'get':
		$r = self::response($this->get("/phoenix/rest/watchlist/{$id}"));
		$wl = is_array($r) && array_is_list($r) ? ($r[0] ?? null) : $r;
		if (!is_array($wl))
		    throw new \RuntimeException("no watch list {$id}");
		return [ $wl, ($wl['displayName'] ?? "watch list {$id}") . ': ' . \util\Format::plural(count((array)($wl['entries'] ?? [])), 'entry') ];
	    case 'add':
		$values = self::values($value('values'));
		$now = (int)floor(microtime(true) * 1000);
		$description = trim(\util\Expression::toText($value('description')));
		$age = trim(\util\Expression::toText($value('ageOut')));
		if ($age !== '' && !preg_match('/^\d{1,5}[mhdwMy]$/', $age))
		    throw new \RuntimeException("Age out: like 1h, 1d or 1w, not `" . mb_substr($age, 0, 32) . '`');
		$entries = array_map(fn($v) => array_filter([ 'entryValue' => $v, 'description' => $description, 'ageOut' => $age, 'count' => 1, 'firstSeen' => $now, 'lastSeen' => $now,
		    'inclusive' => true, 'disableAgeout' => $age === '' ? null : false, 'dataCreationType' => 'USER' ], fn($x) => $x !== '' && $x !== null), $values);
		$d = $this->fsm->request('POST', '/phoenix/rest/watchlist/addTo', [ 'watchlistId' => $id ], $entries);
		return [ [ 'watchlistId' => $id, 'values' => $values, 'count' => count($values), 'response' => self::response($d) ],
		    \util\Format::plural(count($values), 'value') . " added to watch list {$id}" ];
	    case 'remove':
		$values = self::values($value('values'));
		$r = self::response($this->fsm->request('GET', "/phoenix/rest/watchlist/{$id}"));
		$wl = is_array($r) && array_is_list($r) ? ($r[0] ?? []) : (array)$r;
		$wanted = array_fill_keys(array_map('mb_strtolower', $values), true);
		$ids = [];
		foreach((array)($wl['entries'] ?? []) as $e)
		    if (is_array($e) && isset($e['id']) && isset($wanted[mb_strtolower((string)($e['entryValue'] ?? ''))]))
			$ids[] = (int)$e['id'];
		if (!$ids)
		    return [ [ 'watchlistId' => $id, 'removed' => [], 'count' => 0 ], "none of the values in watch list {$id}" ];
		$d = $this->fsm->request('POST', '/phoenix/rest/watchlist/entry/delete', [], $ids);
		return [ [ 'watchlistId' => $id, 'removed' => $ids, 'count' => count($ids), 'response' => self::response($d) ], \util\Format::plural(count($ids), 'entry') . " removed from watch list {$id}" ];
	    case 'state':
		$values = self::values($value('values'));
		$on = (string)$this->cfg('enabled', 'disable') === 'enable';
		$entries = [];
		foreach($values as $v)
		    $entries[] = self::response($this->fsm->request('POST', '/phoenix/rest/watchlist/entry/active', [ 'watchlistId' => $id, 'value' => $v, 'state' => $on ? 'true' : 'false' ]));
		return [ [ 'watchlistId' => $id, 'entries' => $entries, 'count' => count($entries) ], \util\Format::plural(count($entries), 'entry') . ($on ? ' enabled' : ' disabled') . " in watch list {$id}" ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }
}
