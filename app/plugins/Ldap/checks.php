<?php

/*
    the Ldap plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method of the check command
    (->check(), ->account, ...)
*/

return [
    //the LDAP sign-in, in an account made for it: provisioning, roles from (nested) groups, refusals, linking existing users, the owner kept, the directory not answering;
    //against the core's test server (commands/tests/LdapTestServer.php), with StartTLS when openssl is here
    'ldapsignin' => function() {
	$work = sys_get_temp_dir() . '/qflows-check-ldap-' . bin2hex(random_bytes(4));
	mkdir($work, 0700);
	$server = null;
	$ca = self::ldapCertificate($work) ? file_get_contents("{$work}/cert.pem") : null;
	file_put_contents("{$work}/dir.json", json_encode(self::ldapDirectory()));
	$om = \V::app()->om;
	$Auth = \plugins\Ldap\util\Auth::class;
	$account = \models\Account::create([ 'state' => 'active', 'name' => 'Check LDAP ' . uniqid() ]);
	$account->save();
	$restore = $this->account;
	\V::app()->var('rt.account', $account);
	$settings = null;
	\util\Http::$testing = [ '127.0.0.1' => [ '127.0.0.1' ] ];
	try {
	    $server = self::ldapServer($work, $ca !== null ? [ "--cert={$work}/cert.pem", "--key={$work}/key.pem" ] : []);
	    $port = $server[1];
	    $roles = $account->setupRoles();
	    //om->create (a new account has no settings)
	    $settings = $om->create('LdapSettings', [ 'aid' => $account->_id ]);
	    $settings->assign([ 'enabled' => true, 'directory' => 'ad', 'hosts' => "127.0.0.1:{$port}", 'encryption' => $ca !== null ? 'starttls' : 'none', 'caCert' => (string)$ca,
		'bindDn' => 'cn=svc,dc=example,dc=com', 'bindPassword' => 'svcpw', 'baseDn' => 'DC=example,DC=com', 'groupSource' => 'nested', 'groupMap' => [
		    [ 'group' => 'CN=Devs,OU=Groups,DC=example,DC=com', 'role' => (string)$roles['member']->_id ], [ 'group' => 'staff', 'role' => (string)$roles['participant']->_id ] ],
		'defaultRole' => '', 'provision' => true, 'linkExisting' => false, 'domains' => 'example.com', 'bareLogins' => false ]);
	    $valid = $settings->validates();
	    $this->check('LDAP sign-in: the settings are valid', [ true, [] ], [ $valid, $settings->errors() ]);
	    if (!$valid)
		return;
	    $settings->save();
	    $Auth::reset();
	    //the attempt, then rt.account back to the account of the checks (a sign-in sets the account signed in to)
	    $try = function($login, $password) use ($Auth, $account) {
		$r = $Auth::attempt($login, $password);
		\V::app()->var('rt.account', $account);
		if ($r === null)
		    return null;
		if (!$r['user'])
		    return 'refused:' . $r['reason'];
		return 'user:' . $r['user']->email . ':' . (string)\V::app()->om->findById('Role', (string)$r['user']->role)?->iname;
	    };
	    $erin = \models\User::create([ 'aid' => $account->_id, 'email' => 'erin@example.com', 'firstname' => 'Erin', 'lastname' => 'Local', 'state' => 'active', 'role' => $roles['member']->_id,
		'password' => \V::app()->security->generatePasswordHash('localpw') ]);
	    $erin->save();

	    $this->check('LDAP sign-in: by email (domain), refusals: a wrong password, locked out, no group, several entries; not handled: disabled, unknown, another domain, a bare name', [
		'user:ana@example.com:member', 'refused:User or password is incorrect', 'refused:The directory refused the sign-in: account locked out',
		'refused:Your directory groups do not give you access to ' . \V::app()->config('app.name'),
		'refused:Several directory entries have this name: ask the account owner', null, null, null, null ],
		[ $try('ana@example.com', 'anapw'), $try('ana@example.com', 'wrong'), $try('bob@example.com', 'bobpw'), $try('dave@example.com', 'davepw'),
		    $try('dup@example.com', 'dup1pw'), $try('gone@example.com', 'gonepw'), $try('nobody@example.com', 'x'), $try('ana@other.com', 'anapw'), $try('carol', 'carolpw') ]);
	    $ana = $om->findOne('User', [ 'aid' => $account->_id, 'email' => 'ana@example.com' ]);
	    $link = $ana ? $om->findOne('LdapLink', [ 'aid' => $ana->aid, 'user' => $ana->_id ]) : null;
	    $this->check('LDAP sign-in: the user created (names, no password), linked (DN, name), an LDAP user (no password here)', [ 'Ana Pop', '', 'cn=ana,ou=People,dc=example,dc=com', 'ana', 'LDAP' ],
		[ (string)$ana, (string)$ana?->password, $link?->dn, $link?->login, \sys\Identity::passwordSource($ana) ]);

	    $settings->bareLogins = true;
	    $settings->save();
	    $Auth::reset();
	    $this->check('LDAP sign-in: a bare name (bareLogins), nested groups (Ops in Staff: the second row, by name), the name from displayName, the email in lower case; ana by her directory name; frank: no email', [
		'user:carol@example.com:participant', [ 'Carol', 'Maria Dan' ], 'user:ana@example.com:member', 'refused:Your directory entry has no email address: ask the account owner' ],
		[ $try('carol', 'carolpw'), [ (string)$om->findOne('User', [ 'aid' => $account->_id, 'email' => 'carol@example.com' ])?->firstname,
		    (string)$om->findOne('User', [ 'aid' => $account->_id, 'email' => 'carol@example.com' ])?->lastname ], $try('ana', 'anapw'), $try('frank', 'frankpw') ]);

	    $this->check('LDAP sign-in: a local user of the account (Link existing users off): the local password, not the directory\'s', [ null, null ],
		[ $try('erin@example.com', 'localpw'), $try('erin@example.com', 'erinpw') ]);
	    $settings->linkExisting = true;
	    $settings->save();
	    $Auth::reset();
	    $identity = new \sys\Identity();
	    $this->check('LDAP sign-in: Link existing users on: the directory password links the user (role from the groups), the local one no longer works (Identity too)', [
		'user:erin@example.com:participant', 'refused:User or password is incorrect', false, 'User or password is incorrect', true ],
		[ $try('erin@example.com', 'erinpw'), $try('erin@example.com', 'localpw'), $identity->authenticate('erin@example.com', 'localpw'), $identity->reason,
		    (new \sys\Identity())->authenticate('erin@example.com', 'erinpw') ]);
	    \V::app()->var('rt.account', $account);

	    //no password here is left: of a user linked now, of one linked before with one (a temporary one too); the migration: only in the accounts with the LDAP sign-in on
	    $stored = fn() => (function($u) { return [ (string)$u->password, (bool)$u->must_change_password ]; })($om->findOne('User', [ 'aid' => $account->_id, 'email' => 'erin@example.com' ]));
	    $linkedNow = $stored();
	    $give = fn() => $om->updateOne('User', [ '_id' => $erin->_id, 'aid' => $account->_id ], [ '$set' => [ 'password' => \V::app()->security->generatePasswordHash('localpw'), 'must_change_password' => true ] ]);
	    $give();
	    $try('erin@example.com', 'erinpw');
	    $linkedBefore = $stored();
	    $migrate = new \ReflectionMethod(\util\Migrations::class, 'ldapPasswords');
	    $give();
	    $om->updateOne('LdapSettings', [ '_id' => $settings->_id, 'aid' => $account->_id ], [ '$set' => [ 'enabled' => false ] ]);
	    $migrate->invoke(null, false);
	    $keptOff = $stored()[0] !== '';
	    $om->updateOne('LdapSettings', [ '_id' => $settings->_id, 'aid' => $account->_id ], [ '$set' => [ 'enabled' => true ] ]);
	    $migrate->invoke(null, true);
	    $keptDry = $stored()[0] !== '';
	    $migrate->invoke(null, false);
	    $this->check('LDAP sign-in: the password here removed: when linked, at the sign-in of a user linked before; the migration ldapPasswords: not with the sign-in off, not dry, else removed', [
		[ '', false ], [ '', false ], true, true, [ '', false ] ], [ $linkedNow, $linkedBefore, $keptOff, $keptDry, $stored() ]);

	    //the last owner keeps the role; a role from the groups otherwise
	    $ana = $om->findById('User', (string)$ana->_id);
	    $ana->role = $roles['owner']->_id;
	    $ana->save();
	    $kept = $try('ana', 'anapw');
	    $owner2 = \models\User::create([ 'aid' => $account->_id, 'email' => 'owner2@example.com', 'firstname' => 'O', 'lastname' => 'Two', 'state' => 'active', 'role' => $roles['owner']->_id ]);
	    $owner2->save();
	    $this->check('LDAP sign-in: the last owner keeps Owner; with another owner, the groups\' role', [ 'user:ana@example.com:owner', 'user:ana@example.com:member' ], [ $kept, $try('ana', 'anapw') ]);

	    $trial = $Auth::trial($settings, 'dave@example.com', 'davepw');
	    $users = $om->count('User', [ 'aid' => $account->_id ]);
	    $trialOk = $Auth::trial($settings, 'ana', 'anapw');
	    \V::app()->var('rt.account', $account);
	    $this->check('LDAP sign-in: Try (nothing saved): refused with the groups found; signed in with the role', [ false, true, true, true, $users ],
		[ $trial['ok'], in_array('Groups: none', $trial['lines'], true), $trialOk['ok'], in_array('Role: Member (group CN=Devs,OU=Groups,DC=example,DC=com)', $trialOk['lines'], true),
		    $om->count('User', [ 'aid' => $account->_id ]) ]);

	    $settings->hosts = '127.0.0.1:1';
	    $settings->timeout = 2;
	    $settings->save();
	    $Auth::reset();
	    $this->check('LDAP sign-in: the directory not answering: an LDAP user is refused, an unknown email is not handled', [ 'refused:The directory cannot be reached: try again later', null ],
		[ $try('ana', 'anapw'), $try('zed@example.com', 'x') ]);

	    $bad = \plugins\Ldap\models\LdapSettings::create([ 'aid' => $account->_id, 'enabled' => true, 'directory' => 'openldap', 'hosts' => 'a b/c', 'baseDn' => 'dc=x', 'bindDn' => 'cn=x',
		'userFilter' => '(uid=x)', 'groupSource' => 'nested', 'domains' => 'not_a_domain', 'groupFilter' => '(cn=a' ]);
	    $bad->validates();
	    $this->check('LDAP settings refused: a server, a bind DN without password, a filter without {login}, a broken filter, nested groups outside AD, a domain', [
		'hosts', 'bindPassword', 'userFilter', 'groupFilter', 'groupSource', 'domains' ], array_values(array_intersect([ 'hosts', 'bindPassword', 'userFilter', 'groupFilter', 'groupSource', 'domains' ],
		array_keys($bad->errors()))));
	} finally {
	    \util\Http::$testing = [];
	    \V::app()->var('rt.account', $restore);
	    foreach($om->find('User', [ 'aid' => $account->_id ]) as $u)
		$u->delete();
	    foreach([ 'LdapLink', 'LdapSettings', 'Role', 'Project' ] as $name)
		foreach($om->find($name, [ 'aid' => $account->_id ]) as $o)
		    $o->delete();
	    $account->delete();
	    $Auth::reset();
	    if ($server) {
		proc_terminate($server[0]);
		proc_close($server[0]);
	    }
	    foreach(glob("{$work}/*") as $f)
		unlink($f);
	    rmdir($work);
	}
    },
];
