<?php

namespace controllers;

class SiteController extends \sys\BaseController {

    //session key of the accounts to choose from after a sign-in whose name and password fit users of several accounts (login, choose_account),
    //and how long the choice waits (seconds)
    const CHOICES = 'login_choices';
    const CHOICES_TTL = 300;
    //CLD: 2026-12-13T12:00:00+02:00: session key of a user signing in with a temporary password (User::must_change_password: signIn, new_password), and how long the
    //new password is waited for (seconds)
    const PW_CHANGE = 'login_pw_change';
    const PW_CHANGE_TTL = 600;

    public function login($req, $resp) {
	$this->layout = 'bare';
	//CLD: 2026-11-23T23:30:00+02:00: ?return=: where to go after signing in (the qflows.eu site's pages: sys\User::setReturnUrlIfAllowed); signed in already: there at once
	if (isset($req->query['return'])) {
	    \V::app()->user->setReturnUrlIfAllowed($req->query['return']);
	    if (!\V::app()->user->isGuest)
		$resp->redirect(\V::app()->user->getReturnUrl('/site/index'));
	}

	$form = \models\user\LoginForm::create();

	if ($req->is('post')) {
	    $form->assign($req->data);
	    //the sign-in throttle (models\user\LoginThrottle): a locked name or address is refused before the password is checked
	    $nameKey = \models\user\LoginThrottle::nameKey($form->username);
	    $ipKey = \models\user\LoginThrottle::ipKey($req->userIP);
	    $lockedFor = max(\models\user\LoginThrottle::lockedFor($nameKey), \models\user\LoginThrottle::lockedFor($ipKey));
	    if ($lockedFor > 0) {
		$form->errors('password', \models\user\LoginThrottle::message($lockedFor));
		$resp->status = 429;
	    } elseif ($form->validates()) {
		//search for a user
		$identity = new \sys\Identity();
		if ($identity->authenticate($form->username, $form->password)) {
		    \models\user\LoginThrottle::clear($nameKey);
		    //signIn() (the 2FA step when the user has one, the login, the audit entry; shared with the sign-up and the password reset)
		    $this->signIn(\V::app()->om->findById('User', $identity->data()['_id']), !empty($form->rememberme));
		} elseif (!empty($identity->choices)) {
		    //the name and password fit users of several accounts: the user picks one (choose_account); the password was right
		    \models\user\LoginThrottle::clear($nameKey);
		    $_SESSION[self::CHOICES] = [
			'users' => array_map(fn($u) => (string)$u->_id, $identity->choices),
			'remember' => !empty($form->rememberme),
			'expires' => time() + self::CHOICES_TTL,
		    ];
		    $resp->redirect('/site/choose_account');
		} else {
		    $form->errors('password', $identity->reason);
		    //CLD: 2026-11-17T22:30:00+02:00: the email in lower case, as stored
		    //audit log: a failed login of an existing user (the entry belongs to the user's account; unknown names are not recorded)
		    $failed = \V::app()->om->findOne('User', [ '$or' => [ [ 'username' => (string)$form->username ], [ 'email' => mb_strtolower(trim((string)$form->username)) ] ] ]);
		    if (!empty($failed))
			\models\AuditLog::record('login.failed', $failed, 'wrong password, or the user is not active', [], null, $failed);
		    //counted for the name and the address; a new lock is recorded
		    $nameLocked = \models\user\LoginThrottle::fail($nameKey);
		    $ipLocked = \models\user\LoginThrottle::fail($ipKey);
		    if ($nameLocked || $ipLocked) {
			$what = $nameLocked ? 'sign-in name' : 'address ' . $req->userIP;
			\V::app()->log->warn("SiteController: sign-in locked for {$what} (login `" . (string)$form->username . '`)');
			if (!empty($failed))
			    \models\AuditLog::record('login.locked', $failed, "too many failed sign-ins: {$what} locked", [], null, $failed);
		    }
		}
	    }
	}
	$this->render('login', compact('form'));
    }

    //the link of a project invitation (models\user\ProjectInvite): the user's name and password; then the user (of the invitation's account, account role
    //Member, active), a member of the invited projects, signed in on the project. When the address became a user of the account meanwhile, it joins the projects and signs in as usual.
    //An expired / used link says so
    public function invite($req, $resp) {
	if (!\V::app()->user->isGuest)
	    $resp->redirect('/site/index');
	$this->layout = 'bare';
	$om = \V::app()->om;
	$token = (string)($req->query['t'] ?? '');
	$invite = \models\user\ProjectInvite::findByToken($token);
	$account = $invite ? $om->findById('Account', (string)$invite->aid) : null;
	$project = $account ? $om->findOne('Project', [ '_id' => $invite->project, 'aid' => $account->_id ]) : null;
	if (!$project)
	    $invite = null;
	$existing = $invite ? $om->findOne('User', [ 'aid' => $account->_id, 'email' => (string)$invite->email ]) : null;
	if ($existing) {
	    \V::app()->var('rt.account', $account);
	    $invite->accept($existing);
	}
	$form = \models\user\InviteForm::create();
	if ($invite && !$existing && $req->is('post')) {
	    $form->assign($req->data);
	    if ($form->validates()) {
		\V::app()->var('rt.account', $account);
		$role = $om->findOne('Role', [ 'aid' => $account->_id, 'iname' => 'member' ]);
		$user = \models\User::create([ 'aid' => $account->_id, 'email' => (string)$invite->email, 'firstname' => trim((string)$form->firstname),
		    'lastname' => trim((string)$form->lastname), 'password' => \V::app()->security->generatePasswordHash((string)$form->new_password),
		    'state' => 'active', 'role' => $role->_id ?? null ]);
		if (!$user->validates() || !$user->save())
		    throw new \ErrorException('invite: the user was not saved: ' . json_encode($user->errors()));
		\models\AuditLog::record('signup', $user, 'joined ' . $account->name . ' (invitation to ' . $project->name . ')', [], null, $user);
		$joined = $invite->accept($user);
		//CLD: 2026-11-13T10:00:00Z: signed in on the invited project (else the first one joined) as the last opened one: Boot then picks it and makes the personal project
		$ids = array_map(fn($p) => (string)$p->_id, $joined);
		$first = in_array((string)$project->_id, $ids, true) ? $project->_id : ($joined[0]->_id ?? null);
		if ($first)
		    $user->rememberPrefs([ 'last_project' => $first ]);
		$this->signIn($user);
	    }
	}
	$this->render('invite', [ 'form' => $form, 'invite' => $invite, 'project' => $project, 'account' => $account, 'existing' => $existing, 'token' => $token ]);
    }

    //signs user $user in and goes to the app:
    //first the 2FA step when the user has one (unless $tfaDone),
    //CLD: 2026-12-13T12:00:00+02:00: then, for a temporary password (must_change_password), the new password (new_password: it signs in after it),
    //else the login (persistent: $remember) and its audit entry ($details)
    //public static: also used by the Registration plugin's sign-up (uses no controller state; $this->signIn() calls still work)
    public static function signIn($user, $remember = false, $details = null, $tfaDone = false) {
	if (!$tfaDone && !empty($user->tfa_secret)) {
	    $_SESSION['tfa_user_id'] = (string)$user->_id;
	    //carry the "remember me" choice over the 2FA step
	    $_SESSION['tfa_remember'] = $remember;
	    \V::app()->response->redirect('/site/tfa');
	}
	if (!empty($user->must_change_password)) {
	    $_SESSION[self::PW_CHANGE] = [ 'user' => (string)$user->_id, 'remember' => $remember, 'expires' => time() + self::PW_CHANGE_TTL ];
	    \V::app()->response->redirect('/site/new_password');
	}
	$identity = new \sys\Identity();
	if (!$identity->authenticateById((string)$user->_id))
	    \V::app()->response->redirect('/site/login');
	\V::app()->user->login($identity, $remember);
	\models\AuditLog::record('login', $user, $details);
	//CLD: 2026-11-23T23:30:00+02:00: back to the page that asked for the sign-in (sys\User::loginRequired, ?return= of the sign-in page), else the home page
	\V::app()->response->redirect(\V::app()->user->getReturnUrl('/site/index'));
    }

    //CLD: 2026-12-13T12:00:00+02:00: the new password of a user who signed in with a temporary one (signIn: PW_CHANGE, its password and 2FA already checked): twice,
    //NewPasswordForm's rules, not the temporary one; then saved, must_change_password cleared, the user's other sessions ended, and the user signed in
    public function new_password($req, $resp) {
	if (!\V::app()->user->isGuest)
	    $resp->redirect('/site/index');
	$this->layout = 'bare';

	$pending = $_SESSION[self::PW_CHANGE] ?? null;
	$user = ($pending['expires'] ?? 0) >= time() ? \V::app()->om->findOne('User', [ '_id' => (string)($pending['user'] ?? ''), 'state' => 'active' ]) : null;
	if (!$user || empty($user->must_change_password)) {
	    unset($_SESSION[self::PW_CHANGE]);
	    $resp->redirect('/site/login');
	}

	$form = \models\user\NewPasswordForm::create();
	if ($req->is('post')) {
	    $form->assign($req->data);
	    $valid = $form->validates();
	    if ($valid && \V::app()->security->validatePasswordHash((string)$form->new_password, $user->password)) {
		$form->errors('new_password', \V::t('Choose a password other than the temporary one'));
		$valid = false;
	    }
	    if ($valid) {
		unset($_SESSION[self::PW_CHANGE]);
		\V::app()->var('rt.account', \V::app()->om->findById('Account', (string)$user->aid));
		$user->password = \V::app()->security->generatePasswordHash((string)$form->new_password);
		$user->must_change_password = false;
		if (!$user->save())
		    throw new \ErrorException('new_password: the password was not saved: ' . json_encode($user->errors()));
		//CLD: 2027-01-02T16:00:00+02:00: an unused "forgot password" or welcome link no longer works
		$user->clearPasswordReset();
		\V::app()->session->endFor($user->_id);
		\models\AuditLog::record('password.changed', $user, 'the temporary password replaced at sign-in; the other sessions ended', [], null, $user);
		$this->signIn($user, !empty($pending['remember']), 'after choosing a password', true);
	    }
	}
	$form->new_password = '';
	$form->cfm_password = '';
	$this->render('new_password', [ 'form' => $form, 'user' => $user ]);
    }

    //forgot username or password (user's choices: the email asked; for each active user of that address - an address may sign in to several accounts -
    //an email with the username and a link to set a new password, valid once for 24 hours; the same answer whether or not the address has an account)
    public function forgot($req, $resp) {
	if (!\V::app()->user->isGuest)
	    $resp->redirect('/site/index');
	$this->layout = 'bare';
	$form = \models\user\EmailForm::create();
	$sent = false;
	//CLD: 2026-12-13T12:00:00+02:00: the installation sends no email: the page says to ask an administrator (a temporary password), no link is made
	$noMail = \util\EmailSend::installationServer() === null;
	if ($req->is('post') && !$noMail) {
	    $form->assign($req->data);
	    //rate limits (models\user\LoginThrottle; SOC2.md gap 12): per address, refused with 429 once over; per email, nothing is sent once over, with the same answer
	    //(the page tells nothing about the accounts)
	    $ipKey = \models\user\LoginThrottle::resetIpKey($req->userIP);
	    $ipLocked = \models\user\LoginThrottle::lockedFor($ipKey);
	    if ($ipLocked > 0) {
		$form->errors('email', \models\user\LoginThrottle::message($ipLocked));
		$resp->status = 429;
	    } elseif ($form->validates()) {
		if (\models\user\LoginThrottle::fail($ipKey))
		    \V::app()->log->warn('SiteController: password reset requests locked for ' . $ipKey);
		$emailKey = \models\user\LoginThrottle::resetEmailKey((string)$form->email);
		$emailLocked = \models\user\LoginThrottle::lockedFor($emailKey) > 0;
		if (!$emailLocked && \models\user\LoginThrottle::fail($emailKey))
		    \V::app()->log->warn('SiteController: password reset emails locked for ' . $emailKey);
		//absolute url from V::createAbsoluteUrl (app.env BASE_URL, always https://)
		foreach($emailLocked ? [] : \V::app()->om->find('User', [ 'email' => (string)$form->email, 'state' => 'active' ]) as $user) {
		    //not for a user whose password is kept elsewhere (e.g. an LDAP user: the directory's password)
		    if (\sys\Identity::passwordSource($user) !== null)
			continue;
		    //User::startPasswordReset
		    $token = $user->startPasswordReset(\V::app()->request->userIP);
		    $account = \V::app()->om->findById('Account', (string)$user->aid);
		    //CLD: 2026-12-21T12:00:00+02:00: in the user's language (User::language), not the login page's
		    \util\EmailSend::system('password_reset', (string)$user->email, [ 'username' => (string)($user->username ?: $user->email), 'email' => (string)$user->email,
			'account' => (string)($account->name ?? '') ?: (string)$account->hostname, 'link' => \V::app()->createAbsoluteUrl('/site/reset', [ 't' => $token ]) ], $user->language($account));
		}
		$sent = true;
	    }
	}
	$this->render('forgot', compact('form', 'sent', 'noMail'));
    }

    //the link of a "forgot" email: a new password (twice; NewPasswordForm's rules); then the user's other sessions are ended, their links are used up, their MCP server tokens revoked, a
    //"password changed" email is sent, and the user is signed in here (2FA still asked when set)
    public function reset($req, $resp) {
	if (!\V::app()->user->isGuest)
	    $resp->redirect('/site/index');
	$this->layout = 'bare';
	$token = (string)($req->query['t'] ?? '');

	//User::findByResetToken
	$user = \models\User::findByResetToken($token);
	//a link of a user whose password is kept elsewhere (e.g. an LDAP user) does not work
	if ($user && \sys\Identity::passwordSource($user) !== null)
	    $user = null;
	$form = \models\user\NewPasswordForm::create();
	if ($user && $req->is('post')) {
	    $form->assign($req->data);
	    if ($form->validates()) {
		\V::app()->var('rt.account', \V::app()->om->findById('Account', (string)$user->aid));
		$user->password = \V::app()->security->generatePasswordHash((string)$form->new_password);
		//CLD: 2026-12-13T12:00:00+02:00: a password the user chose: a temporary one given before no longer asks for a new one
		$user->must_change_password = false;
		if (!$user->save())
		    throw new \ErrorException('reset: the password was not saved: ' . json_encode($user->errors()));
		//User::clearPasswordReset
		$user->clearPasswordReset();
		$revoked = $user->revokeMcpTokens();
		\V::app()->session->endFor($user->_id);
		\models\AuditLog::record('password.reset', $user, 'with a "forgot" link; the other sessions ended' . ($revoked ? ", MCP server tokens revoked: {$revoked}" : ''), [], null, $user);
		//absolute url from V::createAbsoluteUrl (app.env BASE_URL, always https://)
		\util\EmailSend::system('password_changed', (string)$user->email, [ 'email' => (string)$user->email, 'login' => \V::app()->createAbsoluteUrl('/site/login') ],
		    $user->language());
		$this->signIn($user, false, 'after a password reset');
	    }
	}
	$this->render('reset', [ 'form' => $form, 'user' => $user, 'token' => $token ]);
    }

    //the accounts a sign-in's name and password fit (login: CHOICES): the user picks one and is signed in there (2FA still asked when set)
    public function choose_account($req, $resp) {
	if (!\V::app()->user->isGuest)
	    $resp->redirect('/site/index');
	$this->layout = 'bare';

	$pending = $_SESSION[self::CHOICES] ?? null;
	if (empty($pending['users']) || ($pending['expires'] ?? 0) < time()) {
	    unset($_SESSION[self::CHOICES]);
	    $resp->redirect('/site/login');
	}

	$om = \V::app()->om;
	$choices = [];
	foreach($pending['users'] as $id) {
	    $user = $om->findOne('User', [ '_id' => $id, 'state' => 'active' ]);
	    $account = $user ? $om->findById('Account', (string)$user->aid) : null;
	    if ($account)
		$choices[$id] = [ 'user' => $user, 'account' => (string)($account->name ?? '') ?: (string)$account->hostname ];
	}

	if ($req->is('post')) {
	    $id = (string)($req->data['user'] ?? '');
	    if (!isset($choices[$id]))
		$resp->redirect('/site/choose_account');
	    unset($_SESSION[self::CHOICES]);
	    $this->signIn($choices[$id]['user'], !empty($pending['remember']), 'account chosen at sign-in');
	}

	$this->render('choose_account', [ 'choices' => $choices ]);
    }

    public function tfa($req, $resp) {
	$this->layout = 'bare';

	$user_id = $_SESSION['tfa_user_id'] ?? null;
	if (empty($user_id))
	    $resp->redirect('/site/login');

	if ($req->is('post')) {
	    //"remember me" choice saved by login()
	    $remember = !empty($_SESSION['tfa_remember']);
	    unset($_SESSION['tfa_user_id'], $_SESSION['tfa_remember']);

	    $code = $req->data['code'] ?? null;
	    if (empty($code))
		$resp->redirect('/site/login');

	    $user = \V::app()->om->findById('User', $user_id);
	    //the 2FA throttle (models\user\LoginThrottle, per user): a locked user's code is not checked
	    $tfaKey = \models\user\LoginThrottle::tfaKey($user_id);
	    $lockedFor = \models\user\LoginThrottle::lockedFor($tfaKey);
	    if ($lockedFor > 0) {
		$error = \models\user\LoginThrottle::message($lockedFor);
		$resp->status = 429;
	    //a code is accepted once (User::useTfaCode); a reused one counts as wrong
	    } elseif (!empty($user) && $user->useTfaCode($code)) {
		\models\user\LoginThrottle::clear($tfaKey);
		//signIn()
		$this->signIn($user, $remember, 'with a 2FA code', true);
	    } elseif (!empty($user)) {
		//audit log
		\models\AuditLog::record('login.failed', $user, 'wrong 2FA code', [], null, $user);
		//counted; a new lock is recorded
		$error = \V::t('The code is not correct. Sign in again.');
		if (\models\user\LoginThrottle::fail($tfaKey)) {
		    \V::app()->log->warn("SiteController: 2FA locked for user {$user_id}");
		    \models\AuditLog::record('login.locked', $user, 'too many wrong 2FA codes: 2FA locked', [], null, $user);
		    $error = \models\user\LoginThrottle::message(\models\user\LoginThrottle::lockedFor($tfaKey));
		}
	    }
	}

	//$error: a wrong code or a lock
	$this->render('tfa', [ 'error' => $error ?? null ]);
    }

    public function logout($req, $resp) {
	if (\V::app()->user->isGuest)
	    \V::app()->response->redirect(\V::app()->user->getLoginUrl());

	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));

	//audit log (before: the user is still known)
	\models\AuditLog::record('logout', \V::app()->om->findById('User', \V::app()->user->_id));
	\V::app()->user->logout();
	$resp->redirect(\V::app()->user->getLoginUrl());
    }

    public function index($req, $resp) {
	if (\V::app()->user->isGuest)
	    \V::app()->response->redirect(\V::app()->user->getLoginUrl());

	$this->render('index');
    }

    //the figures of the Overview dashboard (public_html/js/app.overview.js), JSON, for the current project and ?period=24h|7d|30d|90d:
    //tiles (executions, success rate, run time p50 / p95, running now, open tasks; with the previous period), executions per hour / day (completed, error), by trigger,
    //CLD: 2026-12-22T22:45:00Z: tasksElsewhere: the user's open tasks in the other projects when they have none in this one (a new member starts in their empty personal project); else 0;
    //start: while the project has no workflow, for who may create one: how to start (assistant: 'ready', 'setup' - may set it up -, or null)
    //per workflow (runs, success, p50 / p95, last run, runs per bucket), failing steps, stuck work (long runs, late wake-ups, overdue tasks), recent executions.
    //Only the workflows the user may read (Workflow::read); without any, only the user's open tasks. Buckets and durations in ms; moments (at, since) as ISO 8601
    //(app.formatter.timeAgo takes them)
    const OVERVIEW_PERIODS = [ '24h' => [ 86400, 3600 ], '7d' => [ 7 * 86400, 86400 ], '30d' => [ 30 * 86400, 86400 ], '90d' => [ 90 * 86400, 86400 ] ];
    const OVERVIEW_MAX = 50000;
    //a run (not sleeping) this long is listed as stuck
    const OVERVIEW_LONG_RUN = 900;

    public function overview($req, $resp) {
	//CLD: 2026-11-28T18:00:00+02:00: to the sign-in page (an ajax request: 401 with X-Login, app.session says the session has ended: sys\http\Response::redirect)
	if (\V::app()->user->isGuest)
	    \V::app()->response->redirect(\V::app()->user->getLoginUrl());
	$om = \V::app()->om;
	$user = \V::app()->user;
	$account = \V::app()->config('rt.account');
	$project = $om->findOne('Project', [ '_id' => $user->crtProject, 'aid' => $account->_id ?? null ]);
	if (!$project || !$user->can('Project::read', [ 'object' => $project ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	$period = isset(self::OVERVIEW_PERIODS[$req->query['period'] ?? '']) ? (string)$req->query['period'] : '7d';
	[ $length, $step ] = self::OVERVIEW_PERIODS[$period];
	$tz = new \DateTimeZone(date_default_timezone_get());
	$now = time();
	//buckets end with the current hour / day (local time)
	$last = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
	$last = $step == 3600 ? $last->setTime((int)$last->format('H'), 0) : $last->setTime(0, 0);
	$count = intdiv($length, $step);
	$buckets = [];
	for($i = $count - 1; $i >= 0; $i--)
	    $buckets[] = $last->modify('-' . ($i * $step) . ' seconds')->getTimestamp();
	$from = $buckets[0];
	$prevFrom = $from - $length;

	//the workflows the user may read
	$workflows = [];
	foreach($om->find('Workflow', [ 'aid' => $project->aid, 'project' => $project->_id ], [ 'projection' => [ 'nodes' => 0 ] ]) as $wf) {
	    if ($user->can('Workflow::read', [ 'object' => $wf ]))
		$workflows[(string)$wf->_id] = $wf;
	}
	$out = [ 'period' => $period, 'step' => $step, 'buckets' => array_map(fn($t) => $t * 1000, $buckets), 'workflowsVisible' => (bool)$workflows ];

	//open tasks: of these workflows, or (no workflow rights) the user's own
	$mine = \models\wf\WfTask::openFor($user, $project->aid, null);
	$here = array_values(array_filter($mine, fn($t) => (string)$t->project === (string)$project->_id));
	$out['tasksElsewhere'] = $here ? 0 : count($mine);
	$tasks = [];
	if ($workflows) {
	    foreach($om->find('WfTask', [ 'aid' => $project->aid, 'project' => $project->_id, 'state' => 'open', 'wf' => [ '$in' => array_map(fn($w) => $w->_id, array_values($workflows)) ] ]) as $t)
		$tasks[] = $t;
	} else {
	    $tasks = $here;
	}
	$overdueTasks = array_values(array_filter($tasks, fn($t) => (self::msOf($t->due_at) ?? PHP_INT_MAX) < $now * 1000));
	$out['tiles']['tasks'] = [ 'open' => count($tasks), 'overdue' => count($overdueTasks) ];
	if (!$workflows) {
	    if ($user->can('Workflow::create', [ 'object' => $om->create('Workflow', [ 'aid' => $project->aid, 'project' => $project->_id ]) ])) {
		$settings = $om->findOne('AssistantSettings', [ 'aid' => $project->aid ]);
		$ready = $settings && \util\ai\ChatLoop::isReady($settings);
		$out['start'] = [ 'assistant' => $ready ? 'ready' : ($user->can('Account::update') ? 'setup' : null) ];
	    }
	    $resp->sendJSON($out);
	}

	$wfIds = array_map(fn($w) => $w->_id, array_values($workflows));
	//not the runs of test cases (trigger test): they are not the workflow's work
	$base = [ 'aid' => $project->aid, 'project' => $project->_id, 'wf' => [ '$in' => $wfIds ], 'test_run' => null ];
	$fields = [ 'state' => 1, 'trigger' => 1, 'wf' => 1, 'start_at' => 1, 'end_at' => 1, 'wake_at' => 1 ];

	//this period
	$series = [ 'completed' => array_fill(0, $count, 0), 'error' => array_fill(0, $count, 0), 'cancelled' => array_fill(0, $count, 0) ];
	$triggers = [];
	$per = [];
	$durations = [];
	$states = [ 'end' => 0, 'error' => 0, 'cancel' => 0 ];
	$total = 0;
	$errorIds = [];
	//CLD: 2026-11-29T12:00:00+02:00: the period's runs (and the previous period's, the failing steps) read as arrays (aggregate), not as WfExecution models: a model costs
	//~1.5 ms to build (live, 30d: 2465 runs 3.7 s as models, 40 ms as arrays; 99 failed runs with their steps 1.6 s, 90 ms)
	foreach($om->aggregate('WfExecution', [ [ '$match' => $base + [ '_id' => [ '$gte' => self::idAt($from) ] ] ], [ '$limit' => self::OVERVIEW_MAX ], [ '$project' => $fields ] ]) as $e) {
	    $e = (object)($e + array_fill_keys(array_keys($fields), null));
	    $total++;
	    $wf = (string)$e->wf;
	    $at = $e->_id->getTimestamp();
	    //the sparkline bucket of the run: the last one starting at or before it
	    $b = null;
	    for($i = count($buckets) - 1; $i >= 0 && $b === null; $i--)
		if ($at >= $buckets[$i])
		    $b = $i;
	    $per[$wf] = $per[$wf] ?? [ 'runs' => 0, 'end' => 0, 'error' => 0, 'durations' => [], 'spark' => array_fill(0, $count, 0) ];
	    $per[$wf]['runs']++;
	    if ($b !== null)
		$per[$wf]['spark'][$b]++;
	    $triggers[(string)$e->trigger] = ($triggers[(string)$e->trigger] ?? 0) + 1;
	    if (isset($states[$e->state])) {
		$states[$e->state]++;
		$key = [ 'end' => 'completed', 'error' => 'error', 'cancel' => 'cancelled' ][$e->state];
		if ($b !== null)
		    $series[$key][$b]++;
	    }
	    if ($e->state === 'end' || $e->state === 'error')
		$per[$wf][$e->state]++;
	    if ($e->state === 'error')
		$errorIds[] = $e->_id;
	    $start = self::msOf($e->start_at);
	    $end = self::msOf($e->end_at);
	    if ($e->state === 'end' && $start !== null && $end !== null) {
		$durations[] = $end - $start;
		$per[$wf]['durations'][] = $end - $start;
	    }
	}
	$finished = $states['end'] + $states['error'];

	//the previous period, for the comparison
	$prev = [ 'total' => 0, 'end' => 0, 'error' => 0 ];
	foreach($om->aggregate('WfExecution', [ [ '$match' => $base + [ '_id' => [ '$gte' => self::idAt($prevFrom), '$lt' => self::idAt($from) ] ] ], [ '$limit' => self::OVERVIEW_MAX ],
	    [ '$group' => [ '_id' => '$state', 'n' => [ '$sum' => 1 ] ] ] ]) as $g) {
	    $prev['total'] += $g['n'];
	    if (isset($prev[$g['_id']]))
		$prev[$g['_id']] += $g['n'];
	}

	//now: running / sleeping (any start), and those waiting for a person (an open task)
	$running = $om->count('WfExecution', $base + [ 'state' => [ '$in' => [ 'run', 'sleep' ] ] ]);
	$waiting = count(array_unique(array_map(fn($t) => (string)$t->execution, $tasks)));

	$out['tiles'] += [
	    'executions' => [ 'value' => $total, 'previous' => $prev['total'] ],
	    'success' => [ 'rate' => $finished ? $states['end'] / $finished : null, 'previous' => ($prev['end'] + $prev['error']) ? $prev['end'] / ($prev['end'] + $prev['error']) : null,
		'errors' => $states['error'], 'cancelled' => $states['cancel'] ],
	    'duration' => [ 'p50' => self::percentile($durations, 0.5), 'p95' => self::percentile($durations, 0.95) ],
	    'running' => [ 'value' => $running, 'waiting' => $waiting ],
	];
	$out['series'] = $series;
	arsort($triggers);
	$out['triggers'] = array_map(fn($k, $v) => [ 'trigger' => $k, 'count' => $v ], array_keys($triggers), $triggers);

	//per workflow (every readable one, also without runs in the period), with its last run
	$out['workflows'] = [];
	foreach($workflows as $id => $wf) {
	    $p = $per[$id] ?? [ 'runs' => 0, 'end' => 0, 'error' => 0, 'durations' => [], 'spark' => array_fill(0, $count, 0) ];
	    $lastRun = $om->findOne('WfExecution', [ 'aid' => $project->aid, 'wf' => $wf->_id, 'test_run' => null ], [ 'sort' => [ '_id' => -1 ], 'projection' => [ 'state' => 1 ] ]);
	    $version = $wf->publishedVersion();
	    $out['workflows'][] = [
		'id' => $id,
		'name' => (string)$wf->name,
		'status' => $wf->status === \models\Workflow::PUBLISHED && $version ? 'v' . $version->number : 'draft',
		'runs' => $p['runs'],
		'success' => ($p['end'] + $p['error']) ? $p['end'] / ($p['end'] + $p['error']) : null,
		'p50' => self::percentile($p['durations'], 0.5),
		'p95' => self::percentile($p['durations'], 0.95),
		'last' => $lastRun ? [ 'at' => self::isoOf($lastRun->_id, $tz), 'state' => (string)$lastRun->state ] : null,
		'spark' => $p['spark'],
	    ];
	}

	//failing steps: the failed steps of the failed runs
	$failing = [];
	//only the failed steps' wfid and title come back (the steps are a list, or a map in older runs)
	$steps = [ '$cond' => [ [ '$isArray' => '$nodes' ], '$nodes', [ '$map' => [ 'input' => [ '$objectToArray' => '$nodes' ], 'in' => '$$this.v' ] ] ] ];
	foreach($errorIds ? $om->aggregate('WfExecution', [ [ '$match' => [ '_id' => [ '$in' => $errorIds ] ] ], [ '$sort' => [ '_id' => -1 ] ],
	    [ '$project' => [ 'wf' => 1, 'error' => 1, 'nodes' => [ '$map' => [ 'input' => [ '$filter' => [ 'input' => $steps, 'cond' => [ '$eq' => [ '$$this.state', 'fail' ] ] ] ],
		'in' => [ 'wfid' => '$$this.wfid', 'title' => '$$this.title' ] ] ] ] ] ]) : [] as $e) {
	    $e = (object)($e + [ 'wf' => null, 'error' => null, 'nodes' => null ]);
	    foreach((array)$e->nodes as $n) {
		$key = (string)$e->wf . '/' . ($n['wfid'] ?? '');
		$failing[$key] = $failing[$key] ?? [ 'wf' => (string)$e->wf, 'workflow' => (string)($workflows[(string)$e->wf]->name ?? ''), 'step' => (string)($n['title'] ?? $n['wfid'] ?? ''),
		    'count' => 0, 'error' => mb_substr(is_string($e->error) ? $e->error : '', 0, 300), 'at' => self::isoOf($e->_id, $tz) ];
		$failing[$key]['count']++;
	    }
	}
	usort($failing, fn($a, $b) => $b['count'] <=> $a['count']);
	$out['failing'] = array_slice(array_values($failing), 0, 10);

	//stuck: running for long, sleeping past their wake-up, overdue tasks
	$stuck = [];
	foreach($om->find('WfExecution', $base + [ '$or' => [
	    [ 'state' => 'run', 'start_at' => [ '$lt' => new \MongoDB\BSON\UTCDateTime(($now - self::OVERVIEW_LONG_RUN) * 1000) ] ],
	    [ 'state' => 'sleep', 'wake_at' => [ '$lt' => new \MongoDB\BSON\UTCDateTime($now * 1000) ] ],
	] ], [ 'projection' => $fields, 'sort' => [ '_id' => 1 ], 'limit' => 10 ]) as $e)
	    //id and canKill: a long run gets the Kill button (WorkflowController::execution_kill; Workflow::update)
	    $stuck[] = [ 'kind' => $e->state === 'run' ? 'running' : 'late', 'id' => (string)$e->_id, 'wf' => (string)$e->wf, 'workflow' => (string)($workflows[(string)$e->wf]->name ?? ''),
		'since' => $e->state === 'run' ? self::isoOf($e->start_at, $tz) : self::isoOf($e->wake_at, $tz),
		'canKill' => $e->state === 'run' && isset($workflows[(string)$e->wf]) && $user->can('Workflow::update', [ 'object' => $workflows[(string)$e->wf] ]) ];
	foreach(array_slice($overdueTasks, 0, 10) as $t)
	    $stuck[] = [ 'kind' => 'task', 'wf' => (string)$t->wf, 'workflow' => (string)($workflows[(string)$t->wf]->name ?? ''), 'title' => (string)$t->title,
		'since' => self::isoOf($t->due_at, $tz), 'task' => (string)$t->_id ];
	$out['stuck'] = $stuck;

	//recent executions
	$out['recent'] = [];
	foreach($om->find('WfExecution', $base, [ 'projection' => $fields, 'sort' => [ '_id' => -1 ], 'limit' => 10 ]) as $e) {
	    $start = self::msOf($e->start_at);
	    $end = self::msOf($e->end_at);
	    $out['recent'][] = [ 'id' => (string)$e->_id, 'wf' => (string)$e->wf, 'workflow' => (string)($workflows[(string)$e->wf]->name ?? ''), 'trigger' => (string)$e->trigger,
		'state' => (string)$e->state, 'duration' => $start !== null && $end !== null ? $end - $start : null, 'at' => self::isoOf($e->_id, $tz) ];
	}

	$resp->sendJSON($out);
    }

    //the smallest ObjectId of time $t (a Unix time): the executions from $t on
    private static function idAt($t) {
	return new \MongoDB\BSON\ObjectId(sprintf('%08x', $t) . '0000000000000000');
    }

    //a UTCDateTime as milliseconds; null otherwise
    private static function msOf($d) {
	return $d instanceof \MongoDB\BSON\UTCDateTime ? (int)(string)$d : null;
    }

    //a date ($d: a UTCDateTime, or an ObjectId's time) as ISO 8601 in time zone $tz; null otherwise
    private static function isoOf($d, $tz) {
	return $d instanceof \MongoDB\BSON\UTCDateTime ? $d->toDateTime()->setTimezone($tz)->format('c') : ($d instanceof \MongoDB\BSON\ObjectId ? date('c', $d->getTimestamp()) : null);
    }

    //the $p percentile (0..1) of $values (nearest rank); null when there are none
    private static function percentile(array $values, $p) {
	if (!$values)
	    return null;
	sort($values);
	return $values[(int)min(count($values) - 1, floor($p * (count($values) - 1) + 0.5))];
    }

    public function switch_project($req, $resp) {
	if (\V::app()->user->isGuest)
	    \V::app()->response->redirect(\V::app()->user->getLoginUrl());

	$oid = $this->getOidOrError();
	$project = \V::app()->om->findOne('Project', [ '_id' => $oid ]);
	if (empty($project))
	    \V::app()->error(404, \V::t('Not found'));

	if (!\V::app()->user->can('Project::read', [ 'object' => $project ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	\V::app()->user->crtProject = $project->_id;
	//the next session starts on this project (Boot)
	//CLD: 2027-01-02T17:00:00+02:00: not while a super-admin views the account (session `impersonator`): only this session switches, the user's own choice stays
	if (empty($_SESSION['impersonator']))
	    \V::app()->var('rt.user')->rememberPrefs([ 'last_project' => $project->_id ]);

	$resp->redirect('/site/index');
    }

    //the signed-in user's preferences kept (User prefs: any of its keys, e.g. sidebar_width, sidebar_collapsed 0 / 1 by app.sidebar,
    //hide_advanced_steps 0 / 1 by the designer's step picker); a key it does not have, or a value its field refuses: 400, with the errors
    public function prefs($req, $resp) {
	if (\V::app()->user->isGuest)
	    \V::app()->error(401, \V::t('Unauthorized'));
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));

	$errors = \V::app()->var('rt.user')->rememberPrefs(is_array($req->data) ? $req->data : []);
	if ($errors)
	    $resp->sendJSON([ 'ok' => false, 'errors' => $errors ], true, 400);
	$resp->sendJSON([ 'ok' => true ]);
    }

    public function render_aside($req, $resp) {
	if (\V::app()->user->isGuest)
	    return;

	$this->layout = false;
	$this->render('/layouts/main_aside');
    }

    //CLD: 2026-11-28T10:00:00Z: a new ticket for the page's live events (app.live: the last one expired, or the daemon was away): for its project (?project=) when
    //the user still reads it, else the current one -> { ok, ticket }; 401 signed out
    public function live_ticket($req, $resp) {
	//CLD: 2026-11-28T18:00:00+02:00: to the sign-in page (an ajax request: 401 with X-Login, app.session says the session has ended: sys\http\Response::redirect)
	if (\V::app()->user->isGuest)
	    $resp->redirect(\V::app()->user->getLoginUrl());
	$account = \V::app()->var('rt.account');
	$id = (string)($req->query['project'] ?? '');
	$project = \util\Validator::rule('oid', $id) ? \V::app()->om->findOne('Project', [ '_id' => $id, 'aid' => $account->_id ?? null ]) : null;
	if (!$project || !\V::app()->user->can('Project::read', [ 'object' => $project ]))
	    $project = \V::app()->om->findOne('Project', [ '_id' => \V::app()->user->crtProject, 'aid' => $account->_id ?? null ]);
	$resp->sendJSON([ 'ok' => true, 'ticket' => \util\Daemon::pushToken([ 'aid' => $account->_id ?? null, 'project' => $project->_id ?? null, 'user' => \V::app()->user->_id ]) ]);
    }

}