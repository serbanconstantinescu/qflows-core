<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: FortiSIEM Events - an event search (FortiSIEM's asynchronous query: POST query/eventQuery with the query's XML gives its id, GET query/progress/<id>
    until 100, GET query/events/<id>/<begin>/<end> in pages of 1000, while the step's timeout lasts). Operations (setting `operation`):
	search   the events matching Conditions in a time range: the columns asked (Columns), newest first
	count    how many match (the results' totalCount)
    Conditions: FortiSIEM's filter syntax, as in its Analytics search, e.g. srcIpAddr = 10.1.1.5 AND eventType CONTAIN "Logon". An event: its id, eventType, receiveTime, custId, ...
    as FortiSIEM gives them, and the columns by attribute name ({{ e.srcIpAddr }}); receivedAt: receiveTime as ISO 8601
*/

namespace plugins\Fortinet\models\node;

class NodeAppFsmEvents extends NodeAppFortiSiem {
    public static $name = 'fsm-events';
    public static $label = 'FortiSIEM Events';
    public static $icon = 'bi-search';
    public static $defaultOperation = 'search';
    public static $defaultVariable = 'events';

    const OPERATIONS = [
	'search' => 'Search events',
	'count' => 'Count events',
    ];
    const WRITES = [];
    const LISTS = [ 'search' ];
    const COLUMNS = 'phRecvTime,eventType,eventName,eventSeverity,reptDevIpAddr,reptDevName,srcIpAddr,destIpAddr,destIpPort,user,hostName,rawEventMsg';
    const CHUNK = 1000;
    const POLL_MS = 1000;

    protected static function operationFields() {
	$both = [ 'search', 'count' ];
	return [
	    self::field('conditions', 'Conditions', $both, [ 'type' => 'textarea', 'required' => true,
		'help' => 'FortiSIEM\'s filter, as in Analytics, e.g. srcIpAddr = 10.1.1.5 AND eventType CONTAIN "Logon"', 'ui' => [ 'rows' => 2, 'expression' => true, 'code' => true ] ]),
	    self::field('since', 'From', $both, [ 'help' => 'A date / time, or e.g. -1 hour, yesterday; empty: the last hour', 'ui' => [ 'expression' => 'text', 'width' => 6, 'placeholder' => '-1 hour' ] ]),
	    self::field('until', 'To', $both, [ 'help' => 'Empty: now', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('columns', 'Columns', [ 'search' ], [ 'default' => self::COLUMNS, 'help' => 'Event attributes, separated by commas', 'ui' => [ 'expression' => 'text' ] ]),
	    self::field('orgIds', 'Organizations', $both, [ 'help' => 'Service Provider: their ids, separated by commas; empty: every organization the user sees', 'ui' => [ 'expression' => 'text', 'advanced' => true ] ]),
	];
    }

    //an XML text
    protected static function x($s) {
	return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    //the query's XML: the conditions, the columns (attribute names), the time range (s), the organizations' ids (none: all)
    public static function queryXml($conditions, array $columns, $from, $to, array $orgIds = []) {
	$scope = $orgIds ? '<Include>' . self::x(implode(',', $orgIds)) . '</Include>' : '<Include all="true"/>';
	return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
	    . '<Reports><Report baseline="" rsSync="">'
	    . '<Name>qflows event search</Name><Description>qflows event search</Description>'
	    . '<CustomerScope groupByEachCustomer="true">' . $scope . '<Exclude/></CustomerScope>'
	    . '<SelectClause><AttrList>' . self::x(implode(',', $columns)) . '</AttrList></SelectClause>'
	    . '<OrderByClause><AttrList>phRecvTime DESC</AttrList></OrderByClause>'
	    . '<PatternClause><SubPattern id="1" name="Filter"><SingleEvtConstr>' . self::x($conditions) . '</SingleEvtConstr></SubPattern></PatternClause>'
	    . '<ReportInterval><Low>' . intdiv((int)$from, 1000) . '</Low><High>' . intdiv((int)$to, 1000) . '</High></ReportInterval>'
	    . '</Report></Reports>';
    }

    //an error in an XML answer (<error code="..."> not 0): its text, else null
    public static function xmlError($tree) {
	foreach(\plugins\Fortinet\util\FortiSiem::find($tree, 'error') as $e) {
	    $code = is_array($e) ? ($e['@code'] ?? null) : null;
	    if ($code !== null && (string)$code !== '0')
		return "error {$code}" . (is_array($e) && ($d = trim(\util\Expression::toText($e['description'] ?? $e['#text'] ?? ''))) !== '' ? ": {$d}" : '');
	}
	return null;
    }

    //the events of a results page: [ events, totalCount or null ]
    public static function events($tree) {
	$F = \plugins\Fortinet\util\FortiSiem::class;
	$total = null;
	array_walk_recursive($tree, function($v, $k) use (&$total) {
	    if ($k === '@totalCount' && is_numeric($v) && $total === null)
		$total = (int)$v;
	});
	$events = [];
	foreach($F::find($tree, 'event') as $e) {
	    if (!is_array($e))
		continue;
	    $item = [];
	    foreach($e as $k => $v)
		if ($k !== 'attributes' && !is_array($v))
		    $item[ltrim((string)$k, '@')] = $v;
	    foreach(\util\Xml::children($e['attributes'] ?? null, 'attribute') as $a)
		if (is_array($a) && isset($a['@name']))
		    $item[(string)$a['@name']] = $a['#text'] ?? '';
	    if (isset($item['receiveTime']))
		$item['receivedAt'] = $F::iso($item['receiveTime']);
	    $events[] = $item;
	}
	return [ $events, $total ];
    }

    //runs the query: [ the events (up to $max; 0: none read), the total ]
    protected function query($xml, $max) {
	$id = $this->fsm->request('POST', '/phoenix/rest/query/eventQuery', [], $xml);
	if (is_array($id))
	    throw new \RuntimeException('the query was refused: ' . (self::xmlError($id) ?? 'no query id in the answer'));
	$id = trim((string)$id);
	if (!preg_match('/^[\w.,-]{1,128}$/', $id))
	    throw new \RuntimeException('the query was refused: ' . mb_substr($id, 0, 200));
	while(true) {
	    $p = $this->fsm->request('GET', "/phoenix/rest/query/progress/{$id}");
	    if (is_array($p))
		throw new \RuntimeException('the query failed: ' . (self::xmlError($p) ?? 'no progress in the answer'));
	    if ((int)trim((string)$p) >= 100)
		break;
	    if ($this->fsm->left() < 2)
		throw new \RuntimeException('the query did not finish within the step\'s timeout (at ' . (int)$p . '%)');
	    usleep(self::POLL_MS * 1000);
	}
	$events = [];
	$total = null;
	$begin = 0;
	do {
	    $end = $max > 0 ? min($begin + self::CHUNK, $max) : 1;
	    $page = $this->fsm->request('GET', "/phoenix/rest/query/events/{$id}/{$begin}/{$end}");
	    if (($error = self::xmlError($page)) !== null)
		throw new \RuntimeException("the results: {$error}");
	    [ $list, $t ] = self::events($page);
	    $total = $total ?? $t;
	    if ($max > 0)
		array_push($events, ...$list);
	    //a page not full: the last
	    $full = count($list) >= $end - $begin;
	    $begin = $end;
	} while($max > 0 && $full && $begin < $max && ($total === null || $begin < $total));
	return [ array_slice($events, 0, max(0, $max)), $total ?? count($events) ];
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	$F = \plugins\Fortinet\util\FortiSiem::class;
	$conditions = trim(\util\Expression::toText($value('conditions')));
	if ($conditions === '')
	    throw new \RuntimeException('Conditions: empty');
	$to = $text('until') === '' ? (int)floor(microtime(true) * 1000) : $F::ms($text('until'), 'To');
	$from = $F::ms($text('since') === '' ? '-1 hour' : $text('since'), 'From');
	if ($from > $to)
	    throw new \RuntimeException('From is after To');
	$columns = array_values(array_unique(array_filter(array_map('trim', explode(',', $text('columns') === '' ? self::COLUMNS : $text('columns'))), fn($c) => $c !== '')));
	foreach($columns as $c)
	    if (!preg_match('/^[A-Za-z_][\w.]{0,63}$/', $c))
		throw new \RuntimeException("Columns: not an attribute name: `" . mb_substr($c, 0, 64) . '`');
	$orgs = $text('orgIds') === '' ? [] : self::ids($text('orgIds'), 'Organizations');
	$xml = self::queryXml($conditions, $operation === 'count' ? [ 'phRecvTime' ] : $columns, $from, $to, $orgs);
	if ($operation === 'count') {
	    [ , $total ] = $this->query($xml, 0);
	    return [ [ 'count' => $total ], \util\Format::plural($total, 'event') ];
	}
	$max = $this->maxItems();
	[ $events, $total ] = $this->query($xml, $max + 1);
	return $this->listResult($events, 'event', max($total, count($events)));
    }
}
