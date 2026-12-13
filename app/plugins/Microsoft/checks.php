<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the Microsoft plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a
    method of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->startServer()), against the fake server in tests/, so the core is checked without
    this plugin
*/

return [
    //the Microsoft steps: the steps and credentials registered, the helpers (Graph queries and errors, addresses, ids, drives
    //and items, times, cells), the settings refused, and a call of each step with a made-up token (Graph refuses it: the `error` output, the variable null, the error logged)
    'microsoft' => function() {
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$om = \V::app()->om;
	$ns = '\\plugins\\Microsoft\\models\\node\\';
	$M = $ns . 'NodeAppMicrosoft';
	$mail = $ns . 'NodeAppOutlookMail';
	$cal = $ns . 'NodeAppOutlookCalendar';
	$drive = $ns . 'NodeAppOneDrive';
	$xl = $ns . 'NodeAppExcel';
	$teams = $ns . 'NodeAppTeams';
	$all = \models\wf\WfNode::getAll();
	$this->check('Microsoft: the step types, an `error` output when chosen', [ true, true, true, true, true, [ 'success', 'error' ] ],
	    [ isset($all['app::outlook-mail']), isset($all['app::outlook-calendar']), isset($all['app::onedrive']), isset($all['app::excel']), isset($all['app::teams']),
		$mail::outLabelsFor([ 'onError' => 'output' ]) ]);
	$this->check('Microsoft: the credentials and what they provide (Microsoft 365 Mail: IMAP, still)', [ [ 'imap' ], [ 'msmail', 'http' ], [ 'mscalendar', 'http' ],
	    [ 'msfiles', 'msexcel', 'http' ], [ 'msteams', 'http' ] ], array_map(fn($c) => \V::app()->om->getObjectClass($c)::$provides ?? null,
	    [ 'CredentialMicrosoftMail', 'CredentialMicrosoftOutlook', 'CredentialMicrosoftCalendar', 'CredentialMicrosoftFiles', 'CredentialMicrosoftTeams' ]));
	$this->check('Microsoft: the Graph scopes (User.Read + the permissions, on graph.microsoft.com)', 'https://graph.microsoft.com/User.Read https://graph.microsoft.com/Mail.ReadWrite https://graph.microsoft.com/Mail.Send',
	    \plugins\Microsoft\models\credential\CredentialMicrosoftOutlook::serviceScope());
	$this->check('Microsoft: every step has its settings and a variable for each operation', [ true, true, true, true, true ], array_map(function($c) {
	    $keys = array_column($c::configSchema(), 'key');
	    foreach(array_keys($c::OPERATIONS) as $op) {
		if (empty($c::outputVariables([ 'operation' => $op ])[$c::$defaultVariable]['type']))
		    return "{$op}: no variable";
	    }
	    return in_array('credential', $keys, true) && in_array('operation', $keys, true) && in_array('onError', $keys, true);
	}, [ $mail, $cal, $drive, $xl, $teams ]));

	//helpers
	$this->check('Microsoft: the query string ($ names kept, empty left out, booleans)', '?$select=id%2Cname&$top=5&x=true', $M::queryString([ '$select' => 'id,name', '$top' => 5, '$filter' => '', 'x' => true ]));
	$this->check('Microsoft: Graph\'s errors (message and code; code only; none)', [ 'HTTP status 401: Access token is empty. (InvalidAuthenticationToken)', 'HTTP status 404: itemNotFound', 'HTTP status 500' ], [
	    $M::errorText(401, [ 'error' => [ 'code' => 'InvalidAuthenticationToken', 'message' => 'Access token is empty.' ] ], 'HTTP status 401'),
	    $M::errorText(404, [ 'error' => [ 'code' => 'itemNotFound' ] ], 'HTTP status 404'), $M::errorText(500, null, 'HTTP status 500') ]);
	$this->check('Microsoft: recipients (text, names, a list of objects; doubles once)', [ [ 'emailAddress' => [ 'address' => 'a@x.ro' ] ], [ 'emailAddress' => [ 'address' => 'b@y.com' ] ] ],
	    $M::recipients('a@x.ro; "B, Jr." <b@y.com>, a@x.ro'));
	$this->check('Microsoft: addresses of recipients, ids (base64 encoded in a path; refused)', [ [ 'a@x.ro' ], 'AAMk%2Fx%2B%3D', 'refused' ], [ $M::addressesOf([ [ 'emailAddress' => [ 'address' => 'a@x.ro' ] ], [] ]),
	    $M::graphId('AAMk/x+=', 'message'), (function() use ($M) { try { $M::graphId('a b', 'message'); return 'accepted'; } catch (\RuntimeException $ex) { return 'refused'; } })() ]);

	$this->check('OneDrive: SharePoint sites (a site, a team site with a library path, the root site; not SharePoint refused)', [ [ 'contoso.sharepoint.com', '/sites/Team' ],
	    [ 'contoso.sharepoint.com', '/teams/Sales%20EU' ], [ 'contoso.sharepoint.com', '/' ], 'refused' ], [ $drive::siteOf('https://contoso.sharepoint.com/sites/Team'),
	    $drive::siteOf('https://Contoso.sharepoint.com/teams/Sales%20EU/Shared%20Documents/x.xlsx'), $drive::siteOf('https://contoso.sharepoint.com/'),
	    (function() use ($drive) { try { $drive::siteOf('https://example.com/sites/x'); return 'accepted'; } catch (\RuntimeException $ex) { return 'refused'; } })() ]);
	$this->check('OneDrive: paths (names encoded, the top, .. refused), the token of a sharing link', [ '/Rapoarte%202026/a%2Bb.xlsx', '', 'refused', 'u!aHR0cHM6Ly8xZHJ2Lm1zL3gvcw' ], [
	    $drive::encodePath('/Rapoarte 2026//a+b.xlsx'), $drive::encodePath('/'), (function() use ($drive) { try { $drive::encodePath('/a/../b'); return 'accepted'; } catch (\RuntimeException $ex) { return 'refused'; } })(),
	    $drive::shareToken('https://1drv.ms/x/s') ]);
	$this->check('OneDrive: a drive item (its path in the drive, a folder)', [ '/Reports/2026.xlsx', false, true, 3 ], [
	    $drive::itemOf([ 'id' => '1', 'name' => '2026.xlsx', 'file' => [ 'mimeType' => 'x' ], 'parentReference' => [ 'path' => '/drive/root:/Reports' ] ])['path'],
	    $drive::itemOf([ 'name' => 'a', 'file' => [] ])['isFolder'], $drive::itemOf([ 'name' => 'b', 'folder' => [ 'childCount' => 3 ] ])['isFolder'],
	    $drive::itemOf([ 'name' => 'b', 'folder' => [ 'childCount' => 3 ] ])['childCount'] ]);

	$tz = new \DateTimeZone('Europe/Bucharest');
	$this->check('Outlook Calendar: times (a duration; all day: midnights, the end day included; an end before the start refused)', [
	    [ [ 'dateTime' => '2026-10-21T14:00:00', 'timeZone' => 'Europe/Bucharest' ], [ 'dateTime' => '2026-10-21T15:30:00', 'timeZone' => 'Europe/Bucharest' ] ],
	    [ [ 'dateTime' => '2026-10-21T00:00:00', 'timeZone' => 'Europe/Bucharest' ], [ 'dateTime' => '2026-10-23T00:00:00', 'timeZone' => 'Europe/Bucharest' ] ], 'refused' ], [
	    $cal::times('2026-10-21 14:00', '', false, 90, $tz), $cal::times('2026-10-21 10:00', '2026-10-22', true, 60, $tz),
	    (function() use ($cal, $tz) { try { $cal::times('2026-10-21 14:00', '2026-10-21 13:00', false, 60, $tz); return 'accepted'; } catch (\RuntimeException $ex) { return 'refused'; } })() ]);
	$this->check('Outlook Calendar: Graph\'s times read (UTC -> the step\'s zone; fractions of a second)', '2026-10-21T17:00:00+03:00',
	    $cal::isoOf([ 'dateTime' => '2026-10-21T14:00:00.0000000', 'timeZone' => 'UTC' ], $tz));
	$ev = $cal::eventOf([ 'id' => 'e1', 'subject' => 'Off', 'isAllDay' => true, 'start' => [ 'dateTime' => '2026-10-21T00:00:00.0000000', 'timeZone' => 'Europe/Bucharest' ],
	    'end' => [ 'dateTime' => '2026-10-23T00:00:00.0000000', 'timeZone' => 'Europe/Bucharest' ], 'body' => [ 'contentType' => 'html', 'content' => '<p>Hi <b>all</b></p>' ],
	    'onlineMeeting' => [ 'joinUrl' => 'https://teams.microsoft.com/l/x' ], 'attendees' => [ [ 'emailAddress' => [ 'address' => 'a@x.ro', 'name' => 'A' ], 'status' => [ 'response' => 'accepted' ], 'type' => 'required' ] ] ], $tz);
	$this->check('Outlook Calendar: an all-day event (dates, the last day), its description as text, the Teams link, the attendees', [ '2026-10-21', '2026-10-22', 'Hi all', 'https://teams.microsoft.com/l/x', 'accepted' ],
	    [ $ev['start'], $ev['end'], $ev['description'], $ev['teamsLink'], $ev['attendees'][0]['response'] ?? null ]);

	$m = $mail::messageOf([ 'id' => 'm1', 'subject' => 'Factură', 'from' => [ 'emailAddress' => [ 'address' => 'a@x.ro', 'name' => 'Ana' ] ], 'toRecipients' => [ [ 'emailAddress' => [ 'address' => 'b@y.com' ] ] ],
	    'internetMessageId' => '<abc@x>', 'body' => [ 'contentType' => 'html', 'content' => '<style>p{}</style><p>See <a href="https://x.ro">site</a> &amp; more</p>' ], 'isRead' => false, 'categories' => [ 'Red' ] ]);
	$this->check('Outlook Mail: a message (sender, recipients, Message-ID without < >, the HTML body as text, unread, categories)', [ 'a@x.ro', 'Ana', [ 'b@y.com' ], 'abc@x', 'See site (https://x.ro) & more', false, [ 'Red' ] ],
	    [ $m['from'], $m['from_name'], $m['to'], $m['message_id'], $m['text'], $m['is_read'], $m['categories'] ]);
	$this->check('Teams: a message sent (its HTML as text)', [ 'x1', "Line 1\nLine 2" ], array_values(array_intersect_key($teams::messageOf([ 'id' => 'x1', 'body' => [ 'contentType' => 'html', 'content' => 'Line 1<br>Line 2' ] ]), [ 'id' => 1, 'text' => 1 ])));

	$this->check('Excel: addresses (the cells of an address, bounds; a single cell)', [ 'A1:D20', [ 0, 1, 3, 20 ], [ 1, 2, 1, 2 ], 'B2' ],
	    [ $xl::cellsOf("'My sheet'!A1:D20"), $xl::bounds('A1:D20'), $xl::bounds('b2'), $xl::cellsOf('B2') ]);
	$this->check('Excel: an empty worksheet, empty rows at the end left out', [ true, false, [ [ 'a' ] ] ], [ $xl::isEmptyRange([ 'values' => [ [ '' ] ] ]), $xl::isEmptyRange([ 'values' => [ [ 'x' ] ] ]),
	    $xl::trimEmpty([ [ 'a' ], [ '', null ], [ '' ] ]) ]);
	$this->check('SheetRows: column names and positions (A, Z, AA, XFD; not a column)', [ 0, 25, 26, 16383, 'XFD', -1 ], [ \util\SheetRows::columnIndex('A'), \util\SheetRows::columnIndex('z'),
	    \util\SheetRows::columnIndex('AA'), \util\SheetRows::columnIndex('XFD'), \util\SheetRows::columnName(16383), \util\SheetRows::columnIndex('A1') ]);
	$this->check('SheetRows: objects matched to a header (a new column added)', [ [ 'Name', 'Qty', 'Note' ], [ [ 'a', 1, null ], [ 'b', null, 'x' ] ] ],
	    \util\SheetRows::matrixFor([ [ 'Name' => 'a', 'Qty' => 1 ], [ 'Name' => 'b', 'Note' => 'x' ] ], [ 'Name', 'Qty' ], true));

	//settings and runs: one credential of each kind with a made-up token (Graph refuses it)
	$creds = [];
	try {
	    foreach([ 'CredentialMicrosoftOutlook', 'CredentialMicrosoftCalendar', 'CredentialMicrosoftFiles', 'CredentialMicrosoftTeams' ] as $variant) {
		$c = $om->create($variant, [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => "Check: {$variant} " . uniqid(), 'clientId' => 'x', 'clientSecret' => 'y', 'tenant' => 'common' ]);
		$c->access_token = 'made-up';
		$c->refresh_token = 'made-up';
		$c->expires_at = time() + 3600;
		if (!$c->save()) {
		    $this->fail("Microsoft: the credential {$variant} was not saved: " . json_encode($c->errors()));
		    return;
		}
		$creds[$variant] = (string)$c->_id;
	    }
	    $refused = fn($type, $name, $config, $cred) => implode(' | ', $this->errorsOf("ms {$name}", [ $n('m', 'trigger::manual'), $n('s', $type, $config + [ 'credential' => $cred ]), $e('e1', 'm', 's') ]));
	    $mc = $creds['CredentialMicrosoftOutlook'];
	    $this->check('Outlook Mail: valid (send; a reply needs no recipient or subject; a draft no recipient; search)', [ '', '', '', '' ], [
		$refused('app::outlook-mail', 'send', [ 'to' => 'a@x.ro', 'subject' => 'Hi' ], $mc), $refused('app::outlook-mail', 'reply', [ 'replyTo' => '{{ m.id }}' ], $mc),
		$refused('app::outlook-mail', 'draft', [ 'operation' => 'draft', 'subject' => 'Hi' ], $mc), $refused('app::outlook-mail', 'search', [ 'operation' => 'search' ], $mc) ]);
	    $this->check('Outlook Mail refused: no recipients / subject, modify changing nothing, another kind of credential', [ true, true, true, true ], [
		str_contains($refused('app::outlook-mail', 'noto', [ 'subject' => 'Hi' ], $mc), 'To: required'), str_contains($refused('app::outlook-mail', 'nosubject', [ 'to' => 'a@x.ro' ], $mc), 'Subject: required'),
		str_contains($refused('app::outlook-mail', 'modify', [ 'operation' => 'modify', 'messageId' => 'abc' ], $mc), 'choose what to change'),
		str_contains($refused('app::outlook-mail', 'cred', [ 'operation' => 'folders' ], $creds['CredentialMicrosoftTeams']), 'choose an Outlook Mail credential') ]);
	    $this->check('Outlook Calendar refused: an unknown time zone, an update changing nothing', [ true, true ], [
		str_contains($refused('app::outlook-calendar', 'tz', [ 'timeZone' => 'Mars/Base' ], $creds['CredentialMicrosoftCalendar']), 'Time zone: unknown'),
		str_contains($refused('app::outlook-calendar', 'upd', [ 'operation' => 'update', 'eventId' => 'e1' ], $creds['CredentialMicrosoftCalendar']), 'at least one setting') ]);
	    $this->check('OneDrive refused: a text without a name, a move without a folder or name, sharing with nobody; Excel: no workbook', [ true, true, true, true ], [
		str_contains($refused('app::onedrive', 'up', [ 'operation' => 'upload', 'source' => 'text' ], $creds['CredentialMicrosoftFiles']), 'Name: required'),
		str_contains($refused('app::onedrive', 'mv', [ 'operation' => 'move', 'itemId' => '/a.txt' ], $creds['CredentialMicrosoftFiles']), 'give a folder or a new name'),
		str_contains($refused('app::onedrive', 'sh', [ 'operation' => 'share', 'itemId' => '/a.txt', 'shareWith' => 'people' ], $creds['CredentialMicrosoftFiles']), 'People: required'),
		$refused('app::excel', 'wb', [ 'operation' => 'read' ], $creds['CredentialMicrosoftFiles']) !== '' ]);

	    $runs = [
		[ 'app::outlook-mail', 'Outlook Mail search: ', [ 'operation' => 'search', 'query' => 'from:{{ who }}' ], 'CredentialMicrosoftOutlook', 'outlook' ],
		[ 'app::outlook-calendar', 'Outlook Calendar list: ', [ 'operation' => 'list', 'timeZone' => 'Europe/Bucharest' ], 'CredentialMicrosoftCalendar', 'calendar' ],
		[ 'app::onedrive', 'OneDrive / SharePoint list: ', [ 'operation' => 'list', 'folder' => '/Reports' ], 'CredentialMicrosoftFiles', 'files' ],
		[ 'app::excel', 'Excel read: ', [ 'operation' => 'read', 'workbook' => '/Reports/2026.xlsx' ], 'CredentialMicrosoftFiles', 'excel' ],
		[ 'app::teams', 'Microsoft Teams teams: ', [ 'operation' => 'teams' ], 'CredentialMicrosoftTeams', 'teams' ],
	    ];
	    foreach($runs as [ $type, $prefix, $config, $variant, $var ]) {
		$exe = $this->runFlow("ms {$type} refused token", [ $n('m', 'trigger::manual'), $n('s', $type, $config + [ 'credential' => $creds[$variant], 'onError' => 'output', 'timeout' => 15 ]),
		    $n('ok', 'app::set', [ 'variable' => 'route', 'value' => 'success' ]), $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]),
		    $e('e1', 'm', 's'), $e('e2', 's', 'ok', 0), $e('e3', 's', 'err', 1) ], [ 'who' => 'ana@x.ro' ]);
		$line = (string)self::logLine($exe, $prefix);
		$this->check("{$type}: a refused token -> the `error` output, the variable null, Graph's error logged", [ 'end', 'error', null, true ],
		    [ $exe?->state, $exe?->getVariable('route'), $exe?->getVariable($var, 'unset'), str_contains($line, 'HTTP status 401') ]);
		if ($this->verbose)
		    echo "    {$line}\n";
	    }
	} finally {
	    foreach($creds as $id)
		$om->findOne('Credential', [ '_id' => $om->to_oid($id) ])?->delete();
	}
    },

    //CLD: 2026-11-26T01:00:00+02:00: Entra ID against a fake Microsoft Graph (tests/EntraTestServer.php; plugins\Microsoft\util\Entra::$testing: its address for the sign-in and Graph): values,
    //the credential (a client secret, a certificate's signed assertion, a wrong secret, the form), a 429 waited for, Users (search with ConsistencyLevel, the manager, create with a
    //password made, a duplicate said, update, disable, reset the password, sign out, groups, offboard: groups left but not a dynamic one, licenses removed), Groups (by name,
    //Microsoft 365 ones, create with members, add (already there: fine), remove), Access (licenses by SKU, an app role by name, sign-in methods reset, a temporary access pass),
    //the API step, the AI tools, the change trigger (delta: users created / deleted, members added / removed; subscriptions made and renewed; the address's validation and clientState)
    'entra' => function() {
	$E = \plugins\Microsoft\util\Entra::class;
	$TE = \plugins\Microsoft\models\node\NodeTriggerEntra::class;
	$U = \plugins\Microsoft\models\node\NodeAppEntraUsers::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$thrown = function(\Closure $f) {
	    try {
		$f();
		return 'no error';
	    } catch (\Throwable $x) {
		return $x->getMessage();
	    }
	};
	$pw = $U::newPassword();
	$this->check('entra: values: a user by UPN (encoded) or ID, not one refused, an OData literal, a password made (16, the four kinds)', [
	    'ana%40acme.com', '11111111-1111-1111-1111-111111111111', 'User: a user principal name (ana@acme.com) or an object ID: `ana`', "'O''Brien'", [ 16, true ] ], [
	    \plugins\Microsoft\models\node\NodeAppEntra::userRef('ana@acme.com'), \plugins\Microsoft\models\node\NodeAppEntra::userRef([ 'id' => '11111111-1111-1111-1111-111111111111' ]), $thrown(fn() => \plugins\Microsoft\models\node\NodeAppEntra::userRef('ana')),
	    $E::quote("O'Brien"), [ strlen($pw), (bool)preg_match('/[A-Z]/', $pw) && preg_match('/[a-z]/', $pw) && preg_match('/[0-9]/', $pw) && preg_match('/[^A-Za-z0-9]/', $pw) ] ]);

	$dir = sys_get_temp_dir() . '/qflows-check-entra-' . uniqid();
	@mkdir($dir, 0700, true);
	$pk = openssl_pkey_new([ 'private_key_bits' => 2048 ]);
	$crt = openssl_csr_sign(openssl_csr_new([ 'commonName' => 'qflows-check' ], $pk, [ 'digest_alg' => 'sha256' ]), null, $pk, 30, [ 'digest_alg' => 'sha256' ]);
	openssl_x509_export($crt, $certPem);
	openssl_pkey_export($pk, $keyPem);
	file_put_contents("{$dir}/cert.pem", $certPem);
	$server = $this->startServer('entra', '../../plugins/Microsoft/tests/EntraTestServer.php', $dir, [ 'ENTRA_STATE' => $dir, 'ENTRA_NO_VALIDATION' => '1' ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$E::$testing = "http://127.0.0.1:{$port}";
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$db = fn() => json_decode((string)@file_get_contents("{$dir}/db.json"), true);
	$ANA = '11111111-1111-1111-1111-111111111111';
	$DAN = '22222222-2222-2222-2222-222222222222';
	$SALES = 'aaaaaaaa-0000-0000-0000-000000000001';
	$creds = [];
	$wfs = [];
	$started = [];
	$jobs = [];
	try {
	    $make = function(array $over) use ($om, &$creds) {
		$c = $om->create('CredentialEntra', $over + [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Entra ' . uniqid(), 'tenantId' => 'acme.onmicrosoft.com',
		    'clientId' => '99999999-9999-9999-9999-999999999999' ]);
		if (!$c->validates() || !$c->save()) {
		    $this->fail('entra: the credential was not saved: ' . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		return $om->findById('CredentialEntra', (string)$c->_id);
	    };
	    $sec = $make([ 'auth' => 'secret', 'clientSecret' => 'sec-check' ]);
	    $cer = $make([ 'auth' => 'certificate', 'certificate' => $certPem, 'privateKey' => $keyPem, 'clientId' => '88888888-8888-8888-8888-888888888888' ]);
	    $wrong = $make([ 'auth' => 'secret', 'clientSecret' => 'nope', 'clientId' => '77777777-7777-7777-7777-777777777777' ]);
	    if (!$sec || !$cer || !$wrong)
		return;
	    $bad = $om->create('CredentialEntra', [ 'name' => 'x', 'tenantId' => 'not a tenant', 'clientId' => 'x', 'auth' => 'certificate', 'certificate' => 'no', 'privateKey' => 'no' ]);
	    $bad->validates();
	    file_put_contents("{$dir}/busy.json", '1');
	    $this->check('entra: the form (a tenant, a client ID, a certificate, a private key); Test: the organization (after a 429\'s wait), with a certificate\'s signed assertion; a wrong secret said', [
		[ 'tenantId', 'clientId', 'certificate', 'privateKey' ], 'connected to Acme (acme.com)', 'connected to Acme (acme.com)', 'the sign-in was refused: AADSTS7000215: Invalid client secret provided.' ], [
		array_values(array_intersect([ 'tenantId', 'clientId', 'certificate', 'privateKey' ], array_keys((array)$bad->errors()))), $sec->test(), $cer->test(), $thrown(fn() => $wrong->test()) ]);

	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $sec, $requests) {
		$requests();
		$exe = $this->runFlow("entra {$fq}", [ $n('m', 'trigger::manual'), $n('s', $fq, $cfg + [ 'credential' => (string)$sec->_id, 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 's'), $e('e2', 's', 'err', 1) ], $vars);
		return [ $exe, $requests() ];
	    };

	    //the change trigger, its first check before the changes below (it reads to the end, starts nothing)
	    $save = fn($x) => $x->save();
	    $wf = $this->workflow('entra change', [ $n('t', 'trigger::entra', $TE::initConfig() + [ 'credential' => (string)$sec->_id, 'receive' => 'poll', 'kinds' => array_keys($TE::KINDS),
		'mode' => 'interval', 'every' => 5, 'every_unit' => 'minutes' ]), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ change.kind }}' ]), $e('e1', 't', 's') ]);
	    $this->check('entra: change: the workflow is valid', true, $wf->validates());
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $node = $wf->nodes['t'];
	    [ $s0, $none ] = $TE::check($wf, $node, [], $save);

	    //Users
	    $US = 'app::entra-users';
	    [ $u1, $sentL ] = $step($US, [ 'operation' => 'list', 'search' => 'ana', 'enabled' => 'true', 'variable' => 'x' ]);
	    [ $u2, ] = $step($US, [ 'operation' => 'get', 'user' => 'dan@acme.com', 'withManager' => true, 'variable' => 'x' ]);
	    [ $u3, $sentC ] = $step($US, [ 'operation' => 'create', 'displayName' => 'Eva Marin', 'upn' => 'eva@acme.com', 'department' => 'HR', 'usageLocation' => 'ro', 'more' => '{"employeeId": "4711"}', 'variable' => 'x' ]);
	    $eva = (string)($u3?->getVariable('x')['id'] ?? '');
	    [ $u4, ] = $step($US, [ 'operation' => 'create', 'displayName' => 'Eva', 'upn' => 'eva@acme.com', 'variable' => 'x' ]);
	    [ $u5, ] = $step($US, [ 'operation' => 'update', 'user' => 'eva@acme.com', 'jobTitle' => 'Recruiter', 'variable' => 'x' ]);
	    [ $u6, ] = $step($US, [ 'operation' => 'disable', 'user' => $eva, 'variable' => 'x' ]);
	    [ $u7, ] = $step($US, [ 'operation' => 'resetPassword', 'user' => $eva, 'variable' => 'x' ]);
	    [ $u8, ] = $step($US, [ 'operation' => 'groups', 'user' => 'dan@acme.com', 'variable' => 'x' ]);
	    [ $u9, ] = $step($US, [ 'operation' => 'setManager', 'user' => $eva, 'manager' => 'ana@acme.com', 'variable' => 'x' ]);
	    $this->check('entra: Users list (a search: ConsistencyLevel eventual; enabled only), get with the manager, create (a password made, given back; a usage location in capitals; more properties), '
		. 'the same UPN again: error, update, disable, reset the password (made), the groups, set the manager', [
		[ [ 'ana@acme.com' ], 'eventual' ], [ 'Dan Ionescu', 'ana@acme.com' ], [ 'eva@acme.com', 16, 'RO', '4711', true ], 'error', 'Recruiter', false, [ 16, true ], [ 'Sales', 'Ops', 'All staff' ], $ANA ], [
		[ array_column($u1?->getVariable('x')['items'] ?? [], 'upn'), $sentL[1]['consistency'] ?? ($sentL[0]['consistency'] ?? null) ], [ $u2?->getVariable('x')['displayName'] ?? null, $u2?->getVariable('x')['manager']['upn'] ?? null ],
		[ $u3?->getVariable('x')['upn'] ?? null, strlen((string)($u3?->getVariable('x')['password'] ?? '')), $db()['users'][$eva]['usageLocation'] ?? null, $db()['users'][$eva]['employeeId'] ?? null,
		    $db()['passwords'][$eva]['forceChangePasswordNextSignIn'] ?? null ], $u4?->getVariable('route'), $u5?->getVariable('x')['jobTitle'] ?? null, $u6?->getVariable('x')['enabled'] ?? null,
		[ strlen((string)($u7?->getVariable('x')['password'] ?? '')), $db()['passwords'][$eva]['password'] === ($u7?->getVariable('x')['password'] ?? '-') ], array_column($u8?->getVariable('x')['items'] ?? [], 'displayName'),
		$db()['managers'][$eva] ?? null ]);

	    //Access
	    $A = 'app::entra-access';
	    [ $a1, ] = $step($A, [ 'operation' => 'skus', 'variable' => 'x' ]);
	    [ $a2, ] = $step($A, [ 'operation' => 'assignLicense', 'user' => 'ana@acme.com', 'sku' => 'spe_e3', 'variable' => 'x' ]);
	    [ $a3, ] = $step($A, [ 'operation' => 'assignApp', 'user' => 'ana@acme.com', 'app' => 'Payroll', 'role' => 'viewer', 'variable' => 'x' ]);
	    [ $a4, ] = $step($A, [ 'operation' => 'assignApp', 'user' => 'ana@acme.com', 'app' => 'Payroll', 'role' => 'Admin', 'variable' => 'x' ]);
	    [ $a5, ] = $step($A, [ 'operation' => 'appRoles', 'user' => 'ana@acme.com', 'variable' => 'x' ]);
	    [ $a6, ] = $step($A, [ 'operation' => 'removeApp', 'user' => 'ana@acme.com', 'app' => 'Payroll', 'variable' => 'x' ]);
	    [ $a7, ] = $step($A, [ 'operation' => 'methods', 'user' => 'dan@acme.com', 'variable' => 'x' ]);
	    [ $a8, ] = $step($A, [ 'operation' => 'resetMfa', 'user' => 'dan@acme.com', 'variable' => 'x' ]);
	    [ $a9, ] = $step($A, [ 'operation' => 'createTap', 'user' => 'dan@acme.com', 'minutes' => 120, 'variable' => 'x' ]);
	    $this->check('entra: Access: the tenant\'s licenses (9 available), assign one by part number, an app role by its value (another: error), the user\'s apps, removed; sign-in methods, '
		. 'reset (the password kept), a temporary access pass', [
		[ 'SPE_E3', 9 ], [ 'sku-e3-0000-0000-0000-000000000000' ], [ 'role0000-0000-0000-0000-000000000001', 'error' ], [ 'Payroll' ], 1, 3, [ [ 'phoneAuthenticationMethod', 'microsoftAuthenticatorAuthenticationMethod' ], [ 'pwd' ] ],
		[ 'TAP-12345', 120 ] ], [
		[ $a1?->getVariable('x')['items'][0]['sku'] ?? null, $a1?->getVariable('x')['items'][0]['available'] ?? null ], $db()['licenses'][$ANA] ?? null, [ $a3?->getVariable('x')['roleId'] ?? null, $a4?->getVariable('route') ],
		array_column($a5?->getVariable('x')['items'] ?? [], 'app'), $a6?->getVariable('x')['removed'] ?? null, $a7?->getVariable('x')['count'] ?? null,
		[ $a8?->getVariable('x')['removed'] ?? null, array_column($db()['methods'][$DAN] ?? [], 'id') ], [ $a9?->getVariable('x')['pass'] ?? null, $a9?->getVariable('x')['minutes'] ?? null ] ]);

	    //Groups
	    $G = 'app::entra-groups';
	    [ $g1, ] = $step($G, [ 'operation' => 'list', 'kind' => 'microsoft365', 'variable' => 'x' ]);
	    [ $g2, ] = $step($G, [ 'operation' => 'get', 'group' => 'Sales', 'variable' => 'x' ]);
	    [ $g3, $sentG ] = $step($G, [ 'operation' => 'create', 'displayName' => 'Incident 4711', 'users' => '{{ who }}', 'ownersOf' => 'ana@acme.com', 'variable' => 'x' ], [ 'who' => [ 'ana@acme.com', $DAN ] ]);
	    [ $g4, ] = $step($G, [ 'operation' => 'addMembers', 'group' => 'Sales', 'users' => 'eva@acme.com, dan@acme.com', 'variable' => 'x' ]);
	    [ $g5, ] = $step($G, [ 'operation' => 'members', 'group' => $SALES, 'variable' => 'x' ]);
	    [ $g6, ] = $step($G, [ 'operation' => 'removeMember', 'group' => 'Sales', 'user' => 'eva@acme.com', 'variable' => 'x' ]);
	    [ $g7, ] = $step($G, [ 'operation' => 'get', 'group' => 'Nope', 'variable' => 'x' ]);
	    $this->check('entra: Groups: Microsoft 365 ones, one by name (security), create (members and an owner bound, a mail nickname from the name), add (one already there: fine), the members, remove one; '
		. 'no such group: error', [
		[ 'Ops' ], [ 'Sales', 'security' ], [ 'security', 'Incident-4711', 2, 1 ], [ [ $eva ], [ $DAN ] ], [ 'Dan Ionescu', 'Eva Marin' ], $eva, 'error' ], [
		array_column($g1?->getVariable('x')['items'] ?? [], 'displayName'), [ $g2?->getVariable('x')['displayName'] ?? null, $g2?->getVariable('x')['kind'] ?? null ],
		[ $g3?->getVariable('x')['kind'] ?? null, $sentG[count($sentG) - 1]['body']['mailNickname'] ?? null, count($sentG[count($sentG) - 1]['body']['members@odata.bind'] ?? []), count($sentG[count($sentG) - 1]['body']['owners@odata.bind'] ?? []) ],
		[ $g4?->getVariable('x')['added'] ?? null, $g4?->getVariable('x')['already'] ?? null ], array_column($g5?->getVariable('x')['items'] ?? [], 'displayName'), $g6?->getVariable('x')['removed'] ?? null, $g7?->getVariable('route') ]);

	    //offboard, the API step, the tools
	    [ $o1, ] = $step($US, [ 'operation' => 'offboard', 'user' => 'dan@acme.com', 'removeManager' => true, 'variable' => 'x' ]);
	    [ $api, ] = $step('app::entra-api', [ 'operation' => 'request', 'method' => 'GET', 'path' => '/organization', 'variable' => 'z' ]);
	    [ $apiBad, ] = $step('app::entra-api', [ 'operation' => 'request', 'method' => 'GET', 'path' => '/users/../x', 'variable' => 'z' ]);
	    $ops = \util\agent\Tools::operations('entra');
	    $o = $o1?->getVariable('x') ?? [];
	    $this->check('entra: Users offboard: disabled, signed out, the groups left (not the dynamic one), the licenses and the manager removed; API: any path; .. refused; as AI tools', [
		[ true, true, [ 'Sales', 'Ops', 'Incident 4711' ], [ 'All staff' ], [ 'SPE_E3' ], true, [], false, true ], [ 'Acme', 'error' ], [ true, false, false, true ] ], [
		[ $o['disabled'] ?? null, $o['sessionsRevoked'] ?? null, $o['groupsRemoved'] ?? null, $o['groupsKept'] ?? null, $o['licensesRemoved'] ?? null, $o['managerRemoved'] ?? null, $o['errors'] ?? null,
		    $db()['users'][$DAN]['accountEnabled'] ?? null, in_array($DAN, $db()['revoked'] ?? [], true) ], [ $api?->getVariable('z')['data']['value'][0]['displayName'] ?? null, $apiBad?->getVariable('route') ],
		[ $ops['entra_users_offboard']['writes'] ?? null, $ops['entra_users_get']['writes'] ?? null, $ops['entra_groups_members']['writes'] ?? null, $ops['entra_access_reset_mfa']['writes'] ?? null ] ]);

	    //the change trigger: what changed since its first check (a delta query gives an object's state now: the deletion is read apart)
	    [ $s1, $changes ] = $TE::check($wf, $node, $s0, $save);
	    [ $d1, ] = $step($US, [ 'operation' => 'delete', 'user' => 'eva@acme.com', 'variable' => 'x' ]);
	    [ $s2, $deleted ] = $TE::check($wf, $node, $s1, $save);
	    [ , $again ] = $TE::check($wf, $node, $s2, $save);
	    $started = array_merge($started, $changes, $deleted, $again);
	    $kinds = array_map(fn($x) => [ $x->getVariable('change')['kind'] ?? null, $x->getVariable('change')['user']['upn'] ?? $x->getVariable('change')['user']['id'] ?? null, $x->getVariable('change')['group']['displayName'] ?? null ], $changes);
	    $only = $node;
	    $only['config']['kinds'] = [ 'memberRemoved' ];
	    $only['config']['groups'] = 'Ops';
	    [ , $opsOnly ] = $TE::check($wf, $only, [ 'since' => $s0['since'], 'groups' => $s0['groups'] ], $save);
	    $started = array_merge($started, $opsOnly);
	    $this->check('entra: change: the first check reads to the end and starts nothing; then: a user created (its UPN), changed, deleted; members added (with the user) and removed (with the group\'s name); '
		. 'checked again: none; only members removed from Ops', [
		[ [], true, true, true, true, true, [ 'userDeleted', $eva ] ], [], [ [ 'memberRemoved', $DAN, 'Ops' ] ] ], [
		[ $none, in_array([ 'userCreated', 'eva@acme.com', null ], $kinds, true), in_array([ 'userUpdated', 'dan@acme.com', null ], $kinds, true),
		    in_array([ 'memberAdded', 'eva@acme.com', 'Sales' ], $kinds, true), in_array([ 'memberRemoved', $eva, 'Sales' ], $kinds, true), in_array([ 'memberRemoved', $DAN, 'Ops' ], $kinds, true),
		    array_values(array_unique(array_map(fn($x) => $x->getVariable('change')['kind'] . ' ' . ($x->getVariable('change')['user']['id'] ?? ''), $deleted)))
			=== [ 'userDeleted ' . $eva ] ? [ 'userDeleted', $eva ] : array_map(fn($x) => $x->getVariable('change')['kind'], $deleted) ], $again,
		array_map(fn($x) => [ $x->getVariable('change')['kind'] ?? null, $x->getVariable('change')['user']['id'] ?? null, $x->getVariable('change')['group']['displayName'] ?? null ], $opsOnly) ]);

	    //notifications: the subscriptions, their renewal
	    $nnode = array_replace_recursive($node, [ 'config' => [ 'receive' => 'notifications' ] ]);
	    [ $n1, $nr1 ] = $TE::check($wf, $nnode, $s2, $save);
	    $subs1 = $db()['subs'] ?? [];
	    $n1['subs'][0]['expires'] = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
	    $unode = $nnode;
	    $unode['config']['kinds'] = [ 'userCreated' ];
	    [ $n2, $nr2 ] = $TE::check($wf, $unode, $n1, $save);
	    $started = array_merge($started, $nr1, $nr2);
	    $subs2 = $db()['subs'] ?? [];
	    $this->check('entra: change: notifications: subscriptions to users and groups (the step\'s address and secret), hourly checks; one ending within a day renewed, one no longer needed deleted', [
		[ [ 'users', 'groups' ], true, true ], [ true, [ 'users' ] ], [ true, false ] ], [
		[ array_column(array_values($subs1), 'resource'), (array_values($subs1)[0]['notificationUrl'] ?? '') === $node['config']['url'], (array_values($subs1)[0]['clientState'] ?? '') === $node['config']['secret'] ],
		[ !empty(array_values($subs2)[0]['renewed']), array_column(array_values($subs2), 'resource') ],
		[ $TE::matches([ 'receive' => 'notifications' ], new \DateTimeImmutable('2026-11-25 10:07:00')), $TE::matches([ 'receive' => 'notifications' ], new \DateTimeImmutable('2026-11-25 10:08:00')) ] ]);

	    //the address
	    $init = $TE::initConfig();
	    $ev = $this->workflow('entra notifications', [ $n('t', 'trigger::entra', $init + [ 'credential' => (string)$sec->_id, 'receive' => 'notifications', 'kinds' => [ 'userCreated' ] ]),
		$n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ change.kind }}' ]), $e('e1', 't', 's') ]);
	    $ev->save();
	    $this->created[] = $ev->_id;
	    $wfs[] = $ev;
	    $version = $om->create('WfVersion', [ 'aid' => $ev->aid, 'project' => $ev->project, 'wf' => $ev->_id, 'number' => 1, 'name' => (string)$ev->name, 'nodes' => $ev->nodes ]);
	    $version->save();
	    $ev->version = $version->_id;
	    $ev->status = \models\Workflow::PUBLISHED;
	    $ev->save();
	    $host = (string)parse_url($init['url'], PHP_URL_HOST);
	    $post = function($url, $body, $method = 'POST') use ($host) {
		$ch = curl_init($url);
		curl_setopt_array($ch, [ CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => [ 'Content-Type: application/json' ],
		    CURLOPT_RESOLVE => [ "{$host}:443:127.0.0.1" ], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0 ]);
		$answer = (string)curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return [ $status, $answer ];
	    };
	    [ $status, $echo ] = $post($init['url'] . '?validationToken=Validation%3A%20abc', '');
	    if ($status === 0) {
		echo "  skipped: the change trigger's address (this installation's web server cannot be reached from here)\n";
	    } else {
		[ $wrongState ] = $post($init['url'], json_encode([ 'value' => [ [ 'clientState' => 'wrong', 'changeType' => 'created', 'resource' => 'users/x' ] ] ]));
		[ $okStatus, $answer ] = $post($init['url'], json_encode([ 'value' => [ [ 'clientState' => $init['secret'], 'changeType' => 'created', 'resource' => 'users/x' ] ] ]));
		$jobs = iterator_to_array($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::run', 'job_data.wf' => (string)$ev->_id ]), false);
		//a running daemon may have taken the job already: its state said, not counted
		$this->check('entra: change: the address: the validation token answered as text; a wrong clientState refused; a notification: the step\'s check queued (202)', [
		    [ 200, 'Validation: abc' ], 401, [ 202, 'queued' ] ], [ [ $status, $echo ], $wrongState, [ $okStatus, json_decode($answer, true)['state'] ?? null ] ]);
	    }
	} finally {
	    $E::$testing = null;
	    foreach($jobs as $j)
		$j->delete();
	    foreach($started as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf) {
		\models\TriggerState::beforeWorkflowDelete($wf);
		foreach($om->find('WfVersion', [ 'wf' => $wf->_id ]) as $v)
		    $v->delete();
	    }
	    foreach($creds as $c)
		$c->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
    //Hyper-V against a fake host behind WinRM (tests/HyperVTestServer.php; util\WinRM::$testing: http, no address guard): the client (the WS-Management
    //address, PowerShell quoting, the script's wrapper with $P as data, PowerShell's errors from CLIXML; a shell made, the command run without cmd.exe, a Receive that timed out received
    //again, the output in parts, the shell deleted), the credential's test, the steps (VMs by name, * patterns; start when running is done; a shutdown that does not end: an error, or
    //turned off; delete refused while running; checkpoints: list, create, restore, remove, prune; volumes low on space; events; PowerShell with parameters, its error), the VM state
    //trigger (its first check notes the VMs; a VM that stops starts a run, once; passing states are no change; replication health; a recovery)
    'hyperV' => function() {
	$W = \util\WinRM::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$wrapped = $W::wrap('x', 'Get-VM', [ 'name' => "it's {{ x }}; Remove-VM" ]);
	$this->check('hyperv: the WS-Management address; a PowerShell string literal (quotes doubled, smart quotes too); the parameters as data in the wrapper; PowerShell\'s errors from CLIXML', [
	    'https://hv01:5986/wsman', 'https://hv01:5986/wsman', "'it''s ‘‘x’’'", true, "The term 'Get-Thing' is not recognized as the name of a cmdlet." ], [
	    $W::endpoint('https://hv01:5986/'), $W::endpoint('https://hv01:5986/wsman'), $W::quote("it's ‘x’"),
	    str_contains($wrapped, "\$P = ConvertFrom-Json '{\"name\":\"it''s {{ x }}; Remove-VM\"}'\n"),
	    $W::errorText("#< CLIXML\r\n<Objs><S S=\"Error\">The term 'Get-Thing' is not recognized_x000D__x000A_</S><S S=\"Error\">as the name of a cmdlet.</S></Objs>") ]);

	$dir = sys_get_temp_dir() . '/qflows-check-hv-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('hyperv', '../../plugins/Microsoft/tests/HyperVTestServer.php', $dir, [ 'HV_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$W::$testing = true;
	$scripts = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/scripts.jsonl"))));
	    @unlink("{$dir}/scripts.jsonl");
	    return $list;
	};
	$setVm = function($name, array $set) use ($dir) {
	    $st = json_decode((string)file_get_contents("{$dir}/state.json"), true);
	    foreach($st['vms'] as &$v)
		if ($v['name'] === $name)
		    $v = $set + $v;
	    unset($v);
	    file_put_contents("{$dir}/state.json", json_encode($st));
	};
	$thrown = function(\Closure $f) {
	    try {
		$f();
		return 'no error';
	    } catch (\Throwable $e) {
		return $e->getMessage();
	    }
	};
	$creds = [];
	$wfs = [];
	$started = [];
	try {
	    $make = function($password) use ($om, $port, &$creds) {
		$c = $om->create('CredentialHyperV', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Hyper-V ' . uniqid(),
		    'serverUrl' => "https://127.0.0.1:{$port}", 'username' => 'hv\\automation', 'password' => $password, 'authMethod' => 'basic' ]);
		if (!$c->validates() || !$c->save()) {
		    $this->fail('hyperv: the credential was not saved: ' . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		$c->serverUrl = "http://127.0.0.1:{$port}";
		$c->save([ 'validate' => false ]);
		return $om->findById('CredentialHyperV', (string)$c->_id);
	    };
	    $cred = $make('s3cret');
	    $wrong = $make('nope');
	    if (!$cred || !$wrong)
		return;
	    $bad = $om->create('CredentialHyperV', [ 'name' => 'x', 'serverUrl' => 'http://hv01:5985', 'username' => 'a', 'password' => 's' ]);
	    $bad->validates();
	    $scripts();
	    $test = $cred->test();
	    $sent = $scripts();
	    $state = json_decode((string)file_get_contents("{$dir}/state.json"), true);
	    $this->check('hyperv: the form (an https address); Test: the host, its Windows, its VMs; powershell.exe without cmd.exe, UTF-8; the shell deleted after; a wrong password: said so', [
		[ 'serverUrl' ], 'connected to HV01, Microsoft Windows Server 2022 Datacenter (10.0.20348), 3 VMs', [ 'test', 'powershell.exe', 'TRUE', '65001' ], [], true ], [
		array_values(array_intersect([ 'serverUrl' ], array_keys((array)$bad->errors()))), $test,
		[ $sent[0]['name'] ?? null, $sent[0]['command'] ?? null, $sent[0]['options']['WINRS_SKIP_CMD_SHELL'] ?? null, $sent[0]['shell']['WINRS_CODEPAGE'] ?? null ],
		array_keys((array)($state['shells'] ?? [])), str_contains($thrown(fn() => $wrong->test()), 'sign-in refused (HTTP status 401)') ]);

	    $id = (string)$cred->_id;
	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $id, $scripts) {
		$scripts();
		$exe = $this->runFlow("hyperv {$fq}", [ $n('m', 'trigger::manual'), $n('c', $fq, $cfg + [ 'credential' => $id, 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 'c'), $e('e2', 'c', 'err', 1) ], $vars);
		return [ $exe, $scripts() ];
	    };
	    $names = fn($exe, $var) => array_column((array)($exe?->getVariable($var)['items'] ?? []), 'name');

	    //VMs
	    [ $l1, $s1 ] = $step('app::hyperv-vms', [ 'operation' => 'list', 'names' => "web*\n", 'variable' => 'v' ]);
	    [ $l2, ] = $step('app::hyperv-vms', [ 'operation' => 'list', 'state' => 'Running', 'variable' => 'v' ]);
	    [ $g1, $sg ] = $step('app::hyperv-vms', [ 'operation' => 'get', 'vm' => '{{ which }}', 'variable' => 'v' ], [ 'which' => "web01'; Stop-Computer; '" ]);
	    $this->check('hyperv: VMs list: patterns and a state, the names given as $P; a name from an expression stays data: no VM of that name (the error output)', [
		[ 'web01', 'web02' ], [ 'db01', 'web01' ], [ 'web*' ], [ 'error', "web01'; Stop-Computer; '" ], true ], [
		$names($l1, 'v'), $names($l2, 'v'), $s1[0]['params']['names'] ?? null, [ $g1?->getVariable('route'), $sg[0]['params']['vm'] ?? null ], $sg[0]['helpers'] ?? null ]);
	    [ $a1, ] = $step('app::hyperv-vms', [ 'operation' => 'start', 'vm' => 'web01', 'variable' => 'p' ]);
	    [ $a2, ] = $step('app::hyperv-vms', [ 'operation' => 'start', 'vm' => '22222222-2222-2222-2222-222222222222', 'variable' => 'p' ]);
	    [ $sd1, ] = $step('app::hyperv-vms', [ 'operation' => 'shutdown', 'vm' => 'db01', 'wait' => 30 ]);
	    [ $sd2, $ss ] = $step('app::hyperv-vms', [ 'operation' => 'shutdown', 'vm' => 'db01', 'wait' => 30, 'turnOff' => true, 'variable' => 'p' ]);
	    $this->check('hyperv: VMs start: running already is done; by ID; a shutdown that does not end: the error output, or turned off when chosen', [
		[ true, 'Running' ], [ false, 'Running' ], [ 'error', true ], [ 'Off', true, 30, true ] ], [
		[ $a1?->getVariable('p')['already'] ?? null, $a1?->getVariable('p')['state'] ?? null ], [ $a2?->getVariable('p')['already'] ?? null, $a2?->getVariable('p')['state'] ?? null ],
		[ $sd1?->getVariable('route'), str_contains((string)self::logLine($sd1, 'Hyper-V VMs shutdown: '), 'the guest OS did not shut down within 30 s') ],
		[ $sd2?->getVariable('p')['state'] ?? null, $sd2?->getVariable('p')['forced'] ?? null, $ss[0]['params']['wait'] ?? null, $ss[0]['params']['turnOff'] ?? null ] ]);
	    [ $nw, ] = $step('app::hyperv-vms', [ 'operation' => 'network', 'vm' => 'web01', 'variable' => 'i' ]);
	    [ $d1, ] = $step('app::hyperv-vms', [ 'operation' => 'delete', 'vm' => 'web01' ]);
	    [ $d2, ] = $step('app::hyperv-vms', [ 'operation' => 'delete', 'vm' => 'db01', 'disks' => true, 'variable' => 'd' ]);
	    $this->check('hyperv: VMs network adapters with their addresses; delete a running VM: the error output; delete an off VM with its disks', [
		[ '10.0.2.10', 'fe80::1' ], [ 'error', true ], [ true, [ 'D:\\Hyper-V\\Disks\\db01.vhdx' ] ] ], [
		$nw?->getVariable('i')[0]['ipAddresses'] ?? null, [ $d1?->getVariable('route'), str_contains((string)self::logLine($d1, 'Hyper-V VMs delete: '), "VM 'web01' is Running: turn it off first") ],
		[ $d2?->getVariable('d')['deleted'] ?? null, $d2?->getVariable('d')['disksDeleted'] ?? null ] ]);

	    //checkpoints
	    [ $cl, ] = $step('app::hyperv-checkpoints', [ 'operation' => 'list', 'vm' => 'web01', 'variable' => 'c' ]);
	    [ $cc, $sc ] = $step('app::hyperv-checkpoints', [ 'operation' => 'create', 'vm' => 'web01', 'cpName' => 'Before {{ t }}', 'variable' => 'c' ], [ 't' => 'T-9' ]);
	    [ $cr, ] = $step('app::hyperv-checkpoints', [ 'operation' => 'restore', 'vm' => 'web01', 'checkpoint' => 'Before patch', 'variable' => 'c' ]);
	    [ $cm, ] = $step('app::hyperv-checkpoints', [ 'operation' => 'remove', 'vm' => 'web01', 'checkpoint' => 'Base', 'variable' => 'c' ]);
	    [ $cx, ] = $step('app::hyperv-checkpoints', [ 'operation' => 'remove', 'vm' => 'web01', 'checkpoint' => 'Nope' ]);
	    [ $cp, ] = $step('app::hyperv-checkpoints', [ 'operation' => 'prune', 'vm' => 'web01', 'days' => '7', 'pattern' => 'Before*', 'variable' => 'c' ]);
	    [ $cl2, ] = $step('app::hyperv-checkpoints', [ 'operation' => 'list', 'vm' => 'web01', 'variable' => 'c' ]);
	    $this->check('hyperv: Checkpoints list (the current one marked); create with an expression; restore; remove; one that does not exist: the error output; prune: old ones named so; what is left', [
		[ [ 'Base', false ], [ 'Before patch', false ], [ 'Recent', true ] ], [ 'Before T-9', true ], 'Before patch', 'Base', 'error', [ 'Before patch' ], [ 'Recent', 'Before T-9' ] ], [
		array_map(fn($c) => [ $c['name'], $c['current'] ], $cl?->getVariable('c')['items'] ?? []), [ $cc?->getVariable('c')['name'] ?? null, $cc?->getVariable('c')['current'] ?? null ],
		$cr?->getVariable('c')['name'] ?? null, $cm?->getVariable('c')['name'] ?? null, $cx?->getVariable('route'), array_column($cp?->getVariable('c')['removed'] ?? [], 'name'),
		$names($cl2, 'c') ]);

	    //host
	    [ $h1, ] = $step('app::hyperv-host', [ 'operation' => 'host', 'variable' => 'h' ]);
	    [ $h2, ] = $step('app::hyperv-host', [ 'operation' => 'volumes', 'lowPercent' => 10, 'variable' => 'h' ]);
	    [ $h3, $sh ] = $step('app::hyperv-host', [ 'operation' => 'events', 'hours' => 12, 'level' => 'errors', 'maxItems' => 1, 'variable' => 'h' ]);
	    $this->check('hyperv: Host: memory free in percent; volumes low on space; events of the last hours, at most N (truncated)', [
		25.0, [ [ 'C:', 30.0, false ], [ 'D:', 5.0, true ] ], [ 1, true, 12, 'errors', 2 ] ], [
		$h1?->getVariable('h')['memoryFreePercent'] ?? null, array_map(fn($d) => [ $d['drive'], $d['freePercent'], $d['lowOnSpace'] ], $h2?->getVariable('h')['items'] ?? []),
		[ $h3?->getVariable('h')['count'] ?? null, $h3?->getVariable('h')['truncated'] ?? null, $sh[0]['params']['hours'] ?? null, $sh[0]['params']['level'] ?? null, $sh[0]['params']['max'] ?? null ] ]);

	    //PowerShell
	    [ $p1, ] = $step('app::hyperv-powershell', [ 'script' => 'Get-VM', 'parameters' => '{"name": "{{ who }}"}', 'variable' => 'r' ], [ 'who' => 'web01' ]);
	    [ $p2, ] = $step('app::hyperv-powershell', [ 'script' => 'Get-Thing', 'parameters' => '{"fail": true}' ]);
	    $this->check('hyperv: PowerShell: the parameters (an expression) as $P; a script whose output is not JSON: the error output with PowerShell\'s message', [ [ 'name' => 'web01' ], 'error', true ], [
		$p1?->getVariable('r')['echo'] ?? null, $p2?->getVariable('route'), str_contains((string)self::logLine($p2, 'Hyper-V PowerShell run: '), "PowerShell: The term 'Get-Thing' is not recognized") ]);

	    //the VM state trigger
	    $wf = $this->workflow('hyperv state', [ $n('t', 'trigger::hyperv', [ 'credential' => $id, 'when' => 'stops', 'replication' => true, 'recoveries' => true, 'runs' => 'each', 'variable' => 'ev',
		'mode' => 'interval', 'every' => 2, 'every_unit' => 'minutes' ]), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ ev.event }}' ]), $e('e1', 't', 's') ]);
	    $this->check('hyperv: the VM state trigger\'s workflow is valid', true, $wf->validates());
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $T = \plugins\Microsoft\models\node\NodeTriggerHyperV::class;
	    $node = $wf->nodes['t'];
	    //now: web01 Running, web02 Running (started above); db01 deleted
	    [ $d0, $r0 ] = $T::check($wf, $node, []);
	    $setVm('web01', [ 'state' => 'Stopping' ]);
	    $setVm('web02', [ 'state' => 'Off' ]);
	    [ $d1, $r1 ] = $T::check($wf, $node, $d0);
	    $setVm('web01', [ 'state' => 'Off', 'health' => 'Critical' ]);
	    [ $d2, $r2 ] = $T::check($wf, $node, $d1);
	    [ $d3, $r3 ] = $T::check($wf, $node, $d2);
	    $setVm('web01', [ 'state' => 'Running', 'health' => 'Normal' ]);
	    [ $d4, $r4 ] = $T::check($wf, $node, $d3);
	    $started = array_merge($started, $r0, $r1, $r2, $r3, $r4);
	    $show = fn($runs) => array_map(fn($x) => [ $x->getVariable('ev')['event'] ?? null, $x->getVariable('ev')['vm']['name'] ?? null, $x->getVariable('ev')['from'] ?? null, $x->getVariable('ev')['to'] ?? null ], $runs);
	    $this->check('hyperv: VM state trigger: the first check notes the VMs; a VM that stops starts a run (Stopping is no change yet); then off with replication Critical; once; '
		. 'running again and Normal: recoveries', [ [], [ [ 'stopped', 'web02', 'Running', 'Off' ] ], [ [ 'stopped', 'web01', 'Running', 'Off' ], [ 'replication', 'web01', 'Normal', 'Critical' ] ], [],
		[ [ 'recovery', 'web01', 'Off', 'Running' ], [ 'recovery', 'web01', 'Critical', 'Normal' ] ] ], [ $show($r0), $show($r1), $show($r2), $show($r3), $show($r4) ]);
	    $this->check('hyperv: VM state trigger: the runs queued, at the trigger', [ 'new', 'hyperv' ], [ $r1[0]?->state, $r1[0]?->trigger ]);
	    $now = $T::startNow($wf, $node);
	    $started = array_merge($started, $now['executions'] ?? []);
	    $this->check('hyperv: VM state trigger: Run in the designer: a VM that is not running', [ 1, 'web02', 'stopped' ], [ count($now['executions'] ?? []),
		($now['executions'][0] ?? null)?->getVariable('ev')['vm']['name'] ?? null, ($now['executions'][0] ?? null)?->getVariable('ev')['event'] ?? null ]);
	} finally {
	    $W::$testing = false;
	    foreach($started as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf)
		\models\TriggerState::beforeWorkflowDelete($wf);
	    foreach($creds as $c)
		$c->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
    //Microsoft Intune against a fake sign-in and Graph (tests/IntuneTestServer.php; plugins\Microsoft\util\Intune::$testing: its address for both): values
    //(OData quoting, filters, Intune's JSON error messages), the credential (client credentials, a wrong secret said), a token kept and asked again after a 401, a 429 waited for,
    //Devices (filters, a device by name or serial number, apps, compliance states, remote actions and their bodies, delete), Policies, Apps (assignments added once and removed),
    //Autopilot (import and its state, update, delete), the API step, the device trigger (enrolled: floor, seen; noncompliant: the set compared)
    'intune' => function() {
	$IN = \plugins\Microsoft\util\Intune::class;
	$D = \plugins\Microsoft\models\node\NodeAppIntuneDevices::class;
	$TI = \plugins\Microsoft\models\node\NodeTriggerIntune::class;
	$om = \V::app()->om;
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$this->check('intune: values: an OData literal, filters joined, an id of an item, Intune\'s error message (its JSON\'s Message), a path below /v1.0, the trigger\'s filter', [
	    "'O''Brien'", "(a eq 'x') and (b)", 'x-1', 'Defender scan is only supported (BadRequest)', 'https://graph.microsoft.com/v1.0/deviceManagement/managedDevices?$top=5',
	    "(operatingSystem eq 'Windows') and (managedDeviceOwnerType eq 'company') and (complianceState eq 'noncompliant')" ], [
	    $IN::quote("O'Brien"), \plugins\Microsoft\models\node\NodeAppIntune::filter([ "a eq 'x'", '', 'b' ]), $IN::id([ 'id' => 'x-1' ]),
	    $IN::message([ 'error' => [ 'code' => 'BadRequest', 'message' => json_encode([ '_version' => 3, 'Message' => 'Defender scan is only supported - Operation ID (for customer support): 1' ]) ] ]),
	    $IN::url('/deviceManagement/managedDevices', [ '$top' => 5, '$filter' => '' ]),
	    $TI::filter([ 'os' => 'Windows', 'ownership' => 'company' ], "complianceState eq 'noncompliant'") ]);

	$dir = sys_get_temp_dir() . '/qflows-check-intune-' . uniqid();
	@mkdir($dir, 0700, true);
	$server = $this->startServer('intune', '../../plugins/Microsoft/tests/IntuneTestServer.php', $dir, [ 'INTUNE_STATE' => $dir ]);
	if (!$server)
	    return;
	[ $port, $proc ] = $server;
	$IN::$testing = "http://127.0.0.1:{$port}";
	$IN::forgetTokens();
	$requests = function() use ($dir) {
	    $list = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents("{$dir}/requests.jsonl"))));
	    @unlink("{$dir}/requests.jsonl");
	    return $list;
	};
	$db = fn() => json_decode((string)@file_get_contents("{$dir}/db.json"), true);
	$creds = [];
	$wfs = [];
	$started = [];
	try {
	    $make = function(array $over) use ($om, &$creds) {
		$c = $om->create('CredentialIntune', $over + [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Intune ' . uniqid(), 'tenant' => 'contoso.onmicrosoft.com',
		    'clientId' => '11111111-2222-3333-4444-555555555555' ]);
		if (!$c->validates() || !$c->save()) {
		    $this->fail('intune: the credential was not saved: ' . json_encode($c->errors()));
		    return null;
		}
		$creds[] = $c;
		return $om->findById('CredentialIntune', (string)$c->_id);
	    };
	    $ok = $make([ 'clientSecret' => 'sec-ok' ]);
	    $wrong = $make([ 'clientSecret' => 'nope' ]);
	    if (!$ok || !$wrong)
		return;
	    $bad = $om->create('CredentialIntune', [ 'name' => 'x', 'tenant' => 'contoso.onmicrosoft.com', 'clientId' => 'not-a-guid' ]);
	    $bad->validates();
	    $badKeys = array_values(array_intersect([ 'clientId', 'clientSecret' ], array_keys((array)$bad->errors())));
	    $requests();
	    $tt = $ok->test();
	    $sent = $requests();
	    $thrown = function(\Closure $f) {
		try {
		    $f();
		    return 'no error';
		} catch (\Throwable $x) {
		    return $x->getMessage();
		}
	    };
	    $this->check('intune: the form (a client ID is a GUID, the secret required); Test: client credentials for Graph\'s .default scope, the tenant\'s devices; a wrong secret said', [
		[ 'clientId', 'clientSecret' ], 'connected to Intune: 4 enrolled devices (2 Windows, 1 macOS, 1 iOS / iPadOS)', [ '/contoso.onmicrosoft.com/oauth2/v2.0/token', 'client_credentials', 'Bearer tok-1' ],
		'Microsoft refused the sign-in: AADSTS7000215: Invalid client secret provided.' ], [
		$badKeys, $tt, [ $sent[0]['path'] ?? null, $sent[0]['body']['grant_type'] ?? null, $sent[1]['auth'] ?? null ], $thrown(fn() => $wrong->test()) ]);

	    $step = function($fq, $cfg, $vars = []) use ($n, $e, $ok, $requests) {
		$requests();
		$exe = $this->runFlow("intune {$fq}", [ $n('m', 'trigger::manual'), $n('s', $fq, $cfg + [ 'credential' => (string)$ok->_id, 'onError' => 'output' ]),
		    $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 's'), $e('e2', 's', 'err', 1) ], $vars);
		return [ $exe, $requests() ];
	    };
	    $logOf = fn($exe, $prefix) => preg_replace('/ \(\d+ ms\)$/', '', str_replace($prefix, '', (string)self::logLine($exe, $prefix)));
	    $DV = 'app::intune-devices';

	    //devices
	    [ $l1, $sent ] = $step($DV, [ 'operation' => 'list', 'os' => 'Windows', 'compliance' => 'noncompliant', 'variable' => 'd' ]);
	    [ $l2, ] = $step($DV, [ 'operation' => 'list', 'user' => 'ana@contoso.com', 'variable' => 'd' ]);
	    [ $l3, ] = $step($DV, [ 'operation' => 'list', 'name' => 'laptop', 'maxItems' => 2, 'variable' => 'd' ]);
	    [ $g1, $sent2 ] = $step($DV, [ 'operation' => 'get', 'device' => 'SN-C3', 'variable' => 'd' ]);
	    [ $g2, ] = $step($DV, [ 'operation' => 'get', 'device' => 'LAPTOP-02', 'variable' => 'd' ]);
	    [ $ap, ] = $step($DV, [ 'operation' => 'apps', 'device' => 'LAPTOP-01', 'variable' => 'd' ]);
	    [ $cp, ] = $step($DV, [ 'operation' => 'compliance', 'device' => '{{ dev }}', 'variable' => 'd' ], [ 'dev' => [ 'id' => 'aaaaaaaa-0000-0000-0000-000000000002' ] ]);
	    $this->check('intune: Devices list (an operating system and compliance as $filter; a user; a part of the name, At most: truncated); get by serial number (the device simplified, '
		. 'its admin center address); a name of two devices said; its apps; its compliance states (a device of a variable)', [
		[ [ 'LAPTOP-02' ], "(operatingSystem eq 'Windows') and (complianceState eq 'noncompliant')" ], [ 'LAPTOP-01', 'IPHONE-ANA' ], [ 2, true ],
		[ 'IPHONE-ANA', 'iOS', 'personal', true ], 'Device: 2 devices are named `LAPTOP-02`: give the id', [ 'Google Chrome' ], [ 'noncompliant', 'nonCompliant' ] ], [
		[ array_column($l1?->getVariable('d')['items'] ?? [], 'name'), $sent[1]['query']['$filter'] ?? ($sent[0]['query']['$filter'] ?? null) ],
		array_column($l2?->getVariable('d')['items'] ?? [], 'name'), [ $l3?->getVariable('d')['count'] ?? null, $l3?->getVariable('d')['truncated'] ?? null ],
		[ $g1?->getVariable('d')['name'] ?? null, $g1?->getVariable('d')['os'] ?? null, $g1?->getVariable('d')['ownership'] ?? null,
		    str_ends_with((string)($g1?->getVariable('d')['url'] ?? ''), '/mdmDeviceId/aaaaaaaa-0000-0000-0000-000000000003') ],
		$logOf($g2, 'Intune Devices get: '), array_column($ap?->getVariable('d')['items'] ?? [], 'name'),
		[ $cp?->getVariable('d')['items'][0]['state'] ?? null, $cp?->getVariable('d')['items'][0]['settings'][0]['state'] ?? null ] ]);
	    $step($DV, [ 'operation' => 'sync', 'device' => 'LAPTOP-01', 'variable' => 'a' ]);
	    $step($DV, [ 'operation' => 'defenderScan', 'device' => 'SN-A1', 'fullScan' => true, 'variable' => 'a' ]);
	    $step($DV, [ 'operation' => 'wipe', 'device' => 'SN-B2', 'keepUserData' => true, 'variable' => 'a' ]);
	    [ $ds, ] = $step($DV, [ 'operation' => 'defenderScan', 'device' => 'SN-C3', 'variable' => 'a' ]);
	    [ $dl, ] = $step($DV, [ 'operation' => 'delete', 'device' => 'aaaaaaaa-0000-0000-0000-000000000004', 'variable' => 'a' ]);
	    $actions = array_map(fn($a) => [ substr($a[0], -1), $a[1], $a[2] ], $db()['actions'] ?? []);
	    $this->check('intune: Devices remote actions (sync, a full Defender scan, a wipe keeping the user\'s data); Intune\'s refusal said; delete', [
		[ [ '1', 'syncDevice', null ], [ '1', 'windowsDefenderScan', [ 'quickScan' => false ] ], [ '2', 'wipe', [ 'keepEnrollmentData' => false, 'keepUserData' => true ] ] ],
		'HTTP status 400: Defender scan is only supported on Windows devices (BadRequest)', [ true, 3 ] ], [
		$actions, $logOf($ds, 'Intune Devices defenderScan: '), [ $dl?->getVariable('a')['deleted'] ?? null, count($db()['devices'] ?? []) ] ]);

	    //policies, apps
	    $PO = 'app::intune-policies';
	    [ $p1, ] = $step($PO, [ 'operation' => 'compliancePolicy', 'policy' => 'windows baseline', 'variable' => 'p' ]);
	    [ $p2, ] = $step($PO, [ 'operation' => 'complianceStatuses', 'policy' => '{{ p }}', 'status' => 'nonCompliant', 'variable' => 'p' ], [ 'p' => $p1?->getVariable('p') ]);
	    [ $p3, ] = $step($PO, [ 'operation' => 'configurationSummary', 'policy' => 'Windows restrictions', 'variable' => 'p' ]);
	    [ $p4, ] = $step($PO, [ 'operation' => 'configurations', 'variable' => 'p' ]);
	    $AP = 'app::intune-apps';
	    [ $a1, ] = $step($AP, [ 'operation' => 'apps', 'assignedOnly' => true, 'variable' => 'x' ]);
	    [ $a2, $sent ] = $step($AP, [ 'operation' => 'assign', 'app' => 'Notepad++', 'intent' => 'available', 'target' => 'group', 'group' => 'AAAAAAAA-0000-0000-0000-000000000301', 'variable' => 'x' ]);
	    [ $a3, ] = $step($AP, [ 'operation' => 'assign', 'app' => 'Notepad++', 'intent' => 'available', 'target' => 'group', 'group' => 'aaaaaaaa-0000-0000-0000-000000000301', 'variable' => 'x' ]);
	    [ $a4, ] = $step($AP, [ 'operation' => 'app', 'app' => 'Notepad++', 'variable' => 'x' ]);
	    [ $a5, ] = $step($AP, [ 'operation' => 'unassign', 'app' => 'Notepad++', 'target' => 'group', 'group' => 'aaaaaaaa-0000-0000-0000-000000000301', 'allIntents' => true, 'variable' => 'x' ]);
	    [ $a6, ] = $step($AP, [ 'operation' => 'discoveredDevices', 'app' => 'Google Chrome', 'variable' => 'x' ]);
	    $posted = array_values(array_filter($sent, fn($r) => $r['method'] === 'POST' && str_ends_with($r['path'], '/assignments')))[0]['body'] ?? [];
	    $this->check('intune: Policies: a compliance policy by name with its assignments; its device statuses of a status; a profile\'s summary; profiles listed (paged); Apps: assigned only; '
		. 'an assignment to a group (Graph\'s types); the same again: nothing done; the app\'s assignments; removed; the devices of a discovered app', [
		[ 'windows10CompliancePolicy', [ [ 'id' => 'as1', 'target' => 'groupAssignmentTarget', 'groupId' => 'aaaaaaaa-0000-0000-0000-000000000301' ] ] ], [ 'LAPTOP-02' ], [ 2, 1, 1 ], 1,
		[ 'Company Portal' ], [ '#microsoft.graph.mobileAppAssignment', 'available', '#microsoft.graph.groupAssignmentTarget', 'aaaaaaaa-0000-0000-0000-000000000301', true ], false,
		[ [ 'available', 'group' ] ], 1, [ 'LAPTOP-01', 'LAPTOP-02' ] ], [
		[ $p1?->getVariable('p')['type'] ?? null, $p1?->getVariable('p')['assignments'] ?? null ], array_column($p2?->getVariable('p')['items'] ?? [], 'device'),
		[ $p3?->getVariable('p')['success'] ?? null, $p3?->getVariable('p')['error'] ?? null, $p3?->getVariable('p')['pending'] ?? null ], $p4?->getVariable('p')['count'] ?? null,
		array_column($a1?->getVariable('x')['items'] ?? [], 'name'),
		[ $posted['@odata.type'] ?? null, $posted['intent'] ?? null, $posted['target']['@odata.type'] ?? null, $posted['target']['groupId'] ?? null, $a2?->getVariable('x')['changed'] ?? null ],
		$a3?->getVariable('x')['changed'] ?? null, array_map(fn($x) => [ $x['intent'], $x['target'] ], $a4?->getVariable('x')['assignments'] ?? []), $a5?->getVariable('x')['count'] ?? null,
		array_column($a6?->getVariable('x')['items'] ?? [], 'name') ]);

	    //autopilot, API, tools
	    $AU = 'app::intune-autopilot';
	    [ $u1, ] = $step($AU, [ 'operation' => 'list', 'groupTag' => 'sales', 'variable' => 'y' ]);
	    [ $u2, ] = $step($AU, [ 'operation' => 'import', 'serial' => 'AP-2000', 'hash' => "aGFy\nZHdhcmU=", 'groupTag' => 'IT', 'user' => 'ana@contoso.com', 'variable' => 'y' ]);
	    [ $u3, ] = $step($AU, [ 'operation' => 'importStatus', 'import' => '{{ imp }}', 'variable' => 'y' ], [ 'imp' => $u2?->getVariable('y') ]);
	    [ $u4, $sent ] = $step($AU, [ 'operation' => 'update', 'device' => 'AP-1001', 'groupTag' => 'Marketing', 'user' => 'dan@contoso.com', 'variable' => 'y' ]);
	    [ $u5, ] = $step($AU, [ 'operation' => 'import', 'serial' => 'AP-2001', 'hash' => 'not base64!', 'variable' => 'y' ]);
	    [ $u6, ] = $step($AU, [ 'operation' => 'delete', 'device' => 'AP-1002', 'variable' => 'y' ]);
	    $upd = array_values(array_filter($sent, fn($r) => str_ends_with($r['path'], '/updateDeviceProperties')))[0]['body'] ?? [];
	    [ $api, ] = $step('app::intune-api', [ 'operation' => 'request', 'method' => 'GET', 'path' => '/beta/deviceManagement/managedDevices', 'query' => '{"$select": "id,deviceName", "$top": 10}', 'variable' => 'z' ]);
	    [ $apiBad, ] = $step('app::intune-api', [ 'operation' => 'request', 'method' => 'GET', 'path' => 'https://example.com/v1.0/me', 'variable' => 'z' ]);
	    $ops = \util\agent\Tools::operations('intune');
	    $this->check('intune: Autopilot: by group tag (no managed device); import (the hash without spaces) pending, then complete; update by serial number (the user addressable too); a wrong '
		. 'hash; delete; API: Graph beta; another address refused; as AI tools', [
		[ [ 'AP-1001' ], null ], [ 'pending', 'IT' ], [ 'complete', 'aaaaaaaa-0000-0000-0000-000000000777' ],
		[ 'groupTag' => 'Marketing', 'userPrincipalName' => 'dan@contoso.com', 'addressableUserName' => 'dan@contoso.com' ], 'Hardware hash: not Base64', 1, 3, 'error',
		[ false, true, false, true, true ] ], [
		[ array_column($u1?->getVariable('y')['items'] ?? [], 'serialNumber'), array_key_exists('managedDeviceId', $u1?->getVariable('y')['items'][0] ?? []) ? $u1->getVariable('y')['items'][0]['managedDeviceId'] : 'missing' ],
		[ $u2?->getVariable('y')['status'] ?? null, $u2?->getVariable('y')['groupTag'] ?? null ], [ $u3?->getVariable('y')['status'] ?? null, $u3?->getVariable('y')['deviceId'] ?? null ],
		$upd, $logOf($u5, 'Intune Autopilot import: '), count($db()['autopilot'] ?? []), count($api?->getVariable('z')['value'] ?? []), $apiBad?->getVariable('route'),
		[ $ops['intune_devices_list']['writes'] ?? null, $ops['intune_devices_wipe']['writes'] ?? null, $ops['intune_policies_compliance_statuses']['writes'] ?? null,
		    $ops['intune_apps_assign']['writes'] ?? null, $ops['intune_autopilot_import']['writes'] ?? null ] ]);

	    //the device trigger
	    $wf = $this->workflow('intune device', [ $n('t', 'trigger::intune', [ 'credential' => (string)$ok->_id, 'event' => 'enrolled', 'runs' => 'each', 'os' => 'Windows', 'ownership' => '',
		'variable' => 'device', 'mode' => 'interval', 'every' => 5, 'every_unit' => 'minutes' ]), $n('s', 'app::set', [ 'variable' => 'got', 'value' => '{{ device.name }}' ]), $e('e1', 't', 's') ]);
	    $this->check('intune: device: the workflow is valid', true, $wf->validates());
	    $wf->save();
	    $this->created[] = $wf->_id;
	    $wfs[] = $wf;
	    $node = $wf->nodes['t'];
	    $t0 = (int)floor(microtime(true) * 1000) - 3600000;
	    $edit = function(\Closure $f) use ($dir, $db) {
		$d = $db();
		$f($d);
		file_put_contents("{$dir}/db.json", json_encode($d, JSON_UNESCAPED_SLASHES));
	    };
	    $device = fn($n, $name, $os, $ms) => [ 'id' => sprintf('aaaaaaaa-0000-0000-0000-%012d', $n), 'deviceName' => $name, 'operatingSystem' => $os, 'complianceState' => 'compliant',
		'managedDeviceOwnerType' => 'company', 'userPrincipalName' => 'new@contoso.com', 'serialNumber' => "SN-{$n}", 'enrolledDateTime' => $TI::iso($ms) ];
	    [ $d0, $none ] = $TI::check($wf, $node, [], $t0);
	    $edit(function(&$d) use ($device, $t0) {
		$d['devices'][] = $device(11, 'NEW-WIN', 'Windows', $t0 + 60000);
		$d['devices'][] = $device(12, 'NEW-MAC', 'macOS', $t0 + 61000);
		$d['devices'][] = $device(13, 'OLD-WIN', 'Windows', $t0 - 60000);
	    });
	    $requests();
	    [ $d1, $first ] = $TI::check($wf, $node, $d0, $t0 + 120000);
	    $filter = array_values(array_filter($requests(), fn($r) => str_ends_with($r['path'], '/managedDevices')))[0]['query']['$filter'] ?? null;
	    [ , $second ] = $TI::check($wf, $node, $d1, $t0 + 180000);
	    $started = array_merge($started, $first, $second);
	    $nodeN = array_replace_recursive($node, [ 'config' => [ 'event' => 'noncompliant', 'os' => '' ] ]);
	    [ $n0, ] = $TI::check($wf, $nodeN, $d1);
	    $set = fn($id, $state) => $edit(function(&$d) use ($id, $state) {
		foreach($d['devices'] as &$x)
		    if ($x['id'] === $id)
			$x['complianceState'] = $state;
	    });
	    $set('aaaaaaaa-0000-0000-0000-000000000001', 'noncompliant');
	    [ $n1, $nc ] = $TI::check($wf, $nodeN, $n0);
	    [ $n2, $nc2 ] = $TI::check($wf, $nodeN, $n1);
	    $set('aaaaaaaa-0000-0000-0000-000000000001', 'compliant');
	    [ $n3, ] = $TI::check($wf, $nodeN, $n2);
	    $set('aaaaaaaa-0000-0000-0000-000000000001', 'noncompliant');
	    [ , $nc3 ] = $TI::check($wf, $nodeN, $n3);
	    $started = array_merge($started, $nc, $nc2, $nc3);
	    $this->check('intune: device: the first check only notes the time; then the Windows devices enrolled since (not before, not another system), their filter; checked again: none; '
		. 'Becoming noncompliant: the first check notes those that are; one becoming noncompliant starts a run, once; compliant and noncompliant again: again', [
		[ [], [ 'NEW-WIN' ], 'enrolled', "(operatingSystem eq 'Windows') and (enrolledDateTime ge " . $TI::iso($t0) . ')', [] ],
		[ [ 'aaaaaaaa-0000-0000-0000-000000000002' ], [ [ 'LAPTOP-01', 'noncompliant' ] ], [], 1, [ 'new', 'intune' ] ] ], [
		[ $none, array_map(fn($x) => $x->getVariable('device')['name'] ?? null, $first), $first[0]?->getVariable('device')['event'] ?? null, $filter, $second ],
		[ $n0['ids'] ?? null, array_map(fn($x) => [ $x->getVariable('device')['name'] ?? null, $x->getVariable('device')['event'] ?? null ], $nc), $nc2, count($nc3),
		    [ $nc[0]?->state ?? null, $nc[0]?->trigger ?? null ] ] ]);
	    $now = $TI::startNow($wf, $nodeN);
	    $started = array_merge($started, $now['executions'] ?? []);
	    $this->check('intune: device: Run in the designer: a noncompliant device', 1, count($now['executions'] ?? []));
	} finally {
	    $IN::$testing = null;
	    $IN::forgetTokens();
	    foreach($started as $x) {
		foreach($om->find('Job', [ 'job_spec' => '\\util\\Scheduler::start', 'job_data.exe' => (string)$x->_id ]) as $job)
		    $job->delete();
		$x->delete();
	    }
	    foreach($wfs as $wf)
		\models\TriggerState::beforeWorkflowDelete($wf);
	    foreach($creds as $c)
		$c->delete();
	    proc_terminate($proc);
	    proc_close($proc);
	    foreach(glob("{$dir}/*") as $f)
		@unlink($f);
	    @rmdir($dir);
	}
    },
];
