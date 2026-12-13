<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the Amazon plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method
    of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->startServer()), against the fake server in tests/, so the core is checked without this
    plugin
*/

return [
    //CLD: 2026-11-15T16:00:00+02:00: Amazon SES against a fake API v2 (tests/SesTestServer.php: every request's Signature V4 checked again; plugins\Amazon\util\AmazonSes::$testing): the
    //credential (the form, Test, a wrong secret), Amazon SES Email (Simple content with names and tags, the configuration set; a project file attached: a raw MIME message;
    //a designed message: raw, its image inline; a template; SES's refusal of a sender on the error output; templates in pages), Amazon SES Account (the quota, an address
    //identity by its encoded path, a domain's DKIM records, the suppression list), Amazon SES API
    'amazonses' => function() {
	$fx = $this->emailServiceFixture('amazonses', '../../plugins/Amazon/tests/SesTestServer.php', 'SES_STATE', \plugins\Amazon\util\AmazonSes::class, 'CredentialAmazonSes');
	if (!$fx)
	    return;
	[ $dir, $requests, $make, $step, $done, $pdf, $png, $designed ] = $fx;
	try {
	    $ok = $make([ 'region' => 'eu-west-1', 'accessKeyId' => 'AKIDCHECKSES0001', 'secretAccessKey' => 'ses-check-secret', 'configurationSet' => 'tracking', 'fromAddress' => 'Acme <noreply@acme.com>' ]);
	    $wrong = $make([ 'region' => 'eu-west-1', 'accessKeyId' => 'AKIDCHECKSES0001', 'secretAccessKey' => 'other' ]);
	    if (!$ok || !$wrong)
		return;
	    $bad = \V::app()->om->create('CredentialAmazonSes', [ 'name' => 'x', 'region' => 'Ireland', 'accessKeyId' => 'akid' ]);
	    $bad->validates();
	    $requests();
	    $tt = $ok->test();
	    $sent = $requests();
	    $this->check('amazonses: the form (a region code, an access key ID, the secret); Test: signed (V4), the quota; a wrong secret said', [ [ 'region', 'accessKeyId', 'secretAccessKey' ],
		'connected to Amazon SES (eu-west-1): production, 0 of 50000 sent in 24 h', [ true, 'eu-west-1' ],
		'HTTP status 403: The request signature we calculated does not match the signature you provided. [SignatureDoesNotMatch]' ], [
		array_values(array_intersect([ 'region', 'accessKeyId', 'secretAccessKey' ], array_keys((array)$bad->errors()))), $tt, [ $sent[0]['signed'] ?? null, $sent[0]['region'] ?? null ],
		self::thrown(fn() => $wrong->test()) ]);

	    $E = 'app::ses-email';
	    [ $s1, $sent ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'Ana Pop <ana@example.com>', 'subject' => 'Order {{ no }}', 'content' => 'html', 'text' => 'Thanks', 'html' => '<p>Thanks</p>',
		'tags' => 'flow=orders' ], [ 'no' => 7 ]);
	    $b = $sent[0]['body'] ?? [];
	    [ $s2, $sent2 ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'ana@example.com', 'subject' => 'Invoice', 'content' => 'html', 'text' => 'See attached', 'attachments' => $pdf ]);
	    $raw1 = (string)@file_get_contents("{$dir}/raw.eml");
	    [ $s3, ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'ana@example.com', 'content' => 'designer', 'subject' => 'News', 'email' => $designed ], [ 'who' => 'Ana' ]);
	    $raw2 = (string)@file_get_contents("{$dir}/raw.eml");
	    $this->check('amazonses: Send: Simple content (names, the subject\'s {{ }}, a tag, the configuration set), signed; a project file attached: a raw message (multipart/mixed, the file);'
		. ' a designed message: raw, its image inline (multipart/related, the cid of its <img>)', [ [ true, '"Acme" <noreply@acme.com>', [ '"Ana Pop" <ana@example.com>' ], 'Order 7',
		[ [ 'Name' => 'flow', 'Value' => 'orders' ] ], 'tracking' ], [ true, true, true ], [ true, true, true ] ], [
		[ $sent[0]['signed'] ?? null, $b['FromEmailAddress'] ?? null, $b['Destination']['ToAddresses'] ?? null, $b['Content']['Simple']['Subject']['Data'] ?? null, $b['EmailTags'] ?? null,
		    $b['ConfigurationSetName'] ?? null ],
		[ isset($sent2[0]['body']['Content']['Raw']), str_contains($raw1, 'multipart/mixed'), str_contains($raw1, base64_encode('%PDF-1.4 check')) ],
		[ str_contains($raw2, 'multipart/related'), (bool)preg_match('/Content-ID: <([^>]+)>/', $raw2, $cm) && str_contains(quoted_printable_decode($raw2), 'cid:' . ($cm[1] ?? '?')),
		    str_contains(quoted_printable_decode($raw2), 'Hello Ana') ] ]);
	    [ $s4, $sent ] = $step($E, $ok, [ 'operation' => 'send', 'to' => 'ana@example.com', 'content' => 'template', 'template' => 'welcome', 'templateVars' => '{"name": "Ana"}' ]);
	    [ $s5, ] = $step($E, $ok, [ 'operation' => 'send', 'from' => 'me@gmail.com', 'to' => 'ana@example.com', 'subject' => 's', 'text' => 't' ]);
	    [ $s6, ] = $step($E, $ok, [ 'operation' => 'templates', 'maxItems' => 2 ]);
	    $this->check('amazonses: a template with its data; SES\'s refusal of a sender on the error output; templates in pages (At most 2: truncated)', [ [ 'welcome', '{"name":"Ana"}' ],
		[ 'error', true ], [ [ 'welcome', 'invoice' ], true ] ], [ [ $sent[0]['body']['Content']['Template']['TemplateName'] ?? null, $sent[0]['body']['Content']['Template']['TemplateData'] ?? null ],
		[ $s5?->getVariable('route'), str_contains((string)self::logLine($s5, 'Amazon SES Email send: '), 'MessageRejected') ],
		[ array_column($s6?->getVariable('r')['items'] ?? [], 'TemplateName'), $s6?->getVariable('r')['truncated'] ?? null ] ]);

	    $C = 'app::ses-account';
	    [ $c1, ] = $step($C, $ok, [ 'operation' => 'account' ]);
	    [ $c2, $sent ] = $step($C, $ok, [ 'operation' => 'identity', 'identity' => 'ops@other.com' ]);
	    [ $c3, ] = $step($C, $ok, [ 'operation' => 'verify', 'identity' => 'news.acme.com' ]);
	    [ $c4, ] = $step($C, $ok, [ 'operation' => 'suppress', 'address' => 'x@example.com', 'reason' => 'COMPLAINT' ]);
	    [ $c5, ] = $step($C, $ok, [ 'operation' => 'check', 'address' => 'x@example.com' ]);
	    [ $c6, ] = $step($C, $ok, [ 'operation' => 'unsuppress', 'address' => 'x@example.com' ]);
	    [ $c7, ] = $step($C, $ok, [ 'operation' => 'check', 'address' => 'x@example.com' ]);
	    $this->check('amazonses: Account: the quota (4 sent); an address identity by its encoded path, signed; a domain\'s DKIM records; an address suppressed, checked, taken out', [
		4, [ '/v2/email/identities/ops%40other.com', true, 'PENDING' ], 'tok1._domainkey.news.acme.com', [ true, 'COMPLAINT', false ] ], [
		$c1?->getVariable('r')['SendQuota']['SentLast24Hours'] ?? null, [ $sent[0]['rawPath'] ?? null, $sent[0]['signed'] ?? null, $c2?->getVariable('r')['VerificationStatus'] ?? null ],
		$c3?->getVariable('r')['dkimRecords'][0]['name'] ?? null, [ $c5?->getVariable('r')['suppressed'] ?? null, $c5?->getVariable('r')['reason'] ?? null, $c7?->getVariable('r')['suppressed'] ?? null ] ]);
	    [ $a1, ] = $step('app::ses-api', $ok, [ 'method' => 'GET', 'path' => '/configuration-sets' ]);
	    $this->check('amazonses: API: a request below /v2/email', [ 'tracking' ], $a1?->getVariable('r')['ConfigurationSets'] ?? null);
	} finally {
	    $done();
	}
    },
];
