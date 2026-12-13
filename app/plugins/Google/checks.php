<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: the Google plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method
    of the check command (->check(), ->fail(), ->account, ->project, ->runFlow(), ->startServer()) (no fake server: the helpers, the forms, and Google's own refusal of a wrong
    token), so the core is checked without this plugin
*/

return [
    //the Google Drive step: outputs, ids from links, settings refused, variable types, file objects; a run with a credential Google refuses
    //(a made-up token: the `error` output, whether Drive answers 401 or cannot be reached)
    'gdrive' => function() {
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$D = \plugins\Google\models\node\NodeAppGoogleDrive::class;
	$this->check('Google Drive: a step type, an `error` output when chosen', [ true, [ 'success', 'error' ], 1 ],
	    [ isset(\models\wf\WfNode::getAll()['app::google-drive']), $D::outLabelsFor([ 'onError' => 'output' ]), $D::outputCountFor([]) ]);
	$this->check('Google Drive: ids from links', [ '1AbCdEfGhIjK_lm-no', '0BxFolder123456789', '1AbCdEfGhIjK_lm-no', '1DocId_abcdefghij', 'root' ], [
	    $D::driveId('https://drive.google.com/file/d/1AbCdEfGhIjK_lm-no/view?usp=sharing'), $D::driveId('https://drive.google.com/drive/folders/0BxFolder123456789'),
	    $D::driveId('https://drive.google.com/open?id=1AbCdEfGhIjK_lm-no'), $D::driveId('https://docs.google.com/document/d/1DocId_abcdefghij/edit'), $D::driveId(' root ') ]);
	$this->check('Google Drive: a text quoted in a query', "it\\'s a \\\\ b", $D::quote("it's a \\ b"));
	$this->check('Google Drive: the API\'s message in errors', [ 'HTTP status 404: File not found: x.', 'no answer' ],
	    [ $D::errorText(404, [ 'error' => [ 'message' => 'File not found: x.' ] ], 'HTTP status 404'), $D::errorText(0, null, '') ]);

	$folder = $D::fileInfo([ 'id' => 'f', 'name' => 'F', 'mimeType' => $D::FOLDER ]);
	$doc = $D::fileInfo([ 'id' => 'd', 'name' => 'D', 'mimeType' => 'application/vnd.google-apps.document', 'parents' => [ 'f' ], 'owners' => [ [ 'emailAddress' => 'a@b.ro' ] ] ]);
	$pdf = $D::fileInfo([ 'id' => 'p', 'name' => 'P.pdf', 'mimeType' => 'application/pdf', 'size' => '1234' ]);
	$this->check('Google Drive: file objects (folder, Google file, file with its size)', [ [ true, false, null ], [ false, true, [ 'f' ], 'a@b.ro' ], [ false, false, 1234 ] ],
	    [ [ $folder['isFolder'], $folder['isGoogleFile'], $folder['size'] ], [ $doc['isFolder'], $doc['isGoogleFile'], $doc['parents'], $doc['owner'] ], [ $pdf['isFolder'], $pdf['isGoogleFile'], $pdf['size'] ] ]);
	$this->check('Google Drive: the variable by operation (list: files, download: the project file + drive, delete)', [ 'array', 'object', true, [ 'id', 'permanent' ], true ], [
	    $D::outputVariables([ 'operation' => 'list' ])['drive']['type'] ?? null, $D::outputVariables([ 'operation' => 'get', 'variable' => 'f' ])['f']['type'] ?? null,
	    isset($D::outputVariables([ 'operation' => 'download' ])['drive']['fields']['drive']['fields']['webViewLink']),
	    array_keys($D::outputVariables([ 'operation' => 'delete' ])['drive']['fields'] ?? []), isset($D::outputVariables([ 'operation' => 'share' ])['drive']['fields']['permission']) ]);

	$om = \V::app()->om;
	$cred = $om->create('CredentialGoogleDrive', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Google Drive ' . uniqid(), 'clientId' => 'x', 'clientSecret' => 'y' ]);
	$cred->access_token = 'made-up';
	$cred->refresh_token = 'made-up';
	$cred->expires_at = time() + 3600;
	if (!$cred->save()) {
	    $this->fail('Google Drive: the credential was not saved: ' . json_encode($cred->errors()));
	    return;
	}
	try {
	    $id = (string)$cred->_id;
	    $refused = function($name, $config) use ($n, $e, $id) {
		return implode(' | ', $this->errorsOf("gdrive {$name}", [ $n('m', 'trigger::manual'), $n('g', 'app::google-drive', $config + [ 'credential' => $id ]), $e('e1', 'm', 'g') ]));
	    };
	    $this->check('Google Drive: valid (list, defaults)', '', $refused('list', []));
	    $this->check('Google Drive refused: no credential', true, str_contains($this->errorsOf('gdrive nocred', [ $n('m', 'trigger::manual'), $n('g', 'app::google-drive', []), $e('e1', 'm', 'g') ])[0] ?? '', 'Google Drive credential'));
	    $this->check('Google Drive refused: get without a file', true, str_contains($refused('get', [ 'operation' => 'get' ]), 'File'));
	    $this->check('Google Drive refused: move without a folder', true, str_contains($refused('move', [ 'operation' => 'move', 'fileId' => 'abc' ]), 'Folder'));
	    $this->check('Google Drive refused: upload of a text without a name, of a file without the file', [ true, true ],
		[ str_contains($refused('upload text', [ 'operation' => 'upload', 'source' => 'text', 'content' => 'hi' ]), 'Name: required'),
		    str_contains($refused('upload file', [ 'operation' => 'upload', 'source' => 'file' ]), 'Project file: required') ]);
	    $this->check('Google Drive refused: share with a person without the address, with a domain without it', [ true, true ],
		[ str_contains($refused('share user', [ 'operation' => 'share', 'fileId' => 'abc' ]), 'Address: required'),
		    str_contains($refused('share domain', [ 'operation' => 'share', 'fileId' => 'abc', 'shareWith' => 'domain' ]), 'Domain: required') ]);
	    $this->check('Google Drive refused: an unknown operation', true, $refused('bad op', [ 'operation' => 'rename' ]) !== '');

	    $exe = $this->runFlow('gdrive refused token', [ $n('m', 'trigger::manual'), $n('g', 'app::google-drive', [ 'credential' => $id, 'operation' => 'get', 'fileId' => '{{ link }}',
		'onError' => 'output', 'timeout' => 15 ]), $n('ok', 'app::set', [ 'variable' => 'route', 'value' => 'success' ]), $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]),
		$e('e1', 'm', 'g'), $e('e2', 'g', 'ok', 0), $e('e3', 'g', 'err', 1) ], [ 'link' => 'https://drive.google.com/file/d/1AbCdEfGhIjK_lm-no/view' ]);
	    $this->check('Google Drive: a refused token -> the `error` output, the variable null, the error logged', [ 'end', 'error', null, true ],
		[ $exe?->state, $exe?->getVariable('route'), $exe?->getVariable('drive', 'unset'), self::logLine($exe, 'Google Drive get: ') !== null ]);
	} finally {
	    $cred->delete();
	}
    },

    //the Google Sheets step: rows to write (lists, objects, one row), objects matched to the header, rows read as objects, cells, ranges,
    //settings refused, variable types; a run with a credential Google refuses (the `error` output); a Drive credential is accepted
    'gsheets' => function() {
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$S = \plugins\Google\models\node\NodeAppGoogleSheets::class;
	$R = \util\SheetRows::class;
	$this->check('Google Sheets: a step type, an `error` output when chosen', [ true, [ 'success', 'error' ] ],
	    [ isset(\models\wf\WfNode::getAll()['app::google-sheets']), $S::outLabelsFor([ 'onError' => 'output' ]) ]);
	$this->check('Google Sheets: column names', [ 'A', 'Z', 'AA', 'AZ', 'BA', 'ZZ', 'AAA' ], array_map([ $R, 'columnName' ], [ 0, 25, 26, 51, 52, 701, 702 ]));
	$this->check('Google Sheets: a sheet name quoted', "'Bob''s sheet'", $S::quoteSheet("Bob's sheet"));
	$this->check('Google Sheets: rows from JSON, a list of lists, one object, one row of cells', [ [ [ 'a', 1 ], [ 'b', 2 ] ], [ [ 'x' => 1 ] ], [ [ 'a', 'b' ] ], [] ],
	    [ $R::rowsOf('[["a", 1], ["b", 2]]', 'Google Sheets'), $R::rowsOf([ 'x' => 1 ], 'Google Sheets'), $R::rowsOf([ 'a', 'b' ], 'Google Sheets'), $R::rowsOf('  ', 'Google Sheets') ]);
	$refusedRows = function($value) use ($R) {
	    try {
		$R::rowsOf($value, 'Google Sheets');
		return 'accepted';
	    } catch (\ErrorException $ex) {
		return 'refused';
	    }
	};
	$this->check('Google Sheets: rows refused (not JSON, a number, objects mixed with lists)', [ 'refused', 'refused', 'refused' ],
	    [ $refusedRows('a,b'), $refusedRows(5), $refusedRows([ [ 'a' => 1 ], [ 1, 2 ] ]) ]);
	$this->check('Google Sheets: objects matched to the header, new keys added as columns', [ [ 'Name', 'Email', 'Qty' ], [ [ 'Ana', 'a@x.ro', null ], [ null, 'b@x.ro', 3 ] ] ],
	    $R::matrixFor([ [ 'Email' => 'a@x.ro', 'Name' => 'Ana' ], [ 'Qty' => 3, 'Email' => 'b@x.ro' ] ], [ 'Name', 'Email' ], true));
	$this->check('Google Sheets: new keys left out when not added; an empty sheet gets the keys as header', [ [ [ 'Name' ], [ [ 'Ana' ] ] ], [ 'a', 'b' ] ],
	    [ $R::matrixFor([ [ 'Name' => 'Ana', 'X' => 1 ] ], [ 'Name' ], false), $R::matrixFor([ [ 'a' => 1, 'b' => 2 ] ], [], true)[0] ]);
	$this->check('Google Sheets: the header (empty / repeated names -> column names), rows as objects (missing cells, empty rows left out, extra cells)',
	    [ [ 'Name', 'B', 'Qty', 'D' ], [ [ 'Name' => 'Ana', 'B' => '', 'Qty' => '', 'D' => '' ], [ 'Name' => 'Bob', 'B' => 'x', 'Qty' => '2', 'D' => '', 'E' => 'extra' ] ] ],
	    [ $R::headerOf([ 'Name', '', 'Qty', 'Name' ]), $R::objectsOf([ [ 'Ana' ], [ '', '' ], [ 'Bob', 'x', '2', '', 'extra' ] ], [ 'Name', 'B', 'Qty', 'D' ]) ]);
	$this->check('Google Sheets: cell values (numbers, booleans kept; null empty; objects as JSON)', [ 1, 2.5, true, '', '{"a":1}', 'x' ],
	    array_map([ $R, 'cellValue' ], [ 1, 2.5, true, null, [ 'a' => 1 ], 'x' ]));
	$this->check('Google Sheets: the variable by operation', [ 'rows', 'cells', 'range', 'sheets', 'rowCount' ], [
	    array_keys($S::outputVariables([ 'operation' => 'read' ])['sheet']['fields'])[3] ?? null, array_keys($S::outputVariables([ 'operation' => 'append' ])['sheet']['fields'])[3] ?? null,
	    array_keys($S::outputVariables([ 'operation' => 'clear' ])['sheet']['fields'])[0] ?? null, array_keys($S::outputVariables([ 'operation' => 'info' ])['sheet']['fields'])[3] ?? null,
	    array_keys($S::outputVariables([ 'operation' => 'addSheet', 'variable' => 's' ])['s']['fields'])[3] ?? null ]);

	$om = \V::app()->om;
	$creds = [];
	foreach([ 'CredentialGoogleSheets', 'CredentialGoogleDrive' ] as $variant) {
	    $c = $om->create($variant, [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => "Check: {$variant} " . uniqid(), 'clientId' => 'x', 'clientSecret' => 'y' ]);
	    $c->access_token = 'made-up';
	    $c->refresh_token = 'made-up';
	    $c->expires_at = time() + 3600;
	    if (!$c->save()) {
		$this->fail("Google Sheets: the credential {$variant} was not saved: " . json_encode($c->errors()));
		foreach($creds as $saved)
		    $saved->delete();
		return;
	    }
	    $creds[] = $c;
	}
	try {
	    [ $sheetsId, $driveId ] = array_map(fn($c) => (string)$c->_id, $creds);
	    $refused = function($name, $config, $cred = null) use ($n, $e, $sheetsId) {
		return implode(' | ', $this->errorsOf("gsheets {$name}", [ $n('m', 'trigger::manual'), $n('g', 'app::google-sheets', $config + [ 'credential' => $cred ?? $sheetsId ]), $e('e1', 'm', 'g') ]));
	    };
	    $this->check('Google Sheets: valid (read; a Drive credential too)', [ '', '' ], [ $refused('read', [ 'spreadsheetId' => 'abc' ]), $refused('read drive', [ 'spreadsheetId' => 'abc' ], $driveId) ]);
	    $this->check('Google Sheets refused: no spreadsheet, append without rows, create without a title, add a sheet without its name, bad cells', [ true, true, true, true, true ], [
		str_contains($refused('nospread', []), 'Spreadsheet'), str_contains($refused('append', [ 'operation' => 'append', 'spreadsheetId' => 'abc' ]), 'Rows'),
		str_contains($refused('create', [ 'operation' => 'create' ]), 'Title'), str_contains($refused('addSheet', [ 'operation' => 'addSheet', 'spreadsheetId' => 'abc' ]), 'Sheet'),
		str_contains($refused('cells', [ 'spreadsheetId' => 'abc', 'range' => 'A1:B2:C3' ]), 'Cells') ]);
	    $this->check('Google Sheets refused: no credential', true, str_contains($this->errorsOf('gsheets nocred', [ $n('m', 'trigger::manual'), $n('g', 'app::google-sheets', [ 'spreadsheetId' => 'abc' ]), $e('e1', 'm', 'g') ])[0] ?? '', 'Google credential'));

	    $exe = $this->runFlow('gsheets refused token', [ $n('m', 'trigger::manual'), $n('g', 'app::google-sheets', [ 'credential' => $sheetsId, 'operation' => 'read', 'spreadsheetId' => '{{ link }}',
		'sheet' => 'Orders', 'range' => 'A1:C10', 'onError' => 'output', 'timeout' => 15 ]), $n('ok', 'app::set', [ 'variable' => 'route', 'value' => 'success' ]),
		$n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]), $e('e1', 'm', 'g'), $e('e2', 'g', 'ok', 0), $e('e3', 'g', 'err', 1) ],
		[ 'link' => 'https://docs.google.com/spreadsheets/d/1AbCdEfGhIjK_lm-no/edit#gid=0' ]);
	    $this->check('Google Sheets: a refused token -> the `error` output, the variable null, the error logged', [ 'end', 'error', null, true ],
		[ $exe?->state, $exe?->getVariable('route'), $exe?->getVariable('sheet', 'unset'), self::logLine($exe, 'Google Sheets read: ') !== null ]);
	} finally {
	    foreach($creds as $c)
		$c->delete();
	}
    },

    //the Gmail step: the message composed (read back by util\MailParser: headers, reply headers, Bcc, text + HTML, an attachment), addresses, file
    //ids, labels, the query string, settings refused, variable types; a run with a credential Google refuses (the `error` output)
    'gmail' => function() {
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$G = \plugins\Google\models\node\NodeAppGmail::class;
	$om = \V::app()->om;
	$this->check('Gmail: a step type, an `error` output when chosen; the Google Mail credential provides it (and still IMAP)', [ true, [ 'success', 'error' ], [ 'imap', 'gmail' ] ],
	    [ isset(\models\wf\WfNode::getAll()['app::gmail']), $G::outLabelsFor([ 'onError' => 'output' ]), \plugins\Google\models\credential\CredentialGoogleMail::$provides ]);
	$this->check('Gmail: addresses (text, names, semicolons, a list, objects; doubles once)', [ 'a@x.ro', 'b@y.com', 'c@z.org' ],
	    $G::emailAddresses('a@x.ro; "B, Jr." <b@y.com>, a@x.ro;c@z.org')) && $this->check('Gmail: addresses from a list', [ 'a@x.ro', 'c@z.org' ], $G::emailAddresses([ 'a@x.ro', [ 'email' => 'c@z.org' ] ]));
	$bad = function($value) use ($G) {
	    try {
		$G::emailAddresses($value);
		return 'accepted';
	    } catch (\RuntimeException $ex) {
		return 'refused';
	    }
	};
	$this->check('Gmail: addresses refused (no @, a bad address)', [ 'refused', 'refused', 'accepted' ], [ $bad('nobody'), $bad('a@@x'), $bad('') ]);
	$this->check('Gmail: file ids (one, commas, a list, file objects)', [ [ 'a' ], [ 'a', 'b' ], [ 'a', 'b' ], [ 'f1' ] ],
	    [ \models\File::idsOf('a'), \models\File::idsOf(' a, b ,a'), \models\File::idsOf([ 'a', 'b' ]), \models\File::idsOf([ 'id' => 'f1', 'filename' => 'x.pdf' ]) ]);
	$this->check('Gmail: the query string (lists repeated)', '?q=from%3Aa%20b&labelIds=INBOX&labelIds=Label_1', $G::queryString([ 'q' => 'from:a b', 'labelIds' => [ 'INBOX', 'Label_1' ] ]));

	$fid = \models\File::createFromString('raport ș.csv', "a,b\n1,2\n", [ 'metadata' => [ 'project' => $this->project->_id, 'aid' => $this->account->_id, 'source' => 'check' ] ]);
	try {
	    $raw = $G::compose([ 'from' => 'me@gmail.com', 'from_name' => 'Ana Pop', 'to' => [ 'b@y.com' ], 'cc' => [ 'c@z.org' ], 'bcc' => [ 'd@w.net' ], 'subject' => "Re: Factură\r\nBcc: evil@x",
		'text' => 'Bună', 'html' => '<p>Bună</p>', 'in_reply_to' => '<m1@x>', 'references' => '<m0@x> <m1@x>', 'attachments' => [ $om->findOne('File', [ '_id' => $fid ]) ] ]);
	    $p = new \util\MailParser($raw);
	    $att = $p->attachments()[0] ?? [];
	    $this->check('Gmail: the message read back (from, to, cc, bcc, subject without the injected header, reply headers, text, HTML, the attachment)',
		[ 'me@gmail.com', 'Ana Pop', [ 'b@y.com' ], [ 'c@z.org' ], [ 'd@w.net' ], 'Re: Factură Bcc: evil@x', 'm1@x', 'Bună', true, 'raport ș.csv', "a,b\n1,2\n" ],
		[ $p->from()['email'] ?? null, $p->from()['name'] ?? null, array_column($p->to(), 'email'), array_column($p->cc(), 'email'), array_column($p->bcc(), 'email'), $p->subject(),
		    $p->inReplyTo(), trim($p->text()), str_contains($p->html(), '<p>Bună</p>'), $att['filename'] ?? null, $att['content'] ?? null ]);
	    $plain = new \util\MailParser($G::compose([ 'from' => '', 'to' => [ 'b@y.com' ], 'subject' => 'Hi', 'text' => "line 1\nline 2" ]));
	    $this->check('Gmail: a text message (no From: Gmail sets it; no HTML, no attachments)', [ null, "line 1\nline 2", '', 0 ],
		[ $plain->from()['email'] ?? null, trim($plain->text()), (string)$plain->html(), count($plain->attachments()) ]);
	} finally {
	    $om->findOne('File', [ '_id' => $fid ])?->delete();
	}
	$this->check('Gmail: the variable by operation', [ 'array', [ 'id', 'thread_id', 'labels', 'snippet', 'account' ], 'draft_id', 'array', false ], [
	    $G::outputVariables([ 'operation' => 'search' ])['gmail']['type'] ?? null, array_slice(array_keys($G::outputVariables([ 'operation' => 'get' ])['gmail']['fields'] ?? []), 0, 5),
	    array_keys($G::outputVariables([ 'operation' => 'draft' ])['gmail']['fields'] ?? [])[0] ?? null, $G::outputVariables([ 'operation' => 'labels' ])['gmail']['type'] ?? null,
	    isset($G::outputVariables([ 'operation' => 'get' ])['gmail']['fields']['uid']) ]);

	$cred = $om->create('CredentialGoogleMail', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Gmail ' . uniqid(), 'clientId' => 'x', 'clientSecret' => 'y' ]);
	$cred->access_token = 'made-up';
	$cred->refresh_token = 'made-up';
	$cred->expires_at = time() + 3600;
	if (!$cred->save()) {
	    $this->fail('Gmail: the credential was not saved: ' . json_encode($cred->errors()));
	    return;
	}
	try {
	    $id = (string)$cred->_id;
	    $refused = fn($name, $config) => implode(' | ', $this->errorsOf("gmail {$name}", [ $n('m', 'trigger::manual'), $n('g', 'app::gmail', $config + [ 'credential' => $id ]), $e('e1', 'm', 'g') ]));
	    $this->check('Gmail: valid (send; a reply needs no recipient or subject; a draft no recipient; search)', [ '', '', '', '' ], [
		$refused('send', [ 'to' => 'a@x.ro', 'subject' => 'Hi' ]), $refused('reply', [ 'replyTo' => '{{ msg.id }}' ]), $refused('draft', [ 'operation' => 'draft', 'subject' => 'Hi' ]),
		$refused('search', [ 'operation' => 'search' ]) ]);
	    $this->check('Gmail refused: send without recipients / subject, get without a message, modify changing nothing', [ true, true, true, true ], [
		str_contains($refused('noto', [ 'subject' => 'Hi' ]), 'To: required'), str_contains($refused('nosubject', [ 'to' => 'a@x.ro' ]), 'Subject: required'),
		str_contains($refused('get', [ 'operation' => 'get' ]), 'Message'), str_contains($refused('modify', [ 'operation' => 'modify', 'messageId' => 'abc' ]), 'choose what to change') ]);
	    $this->check('Gmail refused: no credential', true,
		str_contains($this->errorsOf('gmail nocred', [ $n('m', 'trigger::manual'), $n('g', 'app::gmail', [ 'operation' => 'labels' ]), $e('e1', 'm', 'g') ])[0] ?? '', 'Google Mail credential'));

	    $exe = $this->runFlow('gmail refused token', [ $n('m', 'trigger::manual'), $n('g', 'app::gmail', [ 'credential' => $id, 'operation' => 'search', 'query' => 'from:{{ who }}',
		'onError' => 'output', 'timeout' => 15 ]), $n('ok', 'app::set', [ 'variable' => 'route', 'value' => 'success' ]), $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]),
		$e('e1', 'm', 'g'), $e('e2', 'g', 'ok', 0), $e('e3', 'g', 'err', 1) ], [ 'who' => 'ana@x.ro' ]);
	    $this->check('Gmail: a refused token -> the `error` output, the variable null, the error logged', [ 'end', 'error', null, true ],
		[ $exe?->state, $exe?->getVariable('route'), $exe?->getVariable('gmail', 'unset'), self::logLine($exe, 'Gmail search: ') !== null ]);
	} finally {
	    $cred->delete();
	}
    },

    //the Google Calendar step: times read (offsets, the time zone, dates), event start / end (duration, all day), periods, event objects, settings
    //refused, variable types; a run with a credential Google refuses (the `error` output)
    'gcalendar' => function() {
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$C = \plugins\Google\models\node\NodeAppGoogleCalendar::class;
	$tz = new \DateTimeZone('Europe/Bucharest');
	$this->check('Google Calendar: a step type, an `error` output when chosen', [ true, [ 'success', 'error' ] ],
	    [ isset(\models\wf\WfNode::getAll()['app::google-calendar']), $C::outLabelsFor([ 'onError' => 'output' ]) ]);
	$this->check('Google Calendar: times read (local, with an offset kept as the instant, ISO)', [ '2026-10-21T14:00:00+03:00', '2026-10-21T15:00:00+03:00', '2026-12-01T09:30:00+02:00' ],
	    [ $C::parseTime('2026-10-21 14:00', $tz)->format(DATE_RFC3339), $C::parseTime('2026-10-21T12:00:00Z', $tz)->format(DATE_RFC3339), $C::parseTime('2026-12-01T09:30', $tz)->format(DATE_RFC3339) ]);
	$refused = function(\Closure $f) {
	    try {
		$f();
		return 'accepted';
	    } catch (\RuntimeException $ex) {
		return 'refused';
	    }
	};
	$this->check('Google Calendar: times refused (words, empty), an end before the start, a period backwards', [ 'refused', 'refused', 'refused', 'refused' ], [
	    $refused(fn() => $C::parseTime('next blursday', $tz)), $refused(fn() => $C::parseTime('', $tz)),
	    $refused(fn() => $C::times('2026-10-21 14:00', '2026-10-21 13:00', false, 60, $tz)), $refused(fn() => $C::period('2026-10-21', '2026-10-20', $tz)) ]);
	$this->check('Google Calendar: start + the duration; an end given', [
	    [ [ 'dateTime' => '2026-10-21T14:00:00+03:00', 'timeZone' => 'Europe/Bucharest' ], [ 'dateTime' => '2026-10-21T15:30:00+03:00', 'timeZone' => 'Europe/Bucharest' ] ],
	    '2026-10-21T16:00:00+03:00' ],
	    [ $C::times('2026-10-21 14:00', '', false, 90, $tz), $C::times('2026-10-21 14:00', '2026-10-21 16:00', false, 60, $tz)[1]['dateTime'] ]);
	$this->check('Google Calendar: all day (one day; the end day included)', [ [ [ 'date' => '2026-10-21' ], [ 'date' => '2026-10-22' ] ], [ [ 'date' => '2026-10-21' ], [ 'date' => '2026-10-24' ] ] ],
	    [ $C::times('2026-10-21', '', true, 60, $tz), $C::times('2026-10-21', '2026-10-23', true, 60, $tz) ]);
	[ $from, $until ] = $C::period('', '', $tz);
	$this->check('Google Calendar: the default period (now, 7 days)', [ true, 7 ], [ abs($from->getTimestamp() - time()) < 5, (int)$from->diff($until)->days ]);
	$ev = $C::eventInfo([ 'id' => 'ev1', 'summary' => 'Demo', 'start' => [ 'dateTime' => '2026-10-21T14:00:00+03:00', 'timeZone' => 'Europe/Bucharest' ], 'end' => [ 'dateTime' => '2026-10-21T15:00:00+03:00' ],
	    'conferenceData' => [ 'entryPoints' => [ [ 'entryPointType' => 'phone', 'uri' => 'tel:1' ], [ 'entryPointType' => 'video', 'uri' => 'https://meet.google.com/abc' ] ] ],
	    'attendees' => [ [ 'email' => 'a@x.ro', 'responseStatus' => 'accepted', 'organizer' => true ] ], 'organizer' => [ 'email' => 'a@x.ro' ] ]);
	$day = $C::eventInfo([ 'id' => 'ev2', 'start' => [ 'date' => '2026-10-21' ], 'end' => [ 'date' => '2026-10-22' ] ]);
	$this->check('Google Calendar: event objects (times, Meet link, guests; all day)', [ [ '2026-10-21T14:00:00+03:00', false, 'https://meet.google.com/abc', 'accepted', 'a@x.ro' ], [ '2026-10-21', true, null ] ],
	    [ [ $ev['start'], $ev['allDay'], $ev['meetLink'], $ev['attendees'][0]['response'] ?? null, $ev['organizer'] ], [ $day['start'], $day['allDay'], $day['meetLink'] ] ]);
	$this->check('Google Calendar: the variable by operation', [ 'array', 'meetLink', 'busy', 'array', [ 'id' ] ], [
	    $C::outputVariables([ 'operation' => 'list' ])['calendar']['type'] ?? null, array_keys($C::outputVariables([ 'operation' => 'create' ])['calendar']['fields'] ?? [])[10] ?? null,
	    array_keys($C::outputVariables([ 'operation' => 'freeBusy' ])['calendar']['fields'] ?? [])[2] ?? null, $C::outputVariables([ 'operation' => 'calendars' ])['calendar']['type'] ?? null,
	    array_keys($C::outputVariables([ 'operation' => 'delete' ])['calendar']['fields'] ?? []) ]);

	$om = \V::app()->om;
	$cred = $om->create('CredentialGoogleCalendar', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Google Calendar ' . uniqid(), 'clientId' => 'x', 'clientSecret' => 'y' ]);
	$cred->access_token = 'made-up';
	$cred->refresh_token = 'made-up';
	$cred->expires_at = time() + 3600;
	if (!$cred->save()) {
	    $this->fail('Google Calendar: the credential was not saved: ' . json_encode($cred->errors()));
	    return;
	}
	try {
	    $id = (string)$cred->_id;
	    $errors = fn($name, $config) => implode(' | ', $this->errorsOf("gcalendar {$name}", [ $n('m', 'trigger::manual'), $n('g', 'app::google-calendar', $config + [ 'credential' => $id ]), $e('e1', 'm', 'g') ]));
	    $this->check('Google Calendar: valid (list; create; update of the title)', [ '', '', '' ], [ $errors('list', []),
		$errors('create', [ 'operation' => 'create', 'summary' => 'Hi', 'start' => '{{ when }}' ]), $errors('update', [ 'operation' => 'update', 'eventId' => 'ev1', 'summary' => 'New' ]) ]);
	    $this->check('Google Calendar refused: create without title / start, update changing nothing, an unknown time zone, a bad RRULE, quick add without a sentence', [ true, true, true, true, true, true ], [
		str_contains($errors('create t', [ 'operation' => 'create', 'start' => '2026-10-21' ]), 'Title'), str_contains($errors('create s', [ 'operation' => 'create', 'summary' => 'x' ]), 'Start'),
		str_contains($errors('update', [ 'operation' => 'update', 'eventId' => 'ev1' ]), 'at least one setting'), str_contains($errors('tz', [ 'timeZone' => 'Mars/Olympus' ]), 'Time zone'),
		str_contains($errors('rrule', [ 'operation' => 'create', 'summary' => 'x', 'start' => '2026-10-21', 'recurrence' => 'weekly' ]), 'Repeat'),
		str_contains($errors('quick', [ 'operation' => 'quickAdd' ]), 'Sentence') ]);
	    $this->check('Google Calendar refused: no credential', true,
		str_contains($this->errorsOf('gcalendar nocred', [ $n('m', 'trigger::manual'), $n('g', 'app::google-calendar', []), $e('e1', 'm', 'g') ])[0] ?? '', 'Google Calendar credential'));

	    $flow = fn($config) => [ $n('m', 'trigger::manual'), $n('g', 'app::google-calendar', $config + [ 'credential' => $id, 'onError' => 'output', 'timeout' => 15 ]),
		$n('ok', 'app::set', [ 'variable' => 'route', 'value' => 'success' ]), $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]),
		$e('e1', 'm', 'g'), $e('e2', 'g', 'ok', 0), $e('e3', 'g', 'err', 1) ];
	    $exe = $this->runFlow('gcalendar refused token', $flow([ 'operation' => 'list', 'search' => '{{ q }}' ]), [ 'q' => 'demo' ]);
	    $this->check('Google Calendar: a refused token -> the `error` output, the variable null, the error logged', [ 'end', 'error', null, true ],
		[ $exe?->state, $exe?->getVariable('route'), $exe?->getVariable('calendar', 'unset'), self::logLine($exe, 'Google Calendar list: ') !== null ]);
	    $exe = $this->runFlow('gcalendar bad time', $flow([ 'operation' => 'create', 'summary' => 'x', 'start' => '{{ when }}' ]), [ 'when' => 'someday' ]);
	    $this->check('Google Calendar: a time that cannot be read -> the `error` output, before any call', [ 'error', true ],
		[ $exe?->getVariable('route'), str_contains((string)self::logLine($exe, 'Google Calendar create: '), 'not a time: `someday`') ]);
	} finally {
	    $cred->delete();
	}
    },

    //the Google Docs step: Markdown -> text, paragraphs and spans (UTF-16 indexes), the batchUpdate requests (append / an empty document),
    //a document read as text and Markdown, settings refused, variable types; a run with a credential Google refuses (the `error` output); the Google steps share NodeAppGoogle
    'gdocs' => function() {
	$n = [ self::class, 'node' ];
	$e = [ self::class, 'edge' ];
	$D = \plugins\Google\models\node\NodeAppGoogleDocs::class;
	$this->check('Google Docs: a step type, an `error` output when chosen; every Google step is a NodeAppGoogle', [ true, [ 'success', 'error' ], [ true, true, true, true, true ] ],
	    [ isset(\models\wf\WfNode::getAll()['app::google-docs']), $D::outLabelsFor([ 'onError' => 'output' ]), array_map(fn($c) => is_subclass_of($c, \plugins\Google\models\node\NodeAppGoogle::class),
		[ $D, \plugins\Google\models\node\NodeAppGoogleDrive::class, \plugins\Google\models\node\NodeAppGoogleSheets::class, \plugins\Google\models\node\NodeAppGmail::class, \plugins\Google\models\node\NodeAppGoogleCalendar::class ]) ]);
	$this->check('Google Docs: lengths in UTF-16 (ă: 1, an emoji: 2)', [ 1, 2, 5 ], [ $D::len('ă'), $D::len('😀'), $D::len('a😀bc') ]);
	$this->check('Google Docs: inline Markdown (bold, italic, code, a link; snake_case left alone)', [ 'Hi Ana, see site and x a_b_c', [ [ 3, 6, [ 'bold' => true ] ], [ 8, 11, [ 'italic' => true ] ],
	    [ 12, 16, [ 'link' => [ 'url' => 'https://x.ro' ] ] ], [ 21, 22, [ 'weightedFontFamily' => [ 'fontFamily' => 'Courier New' ] ] ] ] ],
	    $D::inline('Hi **Ana**, *see* [site](https://x.ro) and `x` a_b_c'));
	[ $text, $paragraphs, $spans ] = $D::fromMarkdown("# Raport 😀\nText **ăla**\n- one\n  - two\n1. first");
	$this->check('Google Docs: Markdown paragraphs (heading, text, bullets nested by a tab, numbered) and spans after an emoji line', [
	    "Raport 😀\nText ăla\none\n\ttwo\nfirst", [ [ 0, 9, 'HEADING_1' ], [ 10, 18, 'normal' ], [ 19, 22, 'bullet' ], [ 23, 27, 'bullet' ], [ 28, 33, 'numbered' ] ], [ [ 15, 18, [ 'bold' => true ] ] ] ],
	    [ $text, $paragraphs, $spans ]);
	$req = $D::requests("# T\n- a\n- b\n**x**", 41, true, true);
	$kinds = array_map(fn($r) => array_key_first($r), $req);
	$this->check('Google Docs: requests appending (a new paragraph after index 41: insert, reset, heading, bold, one list of 2 items)', [
	    [ 'insertText', 'updateParagraphStyle', 'deleteParagraphBullets', 'updateTextStyle', 'updateParagraphStyle', 'updateTextStyle', 'createParagraphBullets' ],
	    "\nT\na\nb\nx", [ 42, 44 ], [ 48, 49 ], [ 44, 48, 'BULLET_DISC_CIRCLE_SQUARE' ] ],
	    [ $kinds, $req[0]['insertText']['text'], array_values($req[4]['updateParagraphStyle']['range']), array_values($req[5]['updateTextStyle']['range']),
		array_values($req[6]['createParagraphBullets']['range'] + [ 'p' => $req[6]['createParagraphBullets']['bulletPreset'] ]) ]);
	$plain = $D::requests('plain *text*', 1, false, false);
	$this->check('Google Docs: requests into an empty document, plain text (no Markdown)', [ 'plain *text*', 1, [ 1, 13 ] ],
	    [ $plain[0]['insertText']['text'], $plain[0]['insertText']['location']['index'], array_values($plain[3]['updateTextStyle']['range']) ]);

	$run = fn($t, $style = []) => [ 'textRun' => [ 'content' => $t, 'textStyle' => $style ] ];
	$doc = [ 'title' => 'D', 'lists' => [ 'L1' => [ 'listProperties' => [ 'nestingLevels' => [ [ 'glyphSymbol' => '●' ] ] ] ], 'L2' => [ 'listProperties' => [ 'nestingLevels' => [ [ 'glyphType' => 'DECIMAL' ] ] ] ] ],
	    'body' => [ 'content' => [ [ 'sectionBreak' => [] ],
		[ 'paragraph' => [ 'elements' => [ $run("Title\n") ], 'paragraphStyle' => [ 'namedStyleType' => 'HEADING_2' ] ] ],
		[ 'paragraph' => [ 'elements' => [ $run('Hi '), $run('Ana', [ 'bold' => true ]), $run(' see '), $run('site', [ 'link' => [ 'url' => 'https://x.ro' ] ]), $run("\n") ], 'paragraphStyle' => [ 'namedStyleType' => 'NORMAL_TEXT' ] ] ],
		[ 'paragraph' => [ 'elements' => [ $run("dot\n") ], 'bullet' => [ 'listId' => 'L1' ] ] ],
		[ 'paragraph' => [ 'elements' => [ $run("num\n") ], 'bullet' => [ 'listId' => 'L2' ] ] ],
		[ 'table' => [ 'tableRows' => [ [ 'tableCells' => [ [ 'content' => [ [ 'paragraph' => [ 'elements' => [ $run("A\n") ] ] ] ] ], [ 'content' => [ [ 'paragraph' => [ 'elements' => [ $run("B|\n") ] ] ] ] ] ] ],
		    [ 'tableCells' => [ [ 'content' => [ [ 'paragraph' => [ 'elements' => [ $run("1\n") ] ] ] ] ], [ 'content' => [ [ 'paragraph' => [ 'elements' => [ $run("2\n") ] ] ] ] ] ] ] ] ] ] ] ] ];
	$this->check('Google Docs: a document read as text and as Markdown', [ "Title\nHi Ana see site\ndot\nnum\nA\tB|\n1\t2\n", "## Title\nHi **Ana** see [site](https://x.ro)\n- dot\n1. num\n| A | B\\| |\n| --- | --- |\n| 1 | 2 |\n" ],
	    [ $D::plainText($doc['body']['content']), $D::markdown($doc) ]);
	$this->check('Google Docs: the variable by operation', [ [ 'id', 'title', 'url', 'text', 'markdown', 'revisionId' ], 'replaced', [ 'id', 'title', 'url' ] ], [
	    array_keys($D::outputVariables([ 'operation' => 'read' ])['doc']['fields'] ?? []), array_keys($D::outputVariables([ 'operation' => 'replace' ])['doc']['fields'] ?? [])[2] ?? null,
	    array_keys($D::outputVariables([ 'operation' => 'copy', 'variable' => 'd' ])['d']['fields'] ?? []) ]);

	$om = \V::app()->om;
	$cred = $om->create('CredentialGoogleDocs', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'name' => 'Check: Google Docs ' . uniqid(), 'clientId' => 'x', 'clientSecret' => 'y' ]);
	$cred->access_token = 'made-up';
	$cred->refresh_token = 'made-up';
	$cred->expires_at = time() + 3600;
	if (!$cred->save()) {
	    $this->fail('Google Docs: the credential was not saved: ' . json_encode($cred->errors()));
	    return;
	}
	try {
	    $id = (string)$cred->_id;
	    $errors = fn($name, $config) => implode(' | ', $this->errorsOf("gdocs {$name}", [ $n('m', 'trigger::manual'), $n('g', 'app::google-docs', $config + [ 'credential' => $id ]), $e('e1', 'm', 'g') ]));
	    $this->check('Google Docs: valid (read; replace by rows; replace by placeholders; create)', [ '', '', '', '' ], [ $errors('read', [ 'documentId' => 'abc' ]),
		$errors('replace rows', [ 'operation' => 'replace', 'documentId' => 'abc', 'replacements' => [ [ 'find' => '{{name}}', 'replace' => '{{ client.name }}' ] ] ]),
		$errors('replace object', [ 'operation' => 'replace', 'documentId' => 'abc', 'placeholders' => '{{ row }}' ]), $errors('create', [ 'operation' => 'create', 'title' => 'T' ]) ]);
	    $this->check('Google Docs refused: no document, create without a title, append without content, replace without anything, a replacement without Find', [ true, true, true, true, true ], [
		str_contains($errors('nodoc', []), 'Document'), str_contains($errors('create', [ 'operation' => 'create' ]), 'Title'),
		str_contains($errors('append', [ 'operation' => 'append', 'documentId' => 'abc' ]), 'Content'), str_contains($errors('replace', [ 'operation' => 'replace', 'documentId' => 'abc' ]), 'add a replacement'),
		str_contains($errors('replace row', [ 'operation' => 'replace', 'documentId' => 'abc', 'replacements' => [ [ 'replace' => 'x' ] ] ]), 'Find') ]);
	    $this->check('Google Docs refused: no credential (the base class\'s check, the step\'s label)', true,
		str_contains($this->errorsOf('gdocs nocred', [ $n('m', 'trigger::manual'), $n('g', 'app::google-docs', [ 'documentId' => 'abc' ]), $e('e1', 'm', 'g') ])[0] ?? '', 'Google credential'));

	    $exe = $this->runFlow('gdocs refused token', [ $n('m', 'trigger::manual'), $n('g', 'app::google-docs', [ 'credential' => $id, 'operation' => 'read', 'documentId' => '{{ link }}',
		'onError' => 'output', 'timeout' => 15 ]), $n('ok', 'app::set', [ 'variable' => 'route', 'value' => 'success' ]), $n('err', 'app::set', [ 'variable' => 'route', 'value' => 'error' ]),
		$e('e1', 'm', 'g'), $e('e2', 'g', 'ok', 0), $e('e3', 'g', 'err', 1) ], [ 'link' => 'https://docs.google.com/document/d/1AbCdEfGhIjK_lm-no/edit' ]);
	    $this->check('Google Docs: a refused token -> the `error` output, the variable null, the error logged', [ 'end', 'error', null, true ],
		[ $exe?->state, $exe?->getVariable('route'), $exe?->getVariable('doc', 'unset'), self::logLine($exe, 'Google Docs read: ') !== null ]);
	} finally {
	    $cred->delete();
	}
    },
];
