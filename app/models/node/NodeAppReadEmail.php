<?php
/*
    checks a folder of a mail account (IMAP) and gives its messages to the steps after it (models\MailPoll::read). Options: which messages (new since
//the last check / unread / all) and what to do with them afterwards (nothing / mark read / move / delete)

//a regular step, Read emails: each run checks the folder
//(models\MailPoll::read) and puts the messages it picks into one list variable (default `mails`) for the steps after it (e.g. a Loop over {{ mails }}); runs on a schedule come
//from a Schedule trigger before it. The check state (last UID, lock) is still kept per workflow and step (models\MailPoll)

*/
namespace models\node;

class NodeAppReadEmail extends \models\wf\WfNode {
    //static data/structure
    public static $type = 'app';
    public static $name = 'read-email';
    public static $label = 'Read emails (IMAP)';
    public static $icon = 'bi-envelope-arrow-down';
    //the step picker: in Email
    public static $category = 'email';
    public static $inputs = 1;
    public static $outputs = 1;

    const WHICH = [
	'new' => 'New messages (arrived since the last run)',
	'unread' => 'Unread messages',
	'all' => 'All messages in the folder',
    ];

    const AFTER = [
	'none' => 'Leave them as they are',
	'seen' => 'Mark them as read',
	'move' => 'Move them to another folder',
	'delete' => 'Delete them',
    ];

    //the step's checks (called by Workflow::validates)
    public function validates($options = []) {
	$valid = parent::validates($options);
	$wf = $this->workflow;

	$cred = $this->chosenCredential('credential');
	if ($cred !== '' && (!$wf || empty(\models\Credential::findFor($wf, $cred, 'imap')))) {
	    $this->errors('config', 'choose a mail credential of this project');
	    $valid = false;
	}

	//folder, which / after, moveTo, limits: rules of configSchema() (checked by parent::validates); here only the checks between values. No refused which / after
	//combinations: reading the same messages at every run is the user's choice for a step
	$after = $this->cfg('after', 'none');

	if ($after === 'move') {
	    $moveTo = trim((string)$this->cfg('moveTo', ''));
	    if ($moveTo !== '' && strcasecmp($moveTo, trim((string)$this->cfg('folder', ''))) === 0) {
		$this->errors('config', 'messages cannot be moved to the folder that is checked');
		$valid = false;
	    }
	}
	return $valid;
    }

    //credentials of the current project providing `imap`, for the designer
    protected static function credentialChoices() {
	if (\V::app()->config('app.mode') != 'web' || \V::app()->user->isGuest || empty(\V::app()->user->crtProject))
	    return [];
	return \models\Credential::choicesFor('imap', \V::app()->config('rt.account')->_id ?? null, \V::app()->user->crtProject);
    }

    //model field definitions with rules (WfNode::configForm(), a sys\NestedModel): credential and folder, then the message options (no schedule: a regular step)
    public static function configSchema() {
	$choices = [];
	foreach(static::credentialChoices() as $c)
	    $choices[$c['value']] = $c['label'];

	return [
	    [
		'key' => 'credential',
		'type' => 'select',
		'label' => 'Mail credential',
		'choices' => $choices,
		'help' => 'IMAP, Google Mail or Microsoft 365 Mail credential of the project',
		'required' => true,
	    ],
	    [
		//layout: 6 wide
		'key' => 'folder',
		'type' => 'text',
		'label' => 'Folder',
		'required' => true,
		'default' => 'INBOX',
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Messages variable',
		'required' => true,
		'default' => 'mails',
		'help' => 'e.g. a Loop over {{ mails }}',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'variableName' => 'write' ],
	    ],
	    [
		//layout: 6 wide, on a new line
		'key' => 'which',
		'type' => 'select',
		'label' => 'Read',
		'required' => true,
		'default' => 'new',
		'choices' => self::WHICH,
		'help' => 'New: the first run notes where the folder ends; the next runs read what arrives',
		'ui' => [ 'width' => 6, 'newRow' => true ],
	    ],
	    [
		//layout: 3 wide
		'key' => 'after',
		'type' => 'select',
		'label' => 'Afterwards',
		'required' => true,
		'default' => 'none',
		'choices' => self::AFTER,
		'ui' => [ 'width' => 3 ],
	    ],
	    [
		//layout: 3 wide
		'key' => 'moveTo',
		'type' => 'text',
		'label' => 'Move to folder',
		'default' => '',
		'requiredIf' => [ 'if' => 'after', 'in' => [ 'move' ] ],
		'ui' => [ 'width' => 3, 'placeholder' => 'Processed', 'showIf' => [ 'key' => 'after', 'operator' => 'eq', 'value' => 'move' ] ],
	    ],
	    [
		//layout: 3 wide, on a new line
		'key' => 'saveAttachments',
		'type' => 'switch',
		'label' => 'Save attachments as project files',
		'default' => true,
		'ui' => [ 'width' => 3, 'newRow' => true ],
	    ],
	    //CLD: 2026-11-27T12:00:00+02:00: the folder of Files the saved files go in
	    self::filesFolderField([ 'ui' => [ 'showIf' => [ 'key' => 'saveAttachments', 'operator' => 'eq', 'value' => true ] ] ]),
	    [
		//layout: a limit (the last line)
		'key' => 'maxMessages',
		'type' => 'number',
		'label' => 'Messages per run',
		'required' => true,
		'default' => 10,
		'help' => 'Oldest first; the rest wait for the next run',
		'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => \data\Constants::MAIL_MAX_MESSAGES, 'skipEmpty' => true, 'message' => 'Between 1 and ' . \data\Constants::MAIL_MAX_MESSAGES ] ],
		'ui' => [ 'limit' => true, 'step' => 1, 'width' => 6 ],
	    ],
	    [
		//layout: a limit (the last line)
		'key' => 'maxSize',
		'type' => 'number',
		'label' => 'Largest message (MB)',
		'required' => true,
		'default' => 25,
		'help' => 'Larger messages are skipped',
		'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => \data\Constants::MAIL_MAX_SIZE_MB, 'skipEmpty' => true, 'message' => 'Between 1 and ' . \data\Constants::MAIL_MAX_SIZE_MB ] ],
		'ui' => [ 'limit' => true, 'step' => 1, 'width' => 6 ],
	    ],
	];
    }

    //a list of message objects (messageType()), named by the step's `variable` setting (default `mails`)
    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? 'mails') : 'mails';
	return \util\Validator::isIdentifier($name) ? [ $name => [ 'type' => 'array', 'info' => 'the messages read (oldest first; empty when there are none): [ { subject, from, text, html, attachments, ... } ]',
	    'items' => self::messageType() ] ] : [];
    }

    //the type of a message object
    public static function messageType() {
	return [
	    'type' => 'object',
	    'info' => 'a received message: { account, folder, uid, message_id, from, from_name, to, cc, reply_to (lists), subject, date (ISO 8601), text, html, in_reply_to, '
		. 'references (list), headers (lower-case name => value, or a list when repeated), attachments ([ { filename, contentType, size, disposition, file } ]), '
		. 'attachment_count, attachment_files (saved file ids) }',
	    //the fields and their types (util\Expression::typeAt: suggested after `mail.`, `mail.attachments[0].`)
	    'fields' => [
		'account' => [
		    'type' => 'string',
		    'info' => 'the mail credential'
		],
		'folder' => [
		    'type' => 'string'
		],
		'uid' => [
		    'type' => 'number'
		],
		'message_id' => [
		    'type' => 'string'
		],
		'from' => [
		    'type' => 'string',
		    'info' => 'the sender address'
		],
		'from_name' => [
		    'type' => 'string',
		    'info' => 'the sender name'
		],
		'to' => [
		    'type' => 'array',
		    'items' => [ 'type' => 'string' ]
		],
		'cc' => [
		    'type' => 'array',
		    'items' => [ 'type' => 'string' ]
		],
		'reply_to' => [
		    'type' => 'array',
		    'items' => [ 'type' => 'string' ]
		],
		'subject' => [
		    'type' => 'string'
		],
		'date' => [
		    'type' => 'string',
		    'info' => 'ISO 8601'
		],
		'text' => [ 'type' => 'string', 'info' => 'the text body' ],
		'html' => [ 'type' => 'string', 'info' => 'the HTML body' ],
		'in_reply_to' => [ 'type' => 'string' ],
		'references' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
		'headers' => [ 'type' => 'object', 'info' => 'lower-case name => value (a list when repeated), e.g. headers["x-mailer"]' ],
		'attachments' => [
		    'type' => 'array',
		    'items' => [
			'type' => 'object',
			'fields' => [
			    'filename' => [ 'type' => 'string' ],
			    'contentType' => [ 'type' => 'string' ],
			    'size' => [ 'type' => 'number', 'info' => 'bytes' ],
			    'disposition' => [ 'type' => 'string' ],
			    'file' => [ 'type' => 'string', 'info' => 'the saved project file id (none when not saved)' ]
			]
		    ]
		],
		'attachment_count' => [
		    'type' => 'number'
		],
		'attachment_files' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'info' => 'the saved file ids' ],
	    ] ];
    }

    //the step's work: one check of the mailbox, the messages picked go into the list
    //variable (empty when none, e.g. the first run of `new`); a failed check, or another run checking this step at the same time, fails the step
    public function execute($edgeId = null) {
	//models\MailPoll::read(), the log callable as an argument
	//CLD: 2026-11-27T12:00:00+02:00: the attachments' folder of Files and the credential with their expressions evaluated (MailPoll reads the settings as they are)
	$cfg = [ 'filesFolder' => $this->filesFolder(), 'credential' => $this->credentialId('credential') ] + (is_array($this->config) ? $this->config : []);
	$result = \models\MailPoll::read($this->exec, $this->wfid, $cfg, function($message) {
	    $this->exec->log($this->wfid, $message);
	}, $this->stateName());
	if (in_array($result['status'], [ 'error', 'busy' ], true))
	    throw new \ErrorException('Read emails: ' . $result['message']);

	$name = (string)$this->cfg('variable', 'mails');
	if (\util\Validator::isIdentifier($name))
	    $this->exec->setVariable($name, $result['mails']);
	return [ 0 ];
    }
}
