<?php

/*
    the initial setup (controllers\SetupController): the system prerequisites, and the app.env file it writes
    the needs of the steps added since (FTP / SFTP: zlib, bz2, curl FTP/FTPS/SFTP, proc_open, gpg, openssl - recommended; Google: curl HTTPS)
    and the zip extension (XLSX table import)
    //the PDO drivers of the Database step's types (databaseChecks: recommended, web and console PHP); J's needs (sys\J: expressions, Code step) in the web PHP and in
    //the console PHP (the daemon runs them): J_EXTENSIONS, PCRE with Unicode
//  Setup::checks()                 [ [ 'name', 'ok' => bool, 'value' => what was found, 'need' => what is needed, 'required' => bool ], ... ]
//  Setup::ready($checks)           true when every required check passes
//  Setup::envContent($values)      the text of app.env (values single-quoted: literal, see V::parse_env)
//  Setup::writeEnv($content)       writes <V::configDir()>/app.env (a temporary file renamed into place); false when it cannot
//the install itself, shared by the browser setup and the command-line one (commands\SysCommand):
//  Setup::database($server)        connects to the database of $server and makes it the app's: null, or [ field, message ] (it has accounts, cannot connect)
//  Setup::install($server, $owner, &$error)   the indexes, the first account and its owner, app.env: the owner (a User), or null
//CLD: 2026-12-13T12:00:00+02:00: the plugins shipped in the core's repository (PLUGINS), listed in plugins.json by default:
//  Setup::listPlugins($plugins, &$error)   adds those of $plugins (PLUGINS) plugins.json does not name, each with the entry of its plugins.json.example (an entry of a
//                                  plugin split into others, SPLIT: replaced by its successors' first, in $replaced): the names added, or null with the reason
//                                  in $error (commands\SysCommand::plugins; install.sh (installing and updating) and the Docker image's start run it). A plugin loads only when
//                                  plugins.json lists it: turned off with "enabled": false (a removed entry is added again)
*/
namespace util;

class Setup {
    //the browser setup's steps: action of controllers\SetupController => title (views/setup/_steps.php)
    const STEPS = [ 'index' => 'Prerequisites', 'server' => 'Server', 'account' => 'First account' ];


    //CLD: 2026-12-13T12:00:00+02:00: the plugins kept in the core's repository (app/plugins/<Name>), listed in plugins.json by default (listPlugins); MultiTenant, of its
    //own repository, is not. One per vendor: its steps, credentials, triggers and checks (in the step picker in this order, after the core's); and the sign-ins (Ldap, Saml)
    const PLUGINS = [ 'Amazon', 'ANAF', 'Atlassian', 'Bitdefender', 'BNR', 'Brevo', 'Cargus', 'Checkmk', 'ECB', 'FanCourier', 'FGO', 'Fortinet', 'GitHub', 'GitLab', 'GLPI',
	'Google', 'HubSpot', 'Infobip', 'Ldap', 'Mailjet', 'Microsoft', 'Namecheap', 'Nextcloud', 'Okta', 'PatchMon', 'Proxmox', 'Salesforce', 'Sameday', 'Saml', 'SAP', 'Shopify', 'Slack',
	'SmartBill', 'Sophos', 'Stripe', 'Synology', 'TED', 'ThreatIntel', 'Veeam', 'VIES', 'VMware', 'Wazuh', 'Yousign', 'Zabbix', 'Zendesk' ];

    //CLD: 2026-12-13T12:00:00+02:00: the plugins split into others (0.99.1038: ITOps into its vendors' plugins, Hyper-V and Intune into Microsoft; 0.99.1039: RegionalRO and
    //RegionalEU into theirs): plugin => [ its successor => the product of the old plugin's `products` it was (null: none) ]. listPlugins replaces the old one's entry: each
    //successor on when the old one was and its `products` named it (no `products`: all of them)
    const SPLIT = [
	'ITOps' => [ 'Bitdefender' => 'gravityzone', 'Fortinet' => 'fortigate', 'Sophos' => 'sophos', 'Wazuh' => 'wazuh', 'Veeam' => 'veeam', 'Synology' => 'synology',
	    'Checkmk' => 'checkmk', 'Zabbix' => 'zabbix', 'PatchMon' => 'patchmon', 'VMware' => 'vmware', 'Proxmox' => 'proxmox', 'GLPI' => 'glpi', 'Namecheap' => 'namecheap' ],
	'RegionalRO' => [ 'ANAF' => null, 'BNR' => null, 'SmartBill' => null, 'FGO' => null, 'Sameday' => null, 'FanCourier' => null, 'Cargus' => null ],
	'RegionalEU' => [ 'VIES' => null, 'ECB' => null, 'TED' => null ],
    ];

    const PHP_MIN = '8.1.0';
    //the mongo-php-library in app/pkgs needs this driver
    //the library ships with the app (not checked); the mongodb extension is (driverCheck)
    const MONGODB_MIN = '2.3.0';
    //the PHP extensions the app uses (mongodb is checked with its version)
    const EXTENSIONS = [
	'openssl' => 'encrypted credentials, TLS',
	'mbstring' => 'text handling',
	'curl' => 'HTTP and AI steps, OAuth credentials',
	'json' => 'JSON',
	'iconv' => 'email and table import encodings',
	'simplexml' => 'XLSX table import',
	'ctype' => 'tokens',
	'session' => 'sign-in',
	'zip' => 'XLSX table import',
    ];
    //the PHP extensions J needs (sys\J: the expressions and the Code step; see app/sys/J/README.md), required in both PHPs
    const J_EXTENSIONS = [
	'mbstring' => 'J (expressions, Code step): strings',
	'json' => 'J: JSON',
	'ctype' => 'J: parsing',
    ];
    //J's regular expressions run on PCRE (always in PHP), with Unicode (the u modifier, \p{...})
    const PCRE_MIN = '10.30';
    //what only some steps need (recommended, not required: the app runs without them, those steps fail when used)
    //the PHP extensions of the FTP / SFTP steps (util\FileDecrypt::decompress, util\FileEncrypt compression)
    const STEP_EXTENSIONS = [
	'zlib' => 'FTP / SFTP steps: gzip (.gz) compression',
	'bz2' => 'FTP / SFTP step: bzip2 (.bz2) decompression',
    ];
    //the curl protocols of the FTP / SFTP steps (util\FtpClient; SFTP needs curl built with libssh)
    const STEP_CURL_PROTOCOLS = [ 'ftp', 'ftps', 'sftp' ];
    //the programs the FTP / SFTP steps run for encryption, decryption and signatures (util\FileDecrypt, FileEncrypt, FileSign, FileVerify)
    const STEP_TOOLS = [
	'gpg' => 'FTP / SFTP steps: PGP / GPG encryption and signatures',
	'openssl' => 'FTP / SFTP steps: OpenSSL and S/MIME encryption and signatures',
    ];
    //the extensions the daemon needs in the command-line PHP (app/v runs it; it may have other extensions than the web one); the
    //command-line PHP is checked only for these and for the same PHP version as the web one
    const CLI_PHP = '/usr/bin/php';
    const CLI_EXTENSIONS = [
	'pcntl' => 'the daemon: stop signals (SIGTERM, SIGINT)',
	'posix' => 'the daemon: stopping its workers',
    ];
    //folders the app writes to (BASE itself: app.env)
    const WRITABLE = [
	'' => 'app.env is written here',
	'logs' => 'logs',
	'tmp' => 'temporary files',
	//PID files
	'run' => 'PID files',
	'var' => 'stored files'
    ];

    public static function checks() {
	//the PHP version, the driver and the extensions: phpChecks (shared with the command-line PHP's)
	$loaded = [];
	foreach(get_loaded_extensions() as $ext)
	    $loaded[strtolower($ext)] = phpversion($ext) ?: 'loaded';
	//J_EXTENSIONS (one check an extension, both needs named) and PCRE
	$extensions = self::EXTENSIONS;
	foreach(self::J_EXTENSIONS as $ext => $why)
	    $extensions[$ext] = isset($extensions[$ext]) ? "{$extensions[$ext]}; {$why}" : $why;
	$checks = self::phpChecks('', PHP_VERSION, $loaded, $extensions);
	$checks[] = self::pcreCheck('', PCRE_VERSION, @preg_match('/^\p{Lu}$/u', "\u{C9}") === 1);

	//the steps' own needs: curl's HTTPS (required: HTTP, AI and Google steps, OAuth), then the FTP / SFTP steps' extensions, curl protocols,
	//proc_open and programs (recommended)
	$protocols = function_exists('curl_version') ? array_map('strtolower', (array)(curl_version()['protocols'] ?? [])) : [];
	$checks[] = [ 'name' => 'curl HTTPS', 'ok' => in_array('https', $protocols, true), 'value' => in_array('https', $protocols, true) ? 'yes' : 'no',
	    'need' => 'HTTP Request, AI and Google steps, OAuth credentials', 'required' => true ];
	foreach(self::STEP_EXTENSIONS as $ext => $why)
	    $checks[] = [ 'name' => "{$ext} extension", 'ok' => isset($loaded[$ext]), 'value' => $loaded[$ext] ?? 'not installed', 'need' => $why, 'required' => false ];
	$missing = array_values(array_diff(self::STEP_CURL_PROTOCOLS, $protocols));
	$checks[] = [ 'name' => 'curl ' . strtoupper(implode(', ', self::STEP_CURL_PROTOCOLS)), 'ok' => !$missing, 'value' => $missing ? 'missing: ' . implode(', ', $missing) : 'yes',
	    'need' => 'FTP / SFTP steps (SFTP: curl built with libssh)', 'required' => false ];
	//a function listed in disable_functions does not exist
	$checks[] = [ 'name' => 'proc_open', 'ok' => function_exists('proc_open'), 'value' => function_exists('proc_open') ? 'enabled' : 'disabled',
	    'need' => 'FTP / SFTP steps: runs gpg and openssl (encryption, signatures)', 'required' => false ];
	foreach(self::STEP_TOOLS as $tool => $why) {
	    $path = FileDecrypt::tool($tool, false);
	    $checks[] = [ 'name' => "Program: {$tool}", 'ok' => $path !== null, 'value' => $path ?? 'not installed', 'need' => $why, 'required' => false ];
	}

	foreach(self::WRITABLE as $dir => $why) {
	    //'' is the folder of app.env (V::configDir: NFN_CONFIG_DIR, else BASE)
	    $path = $dir === '' ? \V::configDir() : rtrim(BASE . '/' . $dir, '/');
	    $checks[] = [ 'name' => 'Writable: ' . ($dir === '' ? $path : $dir . '/'), 'ok' => is_dir($path) && is_writable($path), 'value' => !is_dir($path) ? 'missing' : (is_writable($path) ? 'writable' : 'not writable'),
		'need' => $why, 'required' => true ];
	}

	//the command-line PHP (the daemon): its PHP version, driver, pcntl, posix and the app's extensions (the same checks as the web PHP's); one warning (not required)
	//when it cannot be run from here
	$cli = self::cliInfo();
	if ($cli === null)
	    $checks[] = [ 'name' => 'Console PHP (' . self::CLI_PHP . ')', 'ok' => false, 'value' => 'cannot check',
		'need' => 'the daemon; run ' . self::CLI_PHP . ' -v and ' . self::CLI_PHP . ' -m to see it', 'required' => false ];
	//only the same PHP version as the web one, and CLI_EXTENSIONS
	else {
	    $checks[] = [ 'name' => 'PHP version (console PHP)', 'ok' => $cli['php'] === PHP_VERSION, 'value' => $cli['php'], 'need' => 'the same as the web PHP: ' . PHP_VERSION, 'required' => true ];
	    //the mongodb extension (the daemon uses the database)
	    $checks[] = self::driverCheck(' (console PHP)', $cli['ext']['mongodb'] ?? null);
	    //J_EXTENSIONS and PCRE (the daemon runs the expressions and the Code steps)
	    foreach(self::CLI_EXTENSIONS + self::J_EXTENSIONS as $ext => $why)
		$checks[] = [ 'name' => "{$ext} extension (console PHP)", 'ok' => isset($cli['ext'][$ext]), 'value' => $cli['ext'][$ext] ?? 'not installed', 'need' => $why, 'required' => true ];
	    $checks[] = self::pcreCheck(' (console PHP)', (string)($cli['pcre'][0] ?? ''), (bool)($cli['pcre'][1] ?? false));
	}

	//the database types of the Database step: each needs its PDO driver in both PHPs (the designer, the daemon); recommended
	array_push($checks, ...self::databaseChecks($loaded, $cli['ext'] ?? null));

	$checks[] = [ 'name' => 'HTTPS', 'ok' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'value' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'yes' : 'no',
	    'need' => 'the links the app sends are https://', 'required' => false ];
	return $checks;
    }

    //the checks of a PHP: its version, the MongoDB driver's version, $extensions ([ name => why ]); $loaded: [ lower case name => version ]; $suffix ends each name
    private static function phpChecks($suffix, $php, array $loaded, array $extensions) {
	$checks = [];
	$checks[] = [ 'name' => 'PHP version' . $suffix, 'ok' => version_compare($php, self::PHP_MIN, '>='), 'value' => $php, 'need' => self::PHP_MIN . ' or newer', 'required' => true ];
	$checks[] = self::driverCheck($suffix, $loaded['mongodb'] ?? null);
	foreach($extensions as $ext => $why)
	    $checks[] = [ 'name' => "{$ext} extension{$suffix}", 'ok' => isset($loaded[$ext]), 'value' => $loaded[$ext] ?? 'not installed', 'need' => $why, 'required' => true ];
	return $checks;
    }

    //one check a database type (plugins\Database\util\Db::TYPES): one of its PDO extensions in the web PHP ($web: [ lower case name => version ]) and
    //in the console PHP ($cli: the same, null when it cannot be run: the web PHP's only)
    public static function databaseChecks(array $web, ?array $cli) {
	$checks = [];
	foreach(\util\SqlDb::TYPES as $def) {
	    $extensions = array_values($def['drivers']);
	    $inWeb = array_values(array_filter($extensions, fn($x) => isset($web[$x])));
	    $inCli = $cli === null ? null : array_values(array_filter($extensions, fn($x) => isset($cli[$x])));
	    if (!$inWeb && !$inCli)
		$value = 'not installed: ' . implode(' or ', $extensions);
	    elseif (!$inWeb)
		$value = implode(', ', $inCli) . ', console PHP only';
	    elseif ($inCli === null)
		$value = implode(', ', $inWeb) . ' (console PHP not checked)';
	    elseif (!$inCli)
		$value = implode(', ', $inWeb) . ', not in the console PHP';
	    else
		$value = implode(', ', array_unique(array_merge($inWeb, $inCli)));
	    $checks[] = [ 'name' => "Database: {$def['label']}", 'ok' => $inWeb && ($inCli === null || $inCli), 'value' => $value,
		'need' => "Database step: {$def['label']} credentials (" . implode(' or ', $extensions) . ', in the web and the console PHP)', 'required' => false ];
	}
	return $checks;
    }

    //the mongodb extension of a PHP: loaded ($version: its version, null when not loaded), MONGODB_MIN or newer
    private static function driverCheck($suffix, $version) {
	return [ 'name' => 'MongoDB driver (mongodb extension)' . $suffix, 'ok' => $version !== null && version_compare($version, self::MONGODB_MIN, '>='),
	    'value' => $version ?? 'not loaded', 'need' => 'loaded, ' . self::MONGODB_MIN . ' or newer', 'required' => true ];
    }

    //the PCRE check of a PHP: the library's version ($version: PCRE_VERSION, e.g. "10.40 2022-04-14") and its Unicode support
    private static function pcreCheck($suffix, $version, $unicode) {
	$number = explode(' ', trim((string)$version))[0];
	return [ 'name' => 'PCRE' . $suffix, 'ok' => $number !== '' && version_compare($number, self::PCRE_MIN, '>=') && $unicode,
	    'value' => $number === '' ? 'unknown' : $number . ($unicode ? '' : ', no Unicode'), 'need' => self::PCRE_MIN . ' or newer, with Unicode: J regular expressions', 'required' => true ];
    }

    //the command-line PHP's version and extensions: [ 'php' => version, 'ext' => [ lower case name => version ] ], or null when it cannot be run from the web PHP
    //(missing, or proc_open disabled)
    private static function cliInfo() {
	if (!is_executable(self::CLI_PHP) || !function_exists('proc_open'))
	    return null;
	//pcre: [ PCRE_VERSION, Unicode support ] (as in checks())
	$code = '$e = []; foreach(get_loaded_extensions() as $x) $e[strtolower($x)] = phpversion($x) ?: "loaded"; '
	    . 'echo json_encode([ "php" => PHP_VERSION, "ext" => $e, "pcre" => [ PCRE_VERSION, @preg_match("/^\\p{Lu}\$/u", "\\u{C9}") === 1 ] ]);';
	$proc = @proc_open([ self::CLI_PHP, '-r', $code ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes);
	if (!is_resource($proc))
	    return null;
	$out = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$exit = proc_close($proc);
	$info = json_decode((string)$out, true);
	return $exit === 0 && is_string($info['php'] ?? null) && is_array($info['ext'] ?? null) ? $info : null;
    }

    public static function ready(array $checks) {
	foreach($checks as $c) {
	    if ($c['required'] && !$c['ok'])
		return false;
	}
	return true;
    }

    //$values: BASE_URL, MONGO_URI, MONGO_DB, SMTP_* , MAIL_FROM, ERRORS_EMAIL (empty ones are written empty; MAIL_FROM is left out when empty)
    //MAIL_INBOUND_DOMAIN is not asked: written commented out (the Email inbound trigger needs it; Haraka receives that domain)
    public static function envContent(array $v) {
	$lines = [
	    '#!/bin/bash',
	    '',
	    '#CLD: ' . date('c') . ': written by the initial setup (/setup)',
	    'BASE=' . self::envQuoted(BASE),
	    '',
	    'BASE_URL=' . self::envQuoted($v['BASE_URL']),
	    '',
	    '#mongo database',
	    '#mongodb://<username>:<password>@db1.example.net:27017,db2.example.net:2500/?replicaSet=test&connectTimeoutMS=300000',
	    '#see: https://docs.mongodb.com/manual/reference/connection-string/#connections-connection-options',
	    'MONGO_URI=' . self::envQuoted($v['MONGO_URI']),
	    'MONGO_DB=' . self::envQuoted($v['MONGO_DB']),
	    '',
	    '#outbound SMTP',
	    'SMTP_HOST=' . self::envQuoted($v['SMTP_HOST']),
	    'SMTP_PORT=' . (int)$v['SMTP_PORT'],
	    'SMTP_USERNAME=' . self::envQuoted($v['SMTP_USERNAME']),
	    'SMTP_PASSWORD=' . self::envQuoted($v['SMTP_PASSWORD']),
	    'SMTP_AUTH=' . ($v['SMTP_USERNAME'] !== '' ? 'true' : 'false'),
	    "#false, 'ssl', or 'tls'",
	    'SMTP_SECURE=' . ($v['SMTP_SECURE'] ? self::envQuoted($v['SMTP_SECURE']) : 'false'),
	    'SMTP_AUTOTLS=true',
	    '',
	    'SMTP_DOMAIN=' . self::envQuoted($v['SMTP_DOMAIN']),
	];
	if ($v['MAIL_FROM'] !== '')
	    $lines[] = 'MAIL_FROM=' . self::envQuoted($v['MAIL_FROM']);
	array_push($lines,
	    '',
	    '#where to report errors',
	    'ERRORS_EMAIL=' . self::envQuoted($v['ERRORS_EMAIL']),
	    '',
	    '#application secret used by \sys\Security encrypt/decrypt',
	    'APP_SECRET=' . self::envQuoted(bin2hex(random_bytes(32))),
	    '',
	    '#the domain of the inbound email addresses (Email inbound trigger; Haraka receives it: haraka/config/nfn.ini domain)',
	    "#MAIL_INBOUND_DOMAIN='" . ((string)parse_url($v['BASE_URL'], PHP_URL_HOST) ?: 'example.com') . "'",
	    '',
	    //HTTP_STEPS_ALLOW_PRIVATE (written false: the HTTP steps call public addresses only)
	    '#the HTTP Request and Download File steps may call this machine and its network (localhost, 10.x, 192.168.x, ...): true / false',
	    'HTTP_STEPS_ALLOW_PRIVATE=false',
	    '',
	    //CLD: 2027-01-02T20:00:00+02:00: AI_ALLOW_HOSTS (written empty: public addresses only)
	    '#the hosts and networks, not public, that the AI servers and MCP servers of the accounts may be on, e.g. localhost:11434,10.0.5.0/24 (empty: public addresses only)',
	    'AI_ALLOW_HOSTS=',
	    '',
	    //APP_DEBUG (written false: no error details)
	    '#development mode: error details on the pages: true / false',
	    'APP_DEBUG=false',
	    '',
	    //LOG_LEVEL (written INFO)
	    '#the least severe messages written to logs/app.log: ERROR, WARN, INFO or DEBUG',
	    'LOG_LEVEL=INFO',
	    '',
	);
	return implode("\n", $lines);
    }

    //$s single-quoted for app.env (literal: see V::parse_env)
    private static function envQuoted($s) {
	return "'" . (string)$s . "'";
    }


    //shared by the browser setup (controllers\SetupController) and the command-line one (commands\SysCommand)
    //connects to the server's database ($server: ServerForm::values()) and makes it the app's; it must have no account yet. Returns null, or [ field, message ]
    public static function database(array $server) {
	try {
	    $mongo = new \sys\Mongo([ 'uri' => (string)$server['mongo_uri'], 'database' => (string)$server['mongo_db'], 'uriOptions' => [ 'serverSelectionTimeoutMS' => 5000 ] ]);
	    $mongo->selectDatabase((string)$server['mongo_db'])->command([ 'ping' => 1 ]);
	} catch (\Throwable $e) {
	    return [ 'mongo_uri', 'Cannot connect: ' . $e->getMessage() ];
	}
	\V::app()->mongo = $mongo;
	if (\V::app()->om->count('Account', []) > 0)
	    return [ 'mongo_db', 'This database already has accounts: choose another one, or empty it' ];
	return null;
    }

    //$owner: account_name, username, email, firstname, lastname, password
    //creates the first account and writes app.env; returns the owner (a User), or null with the reason in $error
    public static function install(array $server, array $owner, &$error) {
	//one setup at a time
	$lock = fopen(BASE . '/tmp/setup.lock', 'c');
	if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
	    $error = 'Another setup is running';
	    return null;
	}
	try {
	    //app.env in V::configDir()
	    if (is_file(\V::configDir() . '/app.env')) {
		$error = 'The app is already set up (app.env exists): reload the page';
		return null;
	    }

	    //the database of step 2, checked again
	    $problem = self::database($server);
	    if ($problem) {
		$error = $problem[1];
		return null;
	    }
	    $om = \V::app()->om;

	    $failed = array_filter($om->createIndexes(), fn($r) => $r['error'] !== null);
	    if ($failed) {
		$error = 'Indexes not created: ' . implode('; ', array_map(fn($r) => $r['label'] . ': ' . $r['error'], $failed));
		return null;
	    }

	    $account = \models\Account::create([ 'state' => 'active', 'name' => trim((string)$owner['account_name']) ]);
	    if (!$account->validates() || !$account->save())
		throw new \ErrorException('setup: the account was not saved: ' . json_encode($account->errors()));
	    \V::app()->var('rt.account', $account);
	    try {
		$roles = $account->setupRoles();
		$user = \models\User::create([ 'aid' => $account->_id, 'username' => trim((string)$owner['username']), 'email' => (string)$owner['email'],
		    'firstname' => trim((string)$owner['firstname']), 'lastname' => trim((string)$owner['lastname']),
		    'password' => \V::app()->security->generatePasswordHash((string)$owner['password']), 'state' => 'active', 'role' => $roles['owner']->_id ]);
		if (!$user->validates() || !$user->save())
		    throw new \ErrorException('setup: the user was not saved: ' . json_encode($user->errors()));

		$url = rtrim(trim((string)$server['base_url']), '/');
		$content = \util\Setup::envContent([
		    'BASE_URL' => $url,
		    'MONGO_URI' => trim((string)$server['mongo_uri']),
		    'MONGO_DB' => (string)$server['mongo_db'],
		    'SMTP_HOST' => trim((string)$server['smtp_host']),
		    'SMTP_PORT' => (int)$server['smtp_port'],
		    'SMTP_USERNAME' => trim((string)$server['smtp_username']),
		    'SMTP_PASSWORD' => (string)$server['smtp_password'],
		    'SMTP_SECURE' => in_array((string)$server['smtp_secure'], [ 'tls', 'ssl' ], true) ? (string)$server['smtp_secure'] : '',
		    'SMTP_DOMAIN' => (string)parse_url($url, PHP_URL_HOST),
		    'MAIL_FROM' => trim((string)$server['mail_from']),
		    'ERRORS_EMAIL' => (string)$owner['email'],
		]);
		if (!\util\Setup::writeEnv($content))
		    throw new \ErrorException('app.env could not be written in ' . \V::configDir());
	    } catch (\Throwable $e) {
		//no half-made account
		foreach($om->find('User', [ 'aid' => $account->_id ]) as $u)
		    $u->delete();
		foreach($om->find('Role', [ 'aid' => $account->_id ]) as $r)
		    $r->delete();
		$account->delete();
		$error = 'Setup failed: ' . $e->getMessage();
		return null;
	    }
	    \V::app()->log->info('setup: account ' . $account->name . ' created, owner ' . $user->username . ', app.env written');
	    return $user;
	} finally {
	    flock($lock, LOCK_UN);
	    fclose($lock);
	}
    }

    //CLD: 2026-12-13T12:00:00+02:00: the plugins of $plugins (PLUGINS) that <V::configDir()>/plugins.json does not name, added with the entry of their plugins.json.example (else
    //{ "enabled": true }); the file written whole (a temporary file renamed into place). The names added, or null with the reason in $error (the file is not a
    //JSON object, or cannot be written)
    public static function listPlugins(array $plugins, &$error = null, &$replaced = []) {
	$file = \V::configDir() . '/plugins.json';
	$list = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
	if (!is_array($list) || array_is_list($list) && $list !== []) {
	    $error = "$file is not a JSON object of the plugins";
	    return null;
	}
	$added = [];
	//CLD: 2026-12-13T12:00:00+02:00: a plugin split into others (SPLIT): its entry replaced by its successors' (those plugins.json does not name yet); in $replaced:
	//old => [ successor, or "successor (off)" ]
	$replaced = [];
	foreach(self::SPLIT as $old => $successors) {
	    if (!array_key_exists($old, $list))
		continue;
	    $on = ($list[$old]['enabled'] ?? true) !== false;
	    $products = $list[$old]['products'] ?? null;
	    foreach($successors as $name => $product) {
		if (array_key_exists($name, $list) || !is_file(BASE . "/app/plugins/$name/Plugin.php"))
		    continue;
		$list[$name] = [ 'enabled' => $on && (!is_array($products) || in_array($product, $products, true)) ];
		$replaced[$old][] = $list[$name]['enabled'] ? $name : "$name (off)";
	    }
	    unset($list[$old]);
	    $replaced[$old] ??= [];
	}
	foreach($plugins as $name) {
	    $dir = BASE . "/app/plugins/$name";
	    if (array_key_exists($name, $list) || !is_file("$dir/Plugin.php"))
		continue;
	    $example = is_file("$dir/plugins.json.example") ? json_decode((string)file_get_contents("$dir/plugins.json.example"), true) : null;
	    $list[$name] = is_array($example[$name] ?? null) ? $example[$name] : [ 'enabled' => true ];
	    $added[] = $name;
	}
	if (!$added && !$replaced)
	    return [];
	$content = json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
	$tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
	if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content) || !@rename($tmp, $file)) {
	    @unlink($tmp);
	    $error = "$file could not be written";
	    return null;
	}
	return $added;
    }

    public static function writeEnv($content) {
	//in V::configDir() (NFN_CONFIG_DIR, else BASE)
	$file = \V::configDir() . '/app.env';
	$tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
	if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) {
	    @unlink($tmp);
	    return false;
	}
	//it holds secrets
	@chmod($tmp, 0640);
	if (!@rename($tmp, $file)) {
	    @unlink($tmp);
	    return false;
	}
	return true;
    }
}
