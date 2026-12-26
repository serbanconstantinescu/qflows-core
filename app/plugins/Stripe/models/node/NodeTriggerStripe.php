<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: Stripe event - starts the workflow when something happens in the Stripe account: a payment succeeded or failed, a checkout completed, an invoice
    paid, a subscription changed, a dispute opened, ... How events are noticed (setting Receive):
	webhook  Stripe posts each event to the step's address /trigger/stripe/<token> (triggers/stripe.php), signed. Connect (on): publishing the workflow makes the webhook
	         endpoint in Stripe with the events chosen (or changes it), unpublishing deletes it: onPublish / onUnpublish (WorkflowController). Stripe gives the signing secret only
	         when the endpoint is made: it is kept, encrypted, in models\TriggerState (data.endpoint: { id, secret, credential, account }); without it the endpoint is made again.
	         Connect off: an endpoint made in Stripe's Dashboard, its secret in Signing secret
	poll     the step reads the account's events on its schedule (models\wf\WfSchedule; util\Scheduler runs runScheduled): for an installation Stripe cannot reach. TriggerState:
	         { floor, since (Unix time), seen: [ [ event id, created ] ] }, locked during a check. The first check after publishing only notes where it starts; at most MAX_RUNS
	         runs per check (the others: the next one). Stripe keeps events 30 days
    A connected account (the credential's): webhooks through an endpoint of the platform for connected accounts (connect), only that account's events taken; polling as the account.
    The variable: { id, type, created, livemode, account, object (what the event is about, as Stripe gives it), previous (an update: the values before), api_version, received_at }.
    Each event starts one run, also when Stripe delivers it again
*/

namespace plugins\Stripe\models\node;

use plugins\Stripe\util\Stripe;

class NodeTriggerStripe extends \models\wf\WfNode {
    //static data/structure
    public static $type = 'trigger';
    public static $name = 'stripe';
    public static $label = 'Stripe event';
    public static $icon = 'bi-stripe';
    public static $inputs = 0;
    public static $outputs = 1;
    public static $scheduled = true;

    const RECEIVE = [ 'webhook' => 'Stripe sends each event (webhook)', 'poll' => 'Check on a schedule (polling)' ];
    const EVENTS = [
	'payment_intent.succeeded' => 'Payment succeeded',
	'payment_intent.payment_failed' => 'Payment failed',
	'payment_intent.amount_capturable_updated' => 'Payment authorized, to be captured',
	'payment_intent.canceled' => 'Payment cancelled',
	'checkout.session.completed' => 'Checkout completed',
	'checkout.session.async_payment_succeeded' => 'Checkout: a delayed payment succeeded',
	'checkout.session.async_payment_failed' => 'Checkout: a delayed payment failed',
	'checkout.session.expired' => 'Checkout expired',
	'charge.refunded' => 'Payment refunded',
	'refund.created' => 'Refund created',
	'refund.failed' => 'Refund failed',
	'charge.dispute.created' => 'Dispute opened',
	'charge.dispute.updated' => 'Dispute updated',
	'charge.dispute.closed' => 'Dispute closed',
	'radar.early_fraud_warning.created' => 'Early fraud warning',
	'customer.created' => 'Customer created',
	'customer.updated' => 'Customer updated',
	'customer.deleted' => 'Customer deleted',
	'customer.subscription.created' => 'Subscription created',
	'customer.subscription.updated' => 'Subscription updated',
	'customer.subscription.deleted' => 'Subscription ended',
	'customer.subscription.trial_will_end' => 'Trial about to end',
	'invoice.finalized' => 'Invoice finalized',
	'invoice.paid' => 'Invoice paid',
	'invoice.payment_failed' => 'Invoice payment failed',
	'invoice.payment_action_required' => 'Invoice payment needs the customer',
	'invoice.overdue' => 'Invoice overdue',
	'invoice.upcoming' => 'Invoice coming soon',
	'payment_method.attached' => 'Payment method saved',
	'product.created' => 'Product created',
	'product.updated' => 'Product updated',
	'price.created' => 'Price created',
	'price.updated' => 'Price updated',
	'payout.paid' => 'Payout paid',
	'payout.failed' => 'Payout failed',
    ];
    const EVENT = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/';
    //the types Stripe takes in one request of its events
    const TYPES_PER_REQUEST = 20;
    const MAX_RUNS = 200;
    const MAX_EVENTS = 5000;
    //seconds read again before the last event started (events may be listed a little late)
    const LAG = 120;
    const TIMEOUT = 60;

    public static function tokenData(array $node) {
	return [];
    }

    public static function initConfig() {
	$token = \models\TriggerToken::newToken('hex');
	return [ 'token' => $token, 'url' => \V::app()->createAbsoluteUrl('/trigger/stripe/' . $token) ];
    }

    public static function configSchema() {
	$webhook = [ 'key' => 'receive', 'operator' => 'eq', 'value' => 'webhook' ];
	$schedule = array_map(function($f) {
	    $f['ui'] = ($f['ui'] ?? []) + [ 'hideIf' => [ 'key' => 'receive', 'operator' => 'eq', 'value' => 'webhook' ] ];
	    return $f;
	}, \models\wf\WfSchedule::configSchema([ 'mode' => 'interval', 'every' => 5, 'every_unit' => 'minutes' ]));
	return array_merge([
	    [
		'key' => 'credential',
		'type' => 'select',
		'label' => 'Stripe credential',
		'choices' => NodeAppStripe::credentialChoices(),
		'help' => 'The account, test or live by its key',
		'required' => true,
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'receive',
		'type' => 'select',
		'label' => 'Receive',
		'required' => true,
		'default' => 'webhook',
		'choices' => self::RECEIVE,
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'url',
		'type' => 'text',
		'label' => 'Address',
		'perm:update' => 'nobody',
		'help' => 'Where Stripe sends the events; its webhook endpoint is made for you when the workflow is published (Connect)',
		'ui' => [ 'width' => 8, 'newRow' => true, 'placeholder' => 'Generating…', 'showIf' => $webhook ],
	    ],
	    [
		'key' => 'connect',
		'type' => 'switch',
		'label' => 'Connect',
		'default' => true,
		'help' => 'Make the webhook endpoint in Stripe when published, delete it when unpublished',
		'ui' => [ 'width' => 4, 'showIf' => $webhook ],
	    ],
	    [
		'key' => 'events',
		'type' => 'select',
		'label' => 'Events',
		'multiple' => true,
		'default' => [ 'checkout.session.completed' ],
		'choices' => self::EVENTS,
		'help' => 'The events that start the workflow',
		'ui' => [ 'size' => 8, 'newRow' => true ],
	    ],
	    [
		'key' => 'otherEvents',
		'type' => 'text',
		'label' => 'Other events',
		'default' => '',
		'help' => 'Stripe\'s names, separated by commas, e.g. setup_intent.succeeded, invoice.voided',
	    ],
	    [
		'key' => 'signingSecret',
		'type' => 'text',
		'label' => 'Signing secret',
		'default' => '',
		'transform' => 'trim',
		'help' => 'Only for a webhook endpoint made in Stripe\'s Dashboard (Connect off): its whsec_…',
		'ui' => [ 'type' => 'password', 'advanced' => true, 'showIf' => $webhook ],
	    ],
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Event variable',
		'required' => true,
		'default' => 'stripe',
		'help' => 'e.g. {{ stripe.type }}, {{ stripe.object.id }}, {{ stripe.object.amount_total / 100 }}',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'width' => 6, 'variableName' => 'write' ],
	    ],
	], $schedule);
    }

    public static function matches(array $cfg, \DateTimeInterface $t) {
	return ($cfg['receive'] ?? 'webhook') === 'poll' && \models\wf\WfSchedule::matches($cfg, $t);
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	$cfg = is_array($this->config) ? $this->config : [];
	$errors = [];
	if (($cfg['receive'] ?? 'webhook') === 'poll') {
	    if (($error = \models\wf\WfSchedule::validate($cfg)) !== null)
		$errors[] = $error;
	} elseif (!$this->cfg('connect', true) && trim((string)$this->cfg('signingSecret', '')) === '')
	    $errors[] = 'Stripe event: without Connect, the signing secret of the webhook endpoint made in Stripe is needed';
	$cred = (string)$this->cfg('credential', '');
	if ($cred !== '' && (!$this->workflow || empty(\models\Credential::findFor($this->workflow, $cred, 'stripe'))))
	    $errors[] = 'Stripe event: choose a Stripe credential of this project';
	foreach(self::otherEvents($cfg) as $e)
	    if (!preg_match(self::EVENT, $e))
		$errors[] = "Stripe event: Other events: not a name of an event: `{$e}`";
	if (!self::chosenEvents($cfg))
	    $errors[] = 'Stripe event: choose at least one event';
	foreach($errors as $e) {
	    $this->errors('config', $e);
	    $valid = false;
	}
	return \models\TriggerToken::checkToken($this, 'hex') && $valid;
    }

    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? 'stripe') : 'stripe';
	return \util\Validator::isIdentifier($name) ? [ $name => [ 'type' => 'object', 'info' => 'the event: { id, type, created, livemode, account, object, previous, api_version, received_at }', 'fields' => [
	    'id' => [ 'type' => 'string', 'info' => 'evt_…' ],
	    'type' => [ 'type' => 'string', 'info' => 'e.g. checkout.session.completed' ],
	    'created' => [ 'type' => 'string', 'info' => 'ISO 8601' ],
	    'livemode' => [ 'type' => 'boolean', 'info' => 'false: test data' ],
	    'account' => [ 'type' => 'string', 'info' => 'the connected account (empty: the account itself)' ],
	    'object' => [ 'type' => 'object', 'info' => 'what the event is about, as Stripe gives it (a payment, an invoice, …): id, amounts in the smallest unit, customer, metadata, …' ],
	    'previous' => [ 'type' => 'object', 'info' => 'an update: the values before it; else null' ],
	    'api_version' => [ 'type' => 'string' ],
	    'received_at' => [ 'type' => 'string', 'info' => 'ISO 8601 (added by qflows)' ],
	] ] ] : [];
    }

    protected static function otherEvents(array $cfg) {
	return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($cfg['otherEvents'] ?? ''))), fn($e) => $e !== ''));
    }

    //the events chosen: the known ones, and those named in Other events
    public static function chosenEvents(array $cfg) {
	return array_values(array_unique(array_merge(self::choicesIn($cfg, 'events', self::EVENTS), array_filter(self::otherEvents($cfg), fn($e) => preg_match(self::EVENT, $e)))));
    }

    //the step's credential of $wf, or null
    public static function credentialOf($wf, array $node) {
	return \models\Credential::findFor($wf, (string)($node['config']['credential'] ?? ''), 'stripe');
    }

    //an event's value of the variable
    public static function valueOf(array $e, $received) {
	return [ 'id' => (string)($e['id'] ?? ''), 'type' => (string)($e['type'] ?? ''), 'created' => is_numeric($e['created'] ?? null) ? gmdate('Y-m-d\TH:i:s\Z', (int)$e['created']) : '',
	    'livemode' => (bool)($e['livemode'] ?? false), 'account' => (string)($e['account'] ?? ''), 'object' => $e['data']['object'] ?? null, 'previous' => $e['data']['previous_attributes'] ?? null,
	    'api_version' => (string)($e['api_version'] ?? ''), 'received_at' => $received ];
    }

    public static function logOf(array $value) {
	$id = $value['object']['id'] ?? null;
	return "Stripe {$value['type']}" . (is_string($id) ? " ({$id})" : '') . ($value['livemode'] ? '' : ', test');
    }

    // ------------------------------------------------------------------------------------
    //publishing (WorkflowController::publish / unpublish): the webhook endpoint in Stripe

    //the endpoint kept for the step: { id, secret (encrypted), credential, account }, or []
    protected static function endpointOf($wf, array $node) {
	$state = \V::app()->om->findOne('TriggerState', [ 'wf' => $wf->_id, 'node' => (string)$node['wfid'] ]);
	return $state ? (array)($state->dataArray()['endpoint'] ?? []) : [];
    }

    //the endpoint kept ([]: forgotten); where polling had come to forgotten too, so that it starts anew when it is chosen again
    protected static function keepEndpoint($wf, array $node, array $endpoint) {
	\V::app()->om->updateOne('TriggerState', [ 'wf' => $wf->_id, 'node' => (string)$node['wfid'] ], ($endpoint ? [ '$set' => [ 'data.endpoint' => $endpoint ] ] : [])
	    + [ '$unset' => [ 'data.since' => '', 'data.floor' => '', 'data.seen' => '' ] + ($endpoint ? [] : [ 'data.endpoint' => '' ]) ]
	    + [ '$setOnInsert' => [ 'aid' => $wf->aid, 'project' => $wf->project, 'locked_until' => null, 'created_at' => new \MongoDB\BSON\UTCDateTime() ] ], [ 'upsert' => (bool)$endpoint ]);
    }

    //what checks the webhooks' signature: the endpoint's secret, else (Connect off) the step's Signing secret; '' when neither
    public static function secretOf($wf, array $node) {
	if (empty($node['config']['connect']))
	    return trim((string)($node['config']['signingSecret'] ?? ''));
	$secret = (string)(self::endpointOf($wf, $node)['secret'] ?? '');
	return $secret !== '' ? (string)\V::app()->security->decrypt($secret) : '';
    }

    //the endpoints of the account to $url (a connected account's: endpoints of the platform)
    protected static function endpointsTo(Stripe $s, $url) {
	return array_values(array_filter($s->all('webhook_endpoints', [], 1000)[0], fn($w) => (string)($w['url'] ?? '') === $url));
    }

    //the endpoints to $url deleted, but $keep: how many
    protected static function removeEndpoints(Stripe $s, $url, $keep = '') {
	$gone = 0;
	foreach(self::endpointsTo($s, $url) as $w)
	    if ((string)$w['id'] !== $keep) {
		$s->delete('webhook_endpoints/' . rawurlencode((string)$w['id']));
		$gone++;
	    }
	return $gone;
    }

    public static function onPublish($wf, array $node) {
	$cfg = (array)($node['config'] ?? []);
	$url = (string)($cfg['url'] ?? '');
	$kept = self::endpointOf($wf, $node);
	$cred = self::credentialOf($wf, $node);
	$wanted = ($cfg['receive'] ?? 'webhook') === 'webhook' && !empty($cfg['connect']);
	$note = '';
	//an endpoint of another account's (the credential was changed), or no longer wanted
	if ($kept && (!$wanted || !$cred || $kept['credential'] !== (string)$cred->_id)) {
	    $old = \models\Credential::findFor($wf, (string)$kept['credential'], 'stripe');
	    try {
		if ($old)
		    self::removeEndpoints($old->client(self::TIMEOUT, false), $url);
		else
		    $note = "; the webhook endpoint {$kept['id']} of the credential used before is to be deleted in Stripe";
	    } catch (\RuntimeException $e) {
		$note = "; the webhook endpoint {$kept['id']} used before was not deleted: " . $e->getMessage();
	    }
	    self::keepEndpoint($wf, $node, []);
	    $kept = [];
	}
	if (!$wanted) {
	    if (($cfg['receive'] ?? 'webhook') === 'webhook')
		self::keepEndpoint($wf, $node, []);
	    return $note !== '' ? 'Stripe event' . $note : null;
	}
	if (!$cred)
	    return 'Stripe event: no credential, the webhook endpoint was not made' . $note;
	$events = self::chosenEvents($cfg);
	$account = trim((string)$cred->account);
	try {
	    $s = $cred->client(self::TIMEOUT, false);
	    $have = array_column(self::endpointsTo($s, $url), null, 'id');
	    $w = $have[$kept['id'] ?? ''] ?? null;
	    //one whose secret is known, of the version and accounts wanted: changed; else made (again)
	    if ($w && ($w['api_version'] ?? '') === Stripe::VERSION && ($kept['account'] ?? '') === $account)
		$s->post('webhook_endpoints/' . rawurlencode((string)$w['id']), [ 'enabled_events' => $events, 'disabled' => false ]);
	    else {
		$w = $s->post('webhook_endpoints', [ 'url' => $url, 'enabled_events' => $events, 'api_version' => Stripe::VERSION, 'connect' => $account !== '',
		    'description' => mb_substr('qflows: ' . (string)$wf->name, 0, 500) ]);
		if (empty($w['id']) || empty($w['secret']))
		    throw new \RuntimeException('Stripe gave no signing secret');
		self::keepEndpoint($wf, $node, [ 'id' => (string)$w['id'], 'secret' => \V::app()->security->encrypt((string)$w['secret']), 'credential' => (string)$cred->_id, 'account' => $account ]);
		$made = true;
	    }
	    self::removeEndpoints($s, $url, (string)$w['id']);
	} catch (\RuntimeException $e) {
	    return 'Stripe event: the webhook endpoint was not ' . (!empty($made) ? 'cleaned up' : 'made') . ': ' . $e->getMessage() . $note;
	}
	return 'Stripe sends ' . \util\Format::plural(count($events), 'event type') . ' to this workflow' . (!empty($made) ? ' (webhook endpoint made now)' : '') . $note;
    }

    public static function onUnpublish($wf, array $node) {
	$cfg = (array)($node['config'] ?? []);
	$kept = self::endpointOf($wf, $node);
	$gone = 0;
	$error = '';
	if ($kept) {
	    $cred = \models\Credential::findFor($wf, (string)$kept['credential'], 'stripe');
	    try {
		if (!$cred)
		    throw new \RuntimeException('its credential is no longer available');
		$gone = self::removeEndpoints($cred->client(self::TIMEOUT, false), (string)($cfg['url'] ?? ''));
	    } catch (\RuntimeException $e) {
		$error = "Stripe event: the webhook endpoint {$kept['id']} was not deleted: " . $e->getMessage();
	    }
	}
	//kept when it is still there: publishing again uses it, unpublishing again deletes it
	if ($error === '')
	    self::keepEndpoint($wf, $node, []);
	return $error !== '' ? $error : ($gone ? 'Stripe no longer sends its events here (webhook endpoint deleted)' : null);
    }

    // ------------------------------------------------------------------------------------
    //polling

    public static function runScheduled($wf, array $node, $at) {
	if (($node['config']['receive'] ?? 'webhook') !== 'poll')
	    return [];
	$state = \models\TriggerState::acquire($wf, $node['wfid']);
	if (!$state) {
	    \V::app()->log->info("Stripe event: workflow {$wf->_id}, step {$node['wfid']}: the previous check is still running, skipped");
	    return;
	}
	try {
	    [ $data, $started ] = self::check($wf, $node, $state->dataArray());
	} catch (\Throwable $e) {
	    $state->release();
	    throw $e;
	}
	$state->finish($data);
	return $started;
    }

    //the account's events of the types chosen, the oldest first; $since: created then or later (null: only the newest one of them)
    protected static function events($wf, array $node, $since) {
	$cred = self::credentialOf($wf, $node);
	if (!$cred)
	    throw new \Exception('Stripe event: the credential is no longer available');
	$s = $cred->client(self::TIMEOUT);
	$events = [];
	foreach(array_chunk(self::chosenEvents((array)$node['config']), self::TYPES_PER_REQUEST) as $types) {
	    [ $list, $more ] = $s->all('events', [ 'types' => $types ] + ($since !== null ? [ 'created' => [ 'gte' => $since ] ] : []), $since !== null ? self::MAX_EVENTS : 1);
	    if ($more && $since !== null)
		throw new \Exception('Stripe event: more than ' . self::MAX_EVENTS . ' new events: use Receive: webhook, or fewer kinds of events');
	    array_push($events, ...$list);
	}
	//Stripe gives the newest first: of two in a second, the later of the list came first
	$events = array_reverse($events);
	usort($events, fn($a, $b) => (int)$a['created'] <=> (int)$b['created']);
	return $events;
    }

    //one check: [ the new state data, the executions started ]; $start: what is done with a run (default: queued; the check suite keeps it)
    public static function check($wf, array $node, array $data, $now = null, ?callable $start = null) {
	if (empty($data['since'])) {
	    $now = $now ?? time();
	    return [ [ 'floor' => $now, 'since' => $now, 'seen' => [] ], [] ];
	}
	$floor = (int)$data['floor'];
	$since = (int)$data['since'];
	$seen = [];
	foreach((array)($data['seen'] ?? []) as $s) {
	    $s = array_values((array)$s);
	    $seen[(string)$s[0]] = (int)$s[1];
	}
	$name = \util\Validator::isIdentifier((string)($node['config']['variable'] ?? '')) ? (string)$node['config']['variable'] : 'stripe';
	$started = [];
	foreach(self::events($wf, $node, max($floor, $since - self::LAG)) as $e) {
	    if (isset($seen[(string)$e['id']]))
		continue;
	    if (count($started) >= self::MAX_RUNS)
		break;
	    $value = self::valueOf(self::cleanData($e), gmdate('Y-m-d\TH:i:s\Z'));
	    $exe = \models\wf\WfExecution::startFor($wf, 'stripe', [ 'started_at' => new \MongoDB\BSON\UTCDateTime(), 'vars' => [ $name => $value ] ], $node['wfid']);
	    $exe->log($node['wfid'], self::logOf($value));
	    ($start ?? fn($x) => $x->queue())($exe);
	    $started[] = $exe;
	    $seen[(string)$e['id']] = (int)$e['created'];
	    $since = max($since, (int)$e['created']);
	}
	$seen = array_filter($seen, fn($t) => $t >= $since - self::LAG);
	return [ [ 'floor' => $floor, 'since' => $since, 'seen' => array_map(fn($id, $t) => [ (string)$id, $t ], array_keys($seen), array_values($seen)) ], $started ];
    }

    //Run in the designer: one run with the newest event of the types chosen; the trigger's state is not changed
    public static function startNow($wf, array $node) {
	try {
	    $events = self::events($wf, $node, null);
	} catch (\Throwable $e) {
	    return [ 'executions' => [], 'message' => 'Stripe event: ' . preg_replace('/^Stripe event: /', '', $e->getMessage()) ];
	}
	if (!$events)
	    return [ 'executions' => [], 'message' => 'Stripe event: no event of these types in the last 30 days' ];
	$value = self::valueOf(self::cleanData(end($events)), gmdate('Y-m-d\TH:i:s\Z'));
	$name = \util\Validator::isIdentifier((string)($node['config']['variable'] ?? '')) ? (string)$node['config']['variable'] : 'stripe';
	$exe = \models\wf\WfExecution::startFor($wf, 'stripe', [ 'started_at' => new \MongoDB\BSON\UTCDateTime(), 'vars' => [ $name => $value ] ], (string)$node['wfid']);
	$exe->save();
	return [ 'executions' => [ $exe ], 'message' => "Run with the newest event: {$value['type']} of {$value['created']}" ];
    }
}
