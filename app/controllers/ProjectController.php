<?php

namespace controllers;

class ProjectController extends \sys\SignedInController {

    public function create($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	if (!\V::app()->user->can('Project::create'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	$n = \V::app()->om->count('Project');

	$role = \V::app()->om->findOne('Role', [ 'iname' => 'owner' ]);

	$project = \V::app()->om->create('Project', [
	    'aid' => $this->account->_id,
	    'name' => 'My project ' . ++$n,
	    'owner' => \V::app()->user->_id,
	    'members' => [
		(string)\V::app()->user->_id => [ 'role' => $role->_id ],
	    ]
	]);
	if (!$project->validates())
	    \V::app()->error(400, 'Error creating project:' . print_r($project->errors(), true));

	$project->save();

	$this->addToast('success', \V::t('OK'), \V::t('Project created!'));
	$this->addEvent('sidebar::refresh');

	$this->redirect(\V::app()->createUrl('/project/settings', [ 'id' => $project->_id ]));
    }

    public function settings($req, $resp) {
	//validate the id and restrict the lookup to the current account
	$id = $this->getOidParam('id', (string)\V::app()->user->crtProject);
	$project = empty($id) ? null : \V::app()->om->findOne('Project', [ '_id' => $id ]);
	if (empty($project))
	    \V::app()->error(404, \V::t('Not found'));

	if (!\V::app()->user->can('Project::update', [ 'object' => $project ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	if ($req->is('post')) {
	    $project->assign($req->data, true);
	    if ($project->validates()) {
		$project->save();
		$this->addToast('success', \V::t('OK'), \V::t('Project saved!'));
		$this->addEvent('sidebar::refresh');
	    } else {
		$this->addToast('error', \V::t('ERROR'), \V::t('Error saving project'));
	    }
	}
	$this->render('settings', compact('project'));
    }



    //CLD: 2026-11-21T09:00:00+02:00: delete a project (POST ?id, `confirm`: its name; Project::delete: account Owners, and members with the project's Owner role through
    //Project::checkAccess). Not a personal project; only an empty one (no workflows, credentials, data tables, knowledge bases, files: what is tied to a workflow goes with it).
    //Its MCP tokens and pending invitations are removed, what other projects share with it ends (removeShare: recorded); the delete itself is audited (model:after-delete). Members whose current project it was get their
    //personal project at their next page (sys\Boot: a current project that is gone is chosen again)
    public function delete($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$project = \V::app()->om->findOne('Project', [ '_id' => $this->getOidOrError() ]);
	if (empty($project))
	    \V::app()->error(404, \V::t('Not found'));
	if (!\V::app()->user->can('Project::delete', [ 'object' => $project ]))
	    \V::app()->error(403, \V::t('Unauthorized'));
	if ($project->personal)
	    $this->backTo($project, 'general', \V::t('Not deleted'), \V::t('A personal project cannot be deleted'));
	if (trim((string)($req->data['confirm'] ?? '')) !== (string)$project->name)
	    $this->backTo($project, 'general', \V::t('Not deleted'), \V::t('Type the project\'s name exactly to confirm'));

	$om = \V::app()->om;
	$inProject = [ 'aid' => $project->aid, 'project' => $project->_id ];
	$left = [];
	$labels = [
	    'Workflow' => fn($n) => \V::tn('{:n} workflow', '{:n} workflows', $n),
	    'Credential' => fn($n) => \V::tn('{:n} credential', '{:n} credentials', $n),
	    'DataTableDef' => fn($n) => \V::tn('{:n} data table', '{:n} data tables', $n),
	    'KnowledgeBase' => fn($n) => \V::tn('{:n} knowledge base', '{:n} knowledge bases', $n),
	    'File' => fn($n) => \V::tn('{:n} file', '{:n} files', $n),
	];
	foreach($labels as $object => $label)
	    if (($n = $om->count($object, $inProject)) > 0)
		$left[] = $label($n);
	if ($left)
	    $this->backTo($project, 'general', \V::t('Not deleted'), \V::t('Only an empty project can be deleted; it still has {:left}', [ 'left' => implode(', ', $left) ]));

	foreach([ 'Workflow', 'Credential', 'DataTableDef' ] as $object)
	    foreach($om->find($object, [ 'aid' => $project->aid, 'shares.project' => $project->_id ]) as $o)
		$o->removeShare($project);
	$om->deleteMany('McpToken', $inProject);
	$om->deleteMany('ApiToken', $inProject);
	$om->deleteMany('ProjectInvite', $inProject);
	$name = (string)$project->name;
	if (!$project->delete())
	    $this->backTo($project, 'general', \V::t('Not deleted'), \V::t('The project could not be deleted'));
	$this->addToast('success', \V::t('Deleted'), \V::t('Project `{:name}` deleted', [ 'name' => $name ]));
	$this->addEvent('sidebar::refresh');
	$this->redirect('/site/index');
    }

    //Export / import (settings tab `transfer`, util\Transfer; Project::transfer): moves workflows, credentials and data tables to another server.
    //export (POST): the chosen items (each also needs its read permission; `used`: + the credentials / tables the chosen workflows use), the tables in `rows` with their rows;
    //a passphrase seals the file and puts the credentials' secrets in it. Sent as a download (the form is not pjax)
    public function export($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$project = $this->transferProject();
	$data = is_array($req->data) ? $req->data : [];

	$passphrase = (string)($data['passphrase'] ?? '');
	if ($passphrase !== '' && $passphrase !== (string)($data['passphrase2'] ?? ''))
	    $this->backTo($project, 'transfer', \V::t('Not exported'), \V::t('The passphrases do not match'));
	if ($passphrase !== '' && mb_strlen($passphrase) < 8)
	    $this->backTo($project, 'transfer', \V::t('Not exported'), \V::t('The passphrase needs at least 8 characters'));

	$om = \V::app()->om;
	$workflows = $this->readableOf($project, $data, 'Workflow', 'workflows', 'Workflow::read');
	$credentials = $this->readableOf($project, $data, 'Credential', 'credentials', 'Credential::read');
	$tables = $this->readableOf($project, $data, 'DataTableDef', 'datatables', 'DataTable::readData');
	if (!empty($data['used'])) {
	    [ $usedCredentials, $usedTables ] = \util\Transfer::usedBy($project, array_values($workflows));
	    foreach($usedCredentials as $c) {
		if (self::canRead($c, 'Credential::read'))
		    $credentials[(string)$c->_id] = $c;
	    }
	    foreach($usedTables as $t) {
		if (self::canRead($t, 'DataTable::readData'))
		    $tables[(string)$t->_id] = $t;
	    }
	}
	if (!$workflows && !$credentials && !$tables)
	    $this->backTo($project, 'transfer', \V::t('Not exported'), \V::t('Choose what to export'));
	$rows = array_values(array_intersect(array_map('strval', (array)($data['rows'] ?? [])), array_keys($tables)));

	$text = \util\Transfer::export($project, array_values($workflows), array_values($credentials), array_values($tables), $rows, $passphrase);
	\models\AuditLog::record('project.export', $project, \util\Format::plural(count($workflows), 'workflow') . ', ' . \util\Format::plural(count($credentials), 'credential')
	    . ', ' . \util\Format::plural(count($tables), 'data table') . ($rows ? ' (' . count($rows) . ' with rows)' : '') . ($passphrase !== '' ? '; with the secrets, sealed by a passphrase' : '; without secrets'));

	$slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$project->name)), '-') ?: 'project';
	$resp->addHeader('Content-Type', 'application/json');
	$resp->addHeader('Content-Disposition', "attachment; filename=\"qflows-{$slug}-" . date('Ymd-His') . '.json"');
	$resp->addHeader('Cache-Control', 'no-store');
	$resp->addHeader('X-Content-Type-Options', 'nosniff');
	$resp->write($text, true);
	\V::app()->end();
    }

    //whether the user has permission $perm on object $o
    private static function canRead($o, $perm) {
	return \V::app()->user->can($perm, [ 'object' => $o ]);
    }

    //the objects $objectName of project $project whose ids are in $data[$key] and the user may $perm: [ id => object ]
    private function readableOf($project, $data, $objectName, $key, $perm) {
	$om = \V::app()->om;
	$ids = array_values(array_filter(array_map('strval', (array)($data[$key] ?? [])), fn($id) => \util\Validator::rule('oid', $id)));
	$list = [];
	if ($ids) {
	    foreach($om->find($objectName, [ '_id' => [ '$in' => array_map(fn($id) => $om->to_oid($id), $ids) ], 'aid' => $project->aid, 'project' => $project->_id ]) as $o) {
		if (self::canRead($o, $perm))
		    $list[(string)$o->_id] = $o;
	    }
	}
	return $list;
    }

    //import: upload (POST `file`, `passphrase` when sealed) -> the preview (views/project/import_preview.php: each item with what to do) -> apply (POST `step=apply`, `token`,
    //`do[<list>][<index>]`) -> the result (views/project/import_done.php). The opened file waits in tmp/transfer/<token> (encrypted with this server's key: it may hold
    //secrets) until imported; files older than a day are removed. Each action also needs its permission (create / update of its type)
    public function import($req, $resp) {
	$project = $this->transferProject();
	if (!$req->is('post'))
	    $this->backTo($project, 'transfer');

	$dir = BASE . '/tmp/transfer';
	if (!is_dir($dir))
	    mkdir($dir, 0700, true);
	foreach(glob($dir . '/*') ?: [] as $old) {
	    if (filemtime($old) < time() - 86400)
		@unlink($old);
	}

	$data = is_array($req->data) ? $req->data : [];
	$step = (string)($data['step'] ?? '');
	$owner = [ 'aid' => (string)$project->aid, 'user' => (string)\V::app()->user->_id, 'project' => (string)$project->_id ];

	if ($step === '') {
	    $file = $req->files['file'] ?? null;
	    if (empty($file) || ($file['error'] ?? 1) == UPLOAD_ERR_NO_FILE)
		$this->backTo($project, 'transfer', \V::t('Not imported'), \V::t('Choose an export file'));
	    if ($file['error'] > 0)
		$this->backTo($project, 'transfer', \V::t('Not imported'), \V::t('The file could not be uploaded'));
	    if ($file['size'] > \util\Transfer::MAX_BYTES)
		$this->backTo($project, 'transfer', \V::t('Not imported'), \V::t('The file is larger than {:size}', [ 'size' => \util\Format::bytes(\util\Transfer::MAX_BYTES) ]));
	    try {
		$bundle = \util\Transfer::open((string)file_get_contents($file['tmp_name']), (string)($data['passphrase'] ?? ''));
	    } catch (\RuntimeException $e) {
		$this->backTo($project, 'transfer', \V::t('Not imported'), $e->getMessage());
	    }
	    $token = bin2hex(random_bytes(16));
	    $meta = $owner + [ 'name' => (string)$file['name'] ];
	    file_put_contents("{$dir}/{$token}", \V::app()->security->encrypt(\util\JSON::encode($meta + [ 'bundle' => $bundle ])));
	    chmod("{$dir}/{$token}", 0600);
	} else {
	    $token = (string)($data['token'] ?? '');
	    $saved = \util\Validator::rule('hex', $token, 'any', [ 'length' => 32 ]) && is_file("{$dir}/{$token}") ? json_decode((string)\V::app()->security->decrypt((string)file_get_contents("{$dir}/{$token}")), true) : null;
	    if (!is_array($saved) || array_intersect_key($saved, $owner) !== $owner)
		$this->backTo($project, 'transfer', \V::t('Not imported'), \V::t('The uploaded file is no longer available: upload it again'));
	    $bundle = $saved['bundle'];
	    $meta = array_diff_key($saved, [ 'bundle' => 1 ]);
	}

	$can = $this->transferCan($project);
	if ($step === 'apply') {
	    //in the project imported to: the steps' choices (its tables, its credentials) are the current project's
	    $current = \V::app()->user->crtProject;
	    \V::app()->user->crtProject = (string)$project->_id;
	    try {
		$result = \util\Transfer::apply($bundle, $project, is_array($data['do'] ?? null) ? $data['do'] : [], $can);
	    } finally {
		\V::app()->user->crtProject = $current;
	    }
	    @unlink("{$dir}/{$token}");
	    \models\AuditLog::record('project.import', $project, 'from ' . $meta['name'] . ': ' . (count($result['done']) ? implode('; ', $result['done']) : 'nothing imported')
		. ($result['warnings'] ? ' (' . \util\Format::plural(count($result['warnings']), 'warning') . ')' : ''));
	    $this->addEvent('sidebar::refresh');
	    $this->render('import_done', compact('project', 'result', 'meta'));
	    return;
	}

	$plan = \util\Transfer::plan($bundle, $project, $can);
	$this->render('import_preview', compact('project', 'bundle', 'plan', 'token', 'meta'));
    }

    //the project of ?id (default: the current one) of this account, with Project::transfer
    private function transferProject() {
	$id = $this->getOidParam('id', (string)\V::app()->user->crtProject);
	$project = empty($id) ? null : \V::app()->om->findOne('Project', [ '_id' => $id ]);
	if (empty($project))
	    \V::app()->error(404, \V::t('Not found'));
	if (!\V::app()->user->can('Project::transfer', [ 'object' => $project ]))
	    \V::app()->error(403, \V::t('Unauthorized'));
	return $project;
    }

    //util\Transfer's $can: an import action needs the create permission of its type in the project (new items, copies), update on the existing item (replace / update)
    private function transferCan($project) {
	$objects = [ 'workflows' => [ 'Workflow', 'Workflow' ], 'credentials' => [ 'Credential', 'Credential' ], 'datatables' => [ 'DataTableDef', 'DataTable' ] ];
	return function($list, $action, $existing) use ($project, $objects) {
	    [ $objectName, $perm ] = $objects[$list];
	    if (in_array($action, [ 'create', 'copy' ], true))
		return \V::app()->user->can($perm . '::create', [ 'object' => \V::app()->om->create($objectName, [ 'aid' => $project->aid, 'project' => $project->_id ]) ]);
	    if ($action === 'update_rows' && !\V::app()->user->can('DataTable::writeData', [ 'object' => $existing ]))
		return false;
	    return $existing !== null && \V::app()->user->can($perm . '::update', [ 'object' => $existing ]);
	};
    }

    //the members of a project (user's choice: managed by who has Project::update): add one (a user of the account, with a role), change a member's role,
    //remove one. POST only, back to the Members tab. A personal project has one member; a change cannot take away the last member with the owner role. Each change is
    //saved through the model (members is not a form field) and written to the audit log
    //CLD: 2026-11-20T15:00:00+02:00: add people (POST user, role): `user` is a user of the account (its id, or its email address), added now and told by email; another
    //email address gets an invitation (models\user\ProjectInvite: a link, valid 7 days, that makes the user and joins the project) - that needs User::create too, since
    //it adds a user to the account
    public function member_add($req, $resp) {
	$project = $this->memberProject();
	$value = trim((string)($req->data['user'] ?? ''));
	$roleId = (string)($req->data['role'] ?? '');
	$role = \util\Validator::rule('oid', $roleId) ? \V::app()->om->findOne('Role', [ '_id' => $roleId ]) : null;
	$email = strtolower($value);
	$user = \util\Validator::rule('oid', $value) ? \V::app()->om->findOne('User', [ '_id' => $value ])
	    : (\util\Validator::rule('email', $email) ? \V::app()->om->findOne('User', [ 'email' => $email ]) : null);
	if (!$role || (!$user && !\util\Validator::rule('email', $email)))
	    $this->backTo($project, 'members', \V::t('Not added'), \V::t('Choose a user or enter an email address, and a role'));

	$inviter = \V::app()->om->findById('User', \V::app()->user->_id);
	$vars = [ 'inviter' => (string)$inviter, 'project' => (string)$project->name, 'account' => (string)$this->account->name ?: (string)$this->account->hostname ];
	//absolute url from V::createAbsoluteUrl (app.env BASE_URL, always https://)

	if ($user) {
	    $members = (array)$project->members;
	    if (isset($members[(string)$user->_id]))
		$this->addToast('warning', \V::t('Not added'), \V::t('{:user} is a member already', [ 'user' => (string)$user ]));
	    else {
		$members[(string)$user->_id] = [ 'role' => $role->_id ];
		$saved = $this->saveMembers($project, $members, 'project.member.add', (string)$user . ' added as ' . (string)$role);
		//CLD: 2026-12-21T12:00:00+02:00: the email in the user's language (User::language)
		if ($saved && $user->state === 'active' && $user->email)
		    \util\EmailSend::system('project_added', (string)$user->email, $vars + [ 'link' => \V::app()->createAbsoluteUrl('/site/index') ], $user->language($this->account));
		//CLD: 2026-11-28T10:00:00Z: a toast on the pages they have open (util\Toasts)
		if ($saved)
		    \util\Toasts::addedTo($project, $user);
	    }
	    $this->backTo($project, 'members');
	}

	if (!\V::app()->user->can('User::create'))
	    $this->backTo($project, 'members', \V::t('Not invited'), \V::t('{:email} is not a user of the account: only who may add users can invite new people', [ 'email' => $email ]));
	[ , $token ] = \models\user\ProjectInvite::start($project, $email, $role->_id, $inviter);
	$link = \V::app()->createAbsoluteUrl('/site/invite', [ 't' => $token ]);
	\models\AuditLog::record('project.member.invite', $project, $email . ' invited as ' . (string)$role);
	//CLD: 2026-12-13T12:00:00+02:00: the installation sends no email: the link shown once, for the inviter to give
	if (\util\EmailSend::installationServer() === null)
	    return $this->render('invite_link', [ 'project' => $project, 'email' => $email, 'link' => $link ]);
	//CLD: 2026-12-21T12:00:00+02:00: in the account's language (the invited is no user yet)
	\util\EmailSend::system('project_invite', $email, $vars + [ 'link' => $link, 'days' => intdiv(\data\Constants::INVITE_VALID, 86400) ], (string)$this->account->language);
	$this->addToast('success', \V::t('OK'), \V::t('Invitation sent to {:email}', [ 'email' => $email ]));
	$this->backTo($project, 'members');
    }

    public function member_role($req, $resp) {
	$project = $this->memberProject();
	$uid = (string)($req->query['user'] ?? '');
	$roleId = (string)($req->data['role'] ?? '');
	$role = \util\Validator::rule('oid', $roleId) ? \V::app()->om->findOne('Role', [ '_id' => $roleId ]) : null;
	$members = (array)$project->members;
	if (!isset($members[$uid]) || !$role)
	    $this->addToast('error', \V::t('Not changed'), \V::t('Unknown member or role'));
	else {
	    $members[$uid] = [ 'role' => $role->_id ];
	    $user = \V::app()->om->findById('User', $uid);
	    $this->saveMembers($project, $members, 'project.member.role', ($user ? (string)$user : $uid) . ' is ' . (string)$role);
	}
	$this->redirect('/project/settings', [ 'id' => (string)$project->_id, '__tab' => 'members' ]);
    }

    public function member_remove($req, $resp) {
	$project = $this->memberProject();
	$uid = (string)($req->query['user'] ?? '');
	$members = (array)$project->members;
	if (!isset($members[$uid]))
	    $this->addToast('error', \V::t('Not removed'), \V::t('Unknown member'));
	else {
	    unset($members[$uid]);
	    $user = \V::app()->om->findById('User', $uid);
	    $this->saveMembers($project, $members, 'project.member.remove', ($user ? (string)$user : $uid) . ' removed');
	}
	$this->redirect('/project/settings', [ 'id' => (string)$project->_id, '__tab' => 'members' ]);
    }

    //back to tab $tab of project $project's settings; with $title: an error toast first
    private function backTo($project, $tab, $title = null, $message = null) {
	if ($title !== null)
	    $this->addToast('error', $title, $message);
	$this->redirect('/project/settings', [ 'id' => (string)$project->_id, '__tab' => $tab ]);
    }

    //a pending invitation (?invite): sent again (a new link, the old one stops working; shown when the installation sends no email) or cancelled
    public function member_invite_resend($req, $resp) {
	$project = $this->memberProject();
	$invite = $this->memberInvite($project);
	if ($invite) {
	    $inviter = \V::app()->om->findById('User', \V::app()->user->_id);
	    [ , $token ] = \models\user\ProjectInvite::start($project, (string)$invite->email, $invite->role, $inviter);
	    //absolute url from V::createAbsoluteUrl (app.env BASE_URL, always https://)
	    $link = \V::app()->createAbsoluteUrl('/site/invite', [ 't' => $token ]);
	    //CLD: 2026-12-13T12:00:00+02:00: the installation sends no email: the new link shown once, for the inviter to give
	    if (\util\EmailSend::installationServer() === null)
		return $this->render('invite_link', [ 'project' => $project, 'email' => (string)$invite->email, 'link' => $link ]);
	    \util\EmailSend::system('project_invite', (string)$invite->email, [ 'inviter' => (string)$inviter, 'project' => (string)$project->name,
		'account' => (string)$this->account->name ?: (string)$this->account->hostname, 'link' => $link, 'days' => intdiv(\data\Constants::INVITE_VALID, 86400) ],
		(string)$this->account->language);
	    $this->addToast('success', \V::t('OK'), \V::t('Invitation sent again to {:email}', [ 'email' => $invite->email ]));
	}
	$this->redirect('/project/settings', [ 'id' => (string)$project->_id, '__tab' => 'members' ]);
    }

    public function member_invite_cancel($req, $resp) {
	$project = $this->memberProject();
	$invite = $this->memberInvite($project);
	if ($invite) {
	    $invite->delete();
	    \models\AuditLog::record('project.member.uninvite', $project, 'invitation of ' . $invite->email . ' cancelled');
	    $this->addToast('success', \V::t('OK'), \V::t('Invitation of {:email} cancelled', [ 'email' => $invite->email ]));
	}
	$this->redirect('/project/settings', [ 'id' => (string)$project->_id, '__tab' => 'members' ]);
    }

    //the pending invitation ?invite of project $project, or null (told)
    private function memberInvite($project) {
	$id = (string)(\V::app()->request->query['invite'] ?? '');
	$invite = \util\Validator::rule('oid', $id) ? \V::app()->om->findOne('ProjectInvite', [ '_id' => $id, 'project' => $project->_id, 'aid' => $project->aid ]) : null;
	if (!$invite)
	    $this->addToast('error', \V::t('Not found'), \V::t('The invitation was used or cancelled meanwhile'));
	return $invite;
    }

    //the project of ?id (this account), POST, Project::update, not personal
    private function memberProject() {
	if (!\V::app()->request->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$id = $this->getOidOrError();
	$project = \V::app()->om->findOne('Project', [ '_id' => $id ]);
	if (empty($project))
	    \V::app()->error(404, \V::t('Not found'));
	if (!\V::app()->user->can('Project::update', [ 'object' => $project ]))
	    \V::app()->error(403, \V::t('Unauthorized'));
	if ($project->personal)
	    \V::app()->error(400, \V::t('A personal project has no other members'));
	return $project;
    }

    //saves the members (a change does not take away the last member with the owner role) and records the change
    //returns whether saved (member_add emails only then)
    private function saveMembers($project, array $members, $action, $details) {
	$owner = \V::app()->om->findOne('Role', [ 'aid' => $project->aid, 'iname' => 'owner' ]);
	if (self::ownersIn((array)$project->members, $owner) > 0 && self::ownersIn($members, $owner) == 0) {
	    $this->addToast('error', \V::t('Not saved'), \V::t('A project needs at least one member with the Owner role'));
	    return false;
	}
	$project->members = $members;
	if (!$project->validates() || !$project->save()) {
	    $this->addToast('error', \V::t('Not saved'), \V::t('The project could not be saved'));
	    return false;
	}
	\models\AuditLog::record($action, $project, $details);
	$this->addToast('success', \V::t('OK'), $details);
	$this->addEvent('sidebar::refresh');
	return true;
    }

    //how many of the members $list have role $owner (the account's Owner role; none: 0)
    private static function ownersIn(array $list, $owner) {
	return count(array_filter($list, fn($m) => $owner && (string)($m['role'] ?? '') === (string)$owner->_id));
    }
}