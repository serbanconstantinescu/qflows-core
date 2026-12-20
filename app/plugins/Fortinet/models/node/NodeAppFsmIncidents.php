<?php

/*
    CLD: 2026-12-20T12:00:00+02:00: FortiSIEM Incidents - the incidents of FortiSIEM's rules (the JSON incident API, FortiSIEM 6.3+). Operations (setting `operation`):
	search    the incidents of a time range (by last seen), active or cleared, of a severity and worse, rule types, a text, organizations; newest first (POST pub/incident,
	          500 a page; status on the server, the other filters here)
	get       one incident, by its id
	events    the events that triggered it (GET pub/incident/triggeringEvents)
	comment   a comment added (POST incident/external: comments)
	clear     cleared by hand (incident/external: incidentStatus 2, Manually Cleared), with a comment
	ticket    its external ticket set (POST pub/incident/update/<id>: incidentExtTicketId, -State, -Type, incidentExtUser), as a help desk would
    An incident: as FortiSIEM gives it (incidentId, incidentTitle, eventName, eventType, eventSeverity 0-10, eventSeverityCat HIGH / MEDIUM / LOW, incidentStatus 0 active, 1 auto,
    2 manually, 3 system cleared, incidentFirstSeen / incidentLastSeen in ms, incidentSrc, incidentTarget, customer, ...), plus status (its name), firstSeen / lastSeen (ISO 8601)
*/

namespace plugins\Fortinet\models\node;

class NodeAppFsmIncidents extends NodeAppFortiSiem {
    public static $name = 'fsm-incidents';
    public static $label = 'FortiSIEM Incidents';
    public static $icon = 'bi-exclamation-octagon';
    public static $defaultOperation = 'search';
    public static $defaultVariable = 'incidents';

    const OPERATIONS = [
	'search' => 'Search incidents',
	'get' => 'Get an incident',
	'events' => 'Triggering events',
	'comment' => 'Add a comment',
	'clear' => 'Clear an incident',
	'ticket' => 'Set the external ticket',
    ];
    //the operations that change something; the others only read (an AI step's tools: the read ones ticked by default, util\agent\Tools)
    const WRITES = [ 'comment', 'clear', 'ticket' ];
    const LISTS = [ 'search', 'events' ];
    //incidentStatus
    const STATUS = [ 0 => 'active', 1 => 'auto cleared', 2 => 'manually cleared', 3 => 'system cleared' ];
    const STATUSES = [ 'active' => 'Active', 'cleared' => 'Cleared', 'all' => 'All' ];
    const TICKET_STATES = [ '' => '(unchanged)', 'New' => 'New', 'Assigned' => 'Assigned', 'In Progress' => 'In Progress', 'Closed' => 'Closed' ];
    //the fields asked for (FortiSIEM's incident attributes list)
    const FIELDS = [ 'incidentId', 'incidentTitle', 'eventName', 'eventType', 'eventSeverity', 'eventSeverityCat', 'incidentStatus', 'incidentFirstSeen', 'incidentLastSeen',
	'incidentSrc', 'incidentTarget', 'incidentDetail', 'incidentRptIp', 'incidentRptDevName', 'incidentComments', 'customer', 'count', 'incidentClearedReason',
	'incidentClearedTime', 'incidentClearedUser', 'incidentExtUser', 'incidentExtTicketId', 'incidentExtTicketState', 'incidentExtTicketType', 'incidentReso',
	'phIncidentCategory', 'phSubIncidentCategory', 'attackTechnique', 'attackTactic' ];
    const PAGE = 500;
    const MAX_PAGES = 40;
    const MAX_EVENTS = 1000;

    //the settings that choose incidents, shared with the trigger (NodeTriggerFortiSiemIncident): $ops null: always shown
    public static function filterFields($ops = null) {
	$f = fn($key, $label, $more) => array_merge([ 'key' => $key, 'type' => 'text', 'label' => $label, 'default' => '' ], $ops !== null ? [ 'ops' => $ops ] : [], $more);
	return [
	    $f('minSeverity', 'Severity and worse', [ 'type' => 'number', 'help' => '0 to 10 (9-10 HIGH, 5-8 MEDIUM); empty: every severity',
		'validate' => [ [ 'inRange', 'lower' => 0, 'upper' => 10, 'skipEmpty' => true, 'message' => 'from 0 to 10' ] ], 'ui' => [ 'width' => 6, 'step' => 1 ] ]),
	    $f('eventTypes', 'Rule types', [ 'help' => 'Event types of the rules, separated by commas, e.g. PH_RULE_SNMP_DOWN; empty: every rule', 'ui' => [ 'expression' => true, 'width' => 6 ] ]),
	    $f('contains', 'Containing', [ 'help' => 'A text in the incident\'s title, rule name, source or target (any case)', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    $f('organizations', 'Organizations', [ 'help' => 'Service Provider: their names, separated by commas; empty: every one', 'ui' => [ 'expression' => true, 'width' => 6, 'advanced' => true ] ]),
	];
    }

    protected static function operationFields() {
	$one = [ 'get', 'events', 'comment', 'clear', 'ticket' ];
	return array_merge([
	    self::field('status', 'Status', [ 'search' ], [ 'type' => 'select', 'default' => 'active', 'choices' => self::STATUSES, 'ui' => [ 'width' => 6 ] ]),
	], self::filterFields([ 'search' ]), [
	    self::field('since', 'From', [ 'search' ], [ 'help' => 'Last seen from: a date / time, or e.g. -1 hour, yesterday; empty: the last 24 hours',
		'ui' => [ 'expression' => 'text', 'width' => 6, 'newRow' => true, 'placeholder' => '-24 hours' ] ]),
	    self::field('until', 'To', [ 'search' ], [ 'help' => 'Empty: now', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('incidentId', 'Incident', $one, [ 'required' => true, 'help' => 'Its id (Search incidents, or a FortiSIEM trigger: {{ incident.incidentId }})', 'ui' => [ 'expression' => 'text' ] ]),
	    self::field('comment', 'Comment', [ 'comment', 'clear' ], [ 'type' => 'textarea', 'help' => 'Required to add a comment', 'ui' => [ 'rows' => 2, 'expression' => true ] ]),
	    self::field('ticketId', 'Ticket', [ 'ticket' ], [ 'required' => true, 'help' => 'Its id in the help desk', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('ticketState', 'Ticket state', [ 'ticket' ], [ 'type' => 'select', 'choices' => self::TICKET_STATES, 'ui' => [ 'width' => 6 ] ]),
	    self::field('ticketType', 'Ticket type', [ 'ticket' ], [ 'help' => 'e.g. Low, Medium, High; empty: unchanged', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	    self::field('ticketUser', 'Assigned to', [ 'ticket' ], [ 'help' => 'The help desk user; empty: unchanged', 'ui' => [ 'expression' => 'text', 'width' => 6 ] ]),
	]);
    }

    // ------------------------------------------------------------------------------------
    //incidents

    //an incident with its status's name and its times as ISO 8601
    public static function shaped(array $i) {
	$s = $i['incidentStatus'] ?? null;
	return $i + [ 'status' => is_numeric($s) ? (self::STATUS[(int)$s] ?? "status {$s}") : '', 'firstSeen' => \plugins\Fortinet\util\FortiSiem::iso($i['incidentFirstSeen'] ?? null),
	    'lastSeen' => \plugins\Fortinet\util\FortiSiem::iso($i['incidentLastSeen'] ?? null) ];
    }

    //the incidents' filters of the settings as a test of one incident: $v: minSeverity, eventTypes, contains, organizations
    public static function matcher(array $v) {
	$min = isset($v['minSeverity']) && $v['minSeverity'] !== '' && $v['minSeverity'] !== null ? (int)$v['minSeverity'] : null;
	$types = array_map('strtolower', \models\wf\WfNode::textList($v['eventTypes'] ?? ''));
	$orgs = array_map('mb_strtolower', \models\wf\WfNode::textList($v['organizations'] ?? ''));
	$text = mb_strtolower(trim(\util\Expression::toText($v['contains'] ?? '')));
	return function(array $i) use ($min, $types, $orgs, $text) {
	    if ($min !== null && (int)($i['eventSeverity'] ?? 0) < $min)
		return false;
	    if ($types && !in_array(strtolower((string)($i['eventType'] ?? '')), $types, true))
		return false;
	    if ($orgs && !in_array(mb_strtolower((string)($i['customer'] ?? '')), $orgs, true))
		return false;
	    if ($text !== '') {
		$all = mb_strtolower(implode(' ', array_map(fn($k) => is_scalar($i[$k] ?? null) ? (string)$i[$k] : '', [ 'incidentTitle', 'eventName', 'incidentSrc', 'incidentTarget', 'incidentRptDevName', 'incidentRptIp' ])));
		if (!str_contains($all, $text))
		    return false;
	    }
	    return true;
	};
    }

    //the incidents' filters on FortiSIEM's side of a status choice (active / cleared / all)
    public static function statusFilter($status) {
	return match((string)$status) { 'active' => [ 'status' => [ 0 ] ], 'cleared' => [ 'status' => [ 1, 2, 3 ] ], default => [] };
    }

    //a page of incidents (POST pub/incident): [ the incidents, FortiSIEM's total ]
    public static function page($fsm, array $filters, $from, $to, $start, $size, $orderBy = 'incidentLastSeen', $descending = true, array $extra = []) {
	$body = array_replace([ 'filters' => (object)$filters, 'start' => (int)$start, 'size' => (int)$size, 'orderBy' => $orderBy, 'descending' => (bool)$descending, 'fields' => self::FIELDS ],
	    $from !== null ? [ 'timeFrom' => (int)$from, 'timeTo' => (int)$to ] : [], $extra);
	$d = $fsm->request('POST', '/phoenix/rest/pub/incident', [], $body);
	if (!is_array($d))
	    throw new \RuntimeException('the answer is not FortiSIEM\'s incidents (is the address right? FortiSIEM 6.3 or later?)');
	$list = $d['data'] ?? $d['pagination']['data'] ?? (array_is_list($d) ? $d : []);
	$total = $d['total'] ?? $d['pagination']['total'] ?? null;
	return [ array_values(array_filter((array)$list, 'is_array')), is_numeric($total) ? (int)$total : null ];
    }

    //"#114780 HIGH (10) SNMP service down on wk5794 [Super]"
    public static function describe(array $i) {
	return '#' . ($i['incidentId'] ?? '?') . ' ' . ($i['eventSeverityCat'] ?? '') . ' (' . ($i['eventSeverity'] ?? '?') . ') '
	    . mb_substr((string)($i['incidentTitle'] ?? $i['eventName'] ?? ''), 0, 200) . (isset($i['customer']) && $i['customer'] !== '' ? " [{$i['customer']}]" : '');
    }

    protected function runOperation($operation, \Closure $text, \Closure $value) {
	if ($operation === 'search') {
	    $to = $text('until') === '' ? (int)floor(microtime(true) * 1000) : \plugins\Fortinet\util\FortiSiem::ms($text('until'), 'To');
	    $from = \plugins\Fortinet\util\FortiSiem::ms($text('since') === '' ? '-24 hours' : $text('since'), 'From');
	    if ($from > $to)
		throw new \RuntimeException('From is after To');
	    $match = self::matcher([ 'minSeverity' => $this->cfg('minSeverity', ''), 'eventTypes' => $value('eventTypes'), 'contains' => $text('contains'), 'organizations' => $value('organizations') ]);
	    $filters = self::statusFilter($this->cfg('status', 'active'));
	    $max = $this->maxItems();
	    $found = [];
	    $more = false;
	    for($p = 0, $start = 0; $p < self::MAX_PAGES; $p++, $start += self::PAGE) {
		[ $list, $total ] = self::page($this->fsm, $filters, $from, $to, $start, self::PAGE, 'incidentLastSeen', true, $this->extraParams());
		foreach($list as $i)
		    if ($match($i))
			$found[] = self::shaped($i);
		$more = count($list) >= self::PAGE && ($total === null || $start + count($list) < $total);
		if (!$more || count($found) > $max)
		    break;
	    }
	    $r = $this->listResult($found, 'incident');
	    //more matches may wait in pages not read
	    if ($more && !$r[0]['truncated']) {
		$r[0]['truncated'] = true;
		$r[1] .= ' (more not read)';
	    }
	    return $r;
	}

	$id = self::id($value('incidentId'), 'Incident', 'incidentId');
	switch($operation) {
	    case 'get':
		[ $list ] = self::page($this->fsm, [ 'incidentId' => [ (int)$id ] ], null, null, 0, 1, 'incidentLastSeen', true, $this->extraParams());
		if (!$list)
		    throw new \RuntimeException("no incident {$id}");
		return [ self::shaped($list[0]), self::describe($list[0]) ];
	    case 'events':
		$d = $this->get('/phoenix/rest/pub/incident/triggeringEvents', [ 'incidentId' => $id, 'size' => min(self::MAX_EVENTS, $this->maxItems()) ]);
		$events = is_array($d) ? ($d['data'] ?? (array_is_list($d) ? $d : [])) : [];
		return $this->listResult(array_map(fn($e) => is_array($e) ? $e + [ 'receivedAt' => \plugins\Fortinet\util\FortiSiem::iso($e['receiveTime'] ?? null) ] : $e, $events), 'event');
	    case 'comment':
		$comment = trim(\util\Expression::toText($value('comment')));
		if ($comment === '')
		    throw new \RuntimeException('Comment: empty');
		$this->post('/phoenix/rest/incident/external', [ 'incidentId' => $id, 'comments' => $comment ]);
		return [ [ 'incidentId' => $id, 'comments' => $comment ], "comment added to incident {$id}" ];
	    case 'clear':
		$comment = trim(\util\Expression::toText($value('comment')));
		$this->post('/phoenix/rest/incident/external', [ 'incidentId' => $id, 'incidentStatus' => '2' ] + ($comment !== '' ? [ 'comments' => $comment ] : []));
		return [ [ 'incidentId' => $id, 'incidentStatus' => 2, 'status' => self::STATUS[2] ], "incident {$id} cleared" ];
	    case 'ticket':
		$ticket = trim(\util\Expression::toText($value('ticketId')));
		if ($ticket === '' || mb_strlen($ticket) > 255)
		    throw new \RuntimeException('Ticket: ' . ($ticket === '' ? 'empty' : 'longer than 255 characters'));
		$body = [ 'incidentExtTicketId' => $ticket ];
		$state = (string)$this->cfg('ticketState', '');
		if ($state !== '' && isset(self::TICKET_STATES[$state]))
		    $body['incidentExtTicketState'] = $state;
		foreach([ 'ticketType' => 'incidentExtTicketType', 'ticketUser' => 'incidentExtUser' ] as $k => $f) {
		    $t = trim(\util\Expression::toText($value($k)));
		    if ($t !== '')
			$body[$f] = $t;
		}
		if ($state === 'Closed')
		    $body['incidentExtClearedTime'] = (int)floor(microtime(true) * 1000);
		$this->post("/phoenix/rest/pub/incident/update/{$id}", $body);
		return [ [ 'incidentId' => $id ] + $body, "incident {$id}: ticket {$ticket}" . ($state !== '' ? " ({$state})" : '') ];
	}
	throw new \RuntimeException("unknown operation `{$operation}`");
    }
}
