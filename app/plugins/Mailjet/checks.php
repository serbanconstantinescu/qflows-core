<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the Mailjet plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a
    method of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->startServer()), against the fake server in tests/, so the core is checked without
    this plugin
*/

return [
    //CLD: 2026-11-15T16:00:00+02:00: Mailjet against a fake account (tests/MailjetTestServer.php; plugins\Mailjet\util\Mailjet::$testing): the credential (the form, Test, a wrong secret),
    //Mailjet Email (a message with a project file attached, tags as the campaign; a designed message: its image inline, the cid in the HTML; a template with its variables,
    //sandbox; Mailjet's refusal on the error output; messages after a 429, one, its events), Mailjet Contacts (create, properties, subscribe with properties, a list's contacts,
    //delete by address), Mailjet API
    'mailjet' => function() {
	$fx = $this->emailServiceFixture('mailjet', '../../plugins/Mailjet/tests/MailjetTestServer.php', 'MAILJET_STATE', \plugins\Mailjet\util\Mailjet::class, 'CredentialMailjet');
	if (!$fx)
	    return;
	[ $dir, $requests, $make, $step, $done, $pdf, $png, $designed ] = $fx;
	try {
	    $ok = $make([ 'apiKey' => 'mj-key', 'secretKey' => 'mj-secret', 'region' => 'global', 'fromAddress' => 'Acme <noreply@acme.com>' ]);
	    $wrong = $make([ 'apiKey' => 'mj-key', 'secretKey' => 'nope', 'region' => 'global' ]);
	    if (!$ok || !$wrong)
		return;
	    $bad = \V::app()->om->create('CredentialMailjet', [ 'name' => 'x' ]);
	    $bad->validates();
	    $this->check('mailjet: the form (the keys); Test: the account\'s user; a wrong secret said', [ [ 'apiKey', 'secretKey' ], 'connected to Mailjet as ops@acme.com', true ], [
		array_values(array_intersect([ 'apiKey', 'secretKey' ], array_keys((array)$bad->errors()))), $ok->test(),
		str_starts_with(self::thrown(fn() => $wrong->test()), 'HTTP status 401: API key authentication') ]);

	    $E = 'app::mailjet-email';
	    [ $s1, $sent ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'Ana Pop <ana@example.com>', 'subject' => 'Invoice', 'content' => 'html', 'html' => '<p>See attached</p>',
		'attachments' => '{{ files }}', 'tags' => 'invoices' ], [ 'files' => [ [ 'id' => $pdf, 'filename' => 'check-invoice.pdf' ] ] ]);
	    $m = $sent[0]['body']['Messages'][0] ?? [];
	    [ $s2, $sent2 ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'ana@example.com', 'content' => 'designer', 'subject' => 'News', 'email' => $designed ], [ 'who' => 'Ana' ]);
	    $d = $sent2[0]['body']['Messages'][0] ?? [];
	    $cid = $d['InlinedAttachments'][0]['ContentID'] ?? '?';
	    $this->check('mailjet: Send: a project file attached (a list of file objects), the tags as the campaign, the MessageIDs; a designed message: rendered, its image inline with the '
		. 'cid of its <img>', [ [ [ 'ContentType' => 'application/pdf', 'Filename' => 'check-invoice.pdf', 'Base64Content' => base64_encode('%PDF-1.4 check') ] ], 'invoices', 1, true,
		[ 'image/png', true, true ] ], [ $m['Attachments'] ?? null, $m['CustomCampaign'] ?? null, count($s1?->getVariable('r')['messageIds'] ?? []),
		str_contains((string)($d['HTMLPart'] ?? ''), 'Hello Ana'), [ $d['InlinedAttachments'][0]['ContentType'] ?? null, str_contains((string)($d['HTMLPart'] ?? ''), "cid:{$cid}"),
		str_contains((string)($d['TextPart'] ?? ''), 'Hello Ana') ] ]);
	    [ $s3, $sent ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'ana@example.com', 'content' => 'template', 'template' => '501', 'templateVars' => '{"name": "Ana"}', 'sandbox' => true ]);
	    [ $s4, ] = $step($E, $ok, [ 'operation' => 'send', 'from' => 'me@gmail.com', 'to' => 'ana@example.com', 'subject' => 's', 'text' => 't' ]);
	    $this->check('mailjet: a template (TemplateLanguage, its variables) in the sandbox; Mailjet\'s refusal of a sender on the error output', [ [ 501, true, [ 'name' => 'Ana' ], true ],
		[ 'error', true ] ], [ [ $sent[0]['body']['Messages'][0]['TemplateID'] ?? null, $sent[0]['body']['Messages'][0]['TemplateLanguage'] ?? null,
		$sent[0]['body']['Messages'][0]['Variables'] ?? null, $sent[0]['body']['SandboxMode'] ?? null ],
		[ $s4?->getVariable('route'), str_contains((string)self::logLine($s4, 'Mailjet Email send: '), 'The sender is not authorised') ] ]);
	    file_put_contents("{$dir}/throttle.json", '1');
	    [ $l1, ] = $step($E, $ok, [ 'operation' => 'messages', 'recipient' => 'ana@example.com' ]);
	    $first = (string)($l1?->getVariable('r')['items'][0]['ID'] ?? '');
	    [ $l2, ] = $step($E, $ok, [ 'operation' => 'history', 'messageId' => $first ]);
	    $this->check('mailjet: messages of a recipient after a 429; a message\'s events', [ 2, [ 'sent', 'opened' ] ], [ $l1?->getVariable('r')['count'] ?? null,
		array_column($l2?->getVariable('r')['items'] ?? [], 'EventType') ]);

	    $C = 'app::mailjet-contacts';
	    [ $c1, ] = $step($C, $ok, [ 'operation' => 'create', 'contact' => 'nora@acme.com', 'contactName' => 'Nora' ]);
	    [ $c2, ] = $step($C, $ok, [ 'operation' => 'properties', 'contact' => 'nora@acme.com', 'properties' => '{"firstname": "Nora"}' ]);
	    [ $c3, $sent ] = $step($C, $ok, [ 'operation' => 'subscribe', 'contact' => 'nora@acme.com', 'listId' => '31', 'properties' => '{"country": "RO"}' ]);
	    [ $c4, ] = $step($C, $ok, [ 'operation' => 'get', 'contact' => 'nora@acme.com' ]);
	    [ $c5, ] = $step($C, $ok, [ 'operation' => 'list', 'listId' => '31' ]);
	    [ $c6, $sent2 ] = $step($C, $ok, [ 'operation' => 'delete', 'contact' => 'nora@acme.com' ]);
	    $this->check('mailjet: Contacts: created, properties set, subscribed to a list with a property, read with its properties, in the list; deleted by address (its ID looked up)', [
		true, [ 'addforce', [ 'country' => 'RO' ] ], [ 'firstname' => 'Nora', 'country' => 'RO' ], [ 'ana@acme.com', 'nora@acme.com' ], [ 'GET', 'DELETE' ] ], [
		isset($c1?->getVariable('r')['ID']), [ $sent[0]['body']['Action'] ?? null, $sent[0]['body']['Properties'] ?? null ], $c4?->getVariable('r')['properties'] ?? null,
		array_column($c5?->getVariable('r')['items'] ?? [], 'Email'), array_column($sent2, 'method') ]);
	    [ $a1, ] = $step('app::mailjet-api', $ok, [ 'method' => 'GET', 'path' => '/v3/REST/sender' ]);
	    $this->check('mailjet: API: a request with its version', 'noreply@acme.com', $a1?->getVariable('r')['Data'][0]['Email'] ?? null);
	} finally {
	    $done();
	}
    },
];
