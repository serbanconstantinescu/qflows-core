<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the Brevo plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method
    of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->startServer()), against the fake server in tests/, so the core is checked without this
    plugin
*/

return [
    //CLD: 2026-11-15T16:00:00+02:00: Brevo against a fake API (tests/BrevoTestServer.php; plugins\Brevo\util\Brevo::$testing): the credential (the form, Test, a wrong key), Brevo Email (a
    //message with names, a project file attached, tags; a Brevo template's params; a designed message - rendered, its image refused: Brevo has no inline images -; the designer's
    //checks; Brevo's refusal on the error output; sent emails after a 429; events; a period; templates), Brevo Contacts (create or update, update, lists, add to a list), Brevo API
    'brevo' => function() {
	$fx = $this->emailServiceFixture('brevo', '../../plugins/Brevo/tests/BrevoTestServer.php', 'BREVO_STATE', \plugins\Brevo\util\Brevo::class, 'CredentialBrevo', '/v3');
	if (!$fx)
	    return;
	[ $dir, $requests, $make, $step, $done, $pdf, $png, $designed ] = $fx;
	$n = [ self::class, 'node' ];
	try {
	    $ok = $make([ 'apiKey' => 'key-brevo', 'fromAddress' => 'Acme <noreply@acme.com>' ]);
	    $wrong = $make([ 'apiKey' => 'nope' ]);
	    if (!$ok || !$wrong)
		return;
	    $bad = \V::app()->om->create('CredentialBrevo', [ 'name' => 'x' ]);
	    $bad->validates();
	    $requests();
	    $tt = $ok->test();
	    $sent = $requests();
	    $this->check('brevo: the form (the API key); Test: the api-key header, the account; a wrong key said', [ [ 'apiKey' ], 'connected to Brevo as ops@acme.com (Acme), free: 300 credits',
		[ '/v3/account', 'key-brevo' ], 'HTTP status 401: Key not found [unauthorized]' ], [ array_values(array_intersect([ 'apiKey' ], array_keys((array)$bad->errors()))), $tt,
		[ $sent[0]['path'] ?? null, $sent[0]['key'] ?? null ], self::thrown(fn() => $wrong->test()) ]);

	    $E = 'app::brevo-email';
	    [ $s1, $sent ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'Ana Pop <ana@example.com>, {{ extra }}', 'subject' => 'Invoice {{ no }}', 'content' => 'html', 'text' => 'See attached',
		'html' => '<p>See attached</p>', 'attachments' => $pdf, 'tags' => 'invoices' ], [ 'no' => 42, 'extra' => 'bob@example.com' ]);
	    $b = $sent[0]['body'] ?? [];
	    $this->check('brevo: Send: the credential\'s sender, recipients with names, the subject\'s {{ }}, text and HTML, a project file attached (base64), tags; the result and the log', [
		[ 'email' => 'noreply@acme.com', 'name' => 'Acme' ], [ [ 'email' => 'ana@example.com', 'name' => 'Ana Pop' ], [ 'email' => 'bob@example.com' ] ], 'Invoice 42', 'See attached',
		[ [ 'name' => 'check-invoice.pdf', 'content' => base64_encode('%PDF-1.4 check') ] ], [ 'invoices' ], [ 'ana@example.com', 'bob@example.com' ], true ], [
		$b['sender'] ?? null, $b['to'] ?? null, $b['subject'] ?? null, $b['textContent'] ?? null, $b['attachment'] ?? null, $b['tags'] ?? null, $s1?->getVariable('r')['to'] ?? null,
		str_starts_with((string)self::logLine($s1, 'Brevo Email send: sent to ana@example.com, bob@example.com (1 attachment): <'), 'Brevo Email send: sent to') ]);
	    [ $s2, $sent ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'ana@example.com', 'content' => 'template', 'template' => '1', 'templateVars' => '{"name": "{{ who }}"}' ], [ 'who' => 'Ana' ]);
	    [ $s3, ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'ana@example.com', 'content' => 'designer', 'subject' => 'News', 'email' => $designed ], [ 'who' => 'Ana' ]);
	    [ $s4, ] = $step($E, $ok, [ 'operation' => 'send', 'from' => 'me@gmail.com', 'to' => 'ana@example.com', 'subject' => 's', 'text' => 't' ]);
	    $designErrors = json_encode($this->errorsOf('brevo designer', [ $n('m', 'trigger::manual'), $n('s', $E, [ 'credential' => (string)$ok->_id, 'operation' => 'send', 'to' => 'a@example.com',
		'content' => 'designer', 'subject' => 's', 'email' => [ 'preheader' => '', 'blocks' => [] ] ]), self::edge('e1', 'm', 's') ]));
	    $this->check('brevo: Send a template (its ID, the params\' {{ }}); a designed message with an image refused (no inline images in Brevo\'s API); the designer\'s checks; Brevo\'s refusal on the '
		. 'error output', [ [ 1, [ 'name' => 'Ana' ] ], [ 'error', true ], true, [ 'error', true ] ], [ [ $sent[0]['body']['templateId'] ?? null, $sent[0]['body']['params'] ?? null ],
		[ $s3?->getVariable('route'), str_contains((string)self::logLine($s3, 'Brevo Email send: '), 'cannot send images inside the message') ],
		str_contains($designErrors, 'Message: add at least one block'), [ $s4?->getVariable('route'), str_contains((string)self::logLine($s4, 'Brevo Email send: '), 'Sender is invalid') ] ]);
	    file_put_contents("{$dir}/throttle.json", '1');
	    [ $l1, $sent ] = $step($E, $ok, [ 'operation' => 'sent', 'recipient' => 'ana@example.com', 'maxItems' => 10 ]);
	    file_put_contents("{$dir}/events.json", json_encode([ [ 'email' => 'ana@example.com', 'event' => 'opened' ], [ 'email' => 'ana@example.com', 'event' => 'delivered' ] ]));
	    [ $l2, $sent2 ] = $step($E, $ok, [ 'operation' => 'events', 'event' => 'opened', 'startDate' => '2026-11-01', 'endDate' => '2026-11-14' ]);
	    [ $l3, ] = $step($E, $ok, [ 'operation' => 'templates', 'activeOnly' => true ]);
	    $this->check('brevo: sent emails of a recipient after a 429; events of a kind in a period; active templates', [ [ 2, 'ana@example.com' ], [ 1, '2026-11-01', '2026-11-14', 'opened' ], [ 1, 2 ] ], [
		[ $l1?->getVariable('r')['count'] ?? null, $sent[1]['query']['email'] ?? null ],
		[ $l2?->getVariable('r')['count'] ?? null, $sent2[0]['query']['startDate'] ?? null, $sent2[0]['query']['endDate'] ?? null, $sent2[0]['query']['event'] ?? null ],
		array_column($l3?->getVariable('r')['items'] ?? [], 'id') ]);

	    $C = 'app::brevo-contacts';
	    [ $c1, ] = $step($C, $ok, [ 'operation' => 'upsert', 'contact' => 'nora@acme.com', 'attributes' => '{"FIRSTNAME": "{{ name }}"}', 'listIds' => '7' ], [ 'name' => 'Nora' ]);
	    [ $c2, $sent ] = $step($C, $ok, [ 'operation' => 'update', 'contact' => 'nora@acme.com', 'listIds' => '8', 'blocklisted' => 'no' ]);
	    [ $c3, ] = $step($C, $ok, [ 'operation' => 'get', 'contact' => 'nora@acme.com' ]);
	    [ $c4, ] = $step($C, $ok, [ 'operation' => 'add', 'listId' => '8', 'emails' => 'ana@acme.com, ghost@acme.com' ]);
	    [ $c5, ] = $step($C, $ok, [ 'operation' => 'lists' ]);
	    $this->check('brevo: Contacts: created (attributes\' {{ }}, a list), updated (another list, not blocklisted), read; addresses added to a list (an unknown one failed); the lists', [
		true, [ 'listIds' => [ 8 ], 'emailBlacklisted' => false ], [ 'Nora', [ 7, 8 ] ], [ [ 'ana@acme.com' ], [ 'ghost@acme.com' ] ], [ 7, 8 ] ], [
		$c1?->getVariable('r')['created'] ?? null, $sent[0]['body'] ?? null, [ $c3?->getVariable('r')['attributes']['FIRSTNAME'] ?? null, $c3?->getVariable('r')['listIds'] ?? null ],
		[ $c4?->getVariable('r')['success'] ?? null, $c4?->getVariable('r')['failure'] ?? null ], array_column($c5?->getVariable('r')['items'] ?? [], 'id') ]);
	    [ $a1, ] = $step('app::brevo-api', $ok, [ 'method' => 'GET', 'path' => '/senders' ]);
	    $this->check('brevo: API: a request below /v3', 'noreply@acme.com', $a1?->getVariable('r')['senders'][0]['email'] ?? null);
	} finally {
	    $done();
	}
    },
];
