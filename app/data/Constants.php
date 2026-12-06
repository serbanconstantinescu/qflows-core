<?php

namespace data;

//constants shared by the app's parts
class Constants {
    //the sidebar's width limits (px; as app.sidebar's minWidth / maxWidth)
    const SIDEBAR_MIN_W = 250;
    const SIDEBAR_MAX_W = 400;

    //how long a "forgot password" link works (seconds)
    const RESET_VALID = 86400;
    //how long a project invitation's link works (seconds; models\user\ProjectInvite)
    const INVITE_VALID = 7 * 86400;
    //how long the link of a new user's welcome email works (seconds; UserController::create / send_link), as a project invitation's
    const WELCOME_VALID = self::INVITE_VALID;

    //the time units of the steps' time limits and schedules (Human task, AI step approvals, Run a workflow, Schedule): labels, seconds
    const TIME_UNITS = [
	'minutes' => 'Minutes',
	'hours' => 'Hours',
	'days' => 'Days'
    ];
    const TIME_UNIT_SECONDS = [
	'minutes' => 60,
	'hours' => 3600,
	'days' => 86400
    ];
    //with seconds: only the Wait step takes them (for the others a unit of seconds is no unit: a Task has no time limit then)
    const TIME_UNITS_ALL = [ 'seconds' => 'Seconds' ] + self::TIME_UNITS;
    const TIME_UNIT_SECONDS_ALL = [ 'seconds' => 1 ] + self::TIME_UNIT_SECONDS;

    //the largest request body accepted by the public endpoints (bytes): webhooks (HookController), MCP (McpController), the vendor triggers (TriggerController)
    const MAX_REQUEST_BODY = 1048576;

    //CLD: 2026-11-22T00:00:00Z: the largest response body kept by the HTTP request step (bytes; models\node\NodeAppHttp)
    const HTTP_MAX_RESPONSE = 20 * 1024 * 1024;
    //CLD: 2026-11-22T12:00:00Z: the Data table step's limits (models\node\NodeAppTable): rows of a query, rows of a list insert or upsert (as many as a Loop takes)
    const TABLE_MAX_LIMIT = 20000;
    const TABLE_MAX_INSERT = 20000;
    //CLD: 2026-11-22T00:00:00Z: the Code step's limits (models\node\NodeAppCode): the longest timeout (seconds), the J steps (statements + calls) of a run
    const CODE_MAX_TIMEOUT = 300;
    const CODE_MAX_STEPS = 10000000;
    //CLD: 2026-11-22T00:00:00Z: the items of a Loop's list at most (models\node\NodeCoreLoop)
    const LOOP_MAX_ITEMS = 20000;
    //CLD: 2026-11-22T00:00:00Z: the step executions of a run (one run() call), and of one pass of a loop (models\wf\WfExecution: protects against endless loops)
    const RUN_MAX_STEPS = 100000;

    //inbound email (models\MailPoll, util\MailParser, the Read emails step, the Email inbound trigger)
    //a message's MIME structure at most, against hostile messages (util\MailParser): nested multiparts, parts in total
    const MAIL_MAX_DEPTH = 20;
    const MAIL_MAX_PARTS = 500;
    //the headers kept as a variable (MailPoll::headerVars): names, characters per value
    const MAIL_MAX_HEADERS = 200;
    const MAIL_MAX_HEADER = 2000;
    //text / html kept per message (bytes): the message starting a run (MailPoll::messageVars' default), a message of a list (Read emails, Gmail)
    const MAIL_MAX_BODY = 512 * 1024;
    const MAIL_MAX_LIST_BODY = 64 * 1024;
    //Read emails and its polling (MailPoll): messages per read, a message's size (MB)
    const MAIL_MAX_MESSAGES = 50;
    const MAIL_MAX_SIZE_MB = 50;
    //the messages of one conversation accepted in an hour (the Email inbound trigger's Keep conversations)
    const MAIL_MAX_THREAD_RATE = 20;

    //the objects of a project that can be shared with other projects of the account and moved to another one (ShareController: the `object` parameter)
    const PROJECT_KINDS = [
	'DataTableDef',
	'Workflow',
	'Credential'
    ];

    //the model names that are not chat models (embeddings, speech, images, moderation, old completions): left out of the AI steps' choices (models\Credential)
    const NOT_CHAT = '/(embed|tts|whisper|transcribe|dall-e|gpt-image|moderation|davinci|babbage|rerank)/i';

    //the ways of encrypting a file (models\credential\CredentialEncryption)
    const ENCRYPT_METHODS = [
	'pgp' => 'PGP / GPG public key (the recipient\'s)',
	'pgp-symmetric' => 'PGP / GPG passphrase (symmetric)',
	'openssl-enc' => 'OpenSSL password (openssl enc)',
	'cms' => 'S/MIME / CMS certificate (the recipient\'s, .p7m)',
    ];
    //the ways of decrypting a file (util\FileDecrypt; models\credential\CredentialDecryption)
    const DECRYPT_METHODS = [
	'pgp' => 'PGP / GPG private key',
	'pgp-symmetric' => 'PGP / GPG passphrase (symmetric)',
	'openssl-enc' => 'OpenSSL password (openssl enc)',
	'cms' => 'S/MIME / CMS private key (.p7m)',
    ];
    //the ways of signing a file (util\FileSign; models\credential\CredentialSigning)
    const SIGN_METHODS = [
	'pgp' => 'PGP / GPG private key',
	'cms' => 'S/MIME / CMS: X.509 private key + certificate',
	'raw' => 'Private key, plain signature (RSA, EC, Ed25519)',
    ];
    //the ways of checking a file's signature (util\FileVerify; models\credential\CredentialVerification)
    const VERIFY_METHODS = [
	'pgp' => 'PGP / GPG public key (the signer\'s)',
	'cms' => 'S/MIME / CMS: trusted certificate (the signer\'s, or its CA)',
	'raw' => 'Public key, plain signature (RSA, EC, Ed25519)',
    ];
}
