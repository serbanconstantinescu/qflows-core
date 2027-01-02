<?php

namespace controllers;

class RoleController extends \sys\SignedInController {

    use DataTrait;

    public function list($req, $resp) {
	if (!\V::app()->user->can('Role::list'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	if (!empty($req->query['data'])) {
	    $response = $this->__data('Role');
	    $resp->sendJSON($response);
	}

	$this->render('list');
    }


    //a new custom role (POST; Role::create): "New role N", every permission off; its page follows (name and permissions)
    public function create($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	//CLD: 2027-01-02T13:00:00+02:00: Owners only (Account::manage): who could make or edit a role could give themselves any permission
	if (!\V::app()->user->can('Role::create') || !\V::app()->user->can('Account::manage'))
	    \V::app()->error(403, \V::t('Unauthorized'));
	$permissions = [];
	foreach(\data\SysPermissions::get() as $objectName => $perms) {
	    foreach($perms as $p) {
		if (empty($p['alias-of']))
		    $permissions[$p['name']] = [ 'enabled' => false ];
	    }
	}
	$role = \V::app()->om->create('Role', [ 'aid' => $this->account->_id, 'name' => 'New role ' . (\V::app()->om->count('Role') + 1),
	    'permissions' => $permissions, 'override' => [] ]);
	if (!$role->validates() || !$role->save())
	    \V::app()->error(400, \V::t('The role could not be created'));
	$this->addToast('success', \V::t('OK'), \V::t('Role created: set its name and permissions'));
	$this->redirect('/role/update/' . (string)$role->_id);
    }

    public function update($req, $resp) {
	$oid = $this->getOidOrError();
	$role = \V::app()->om->findOne('Role', [ '_id' => $oid ]);
	if (empty($role))
	    \V::app()->error(404, \V::t('Not found'));

	if (!\V::app()->user->can('Role::read', [ 'object' => $role ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	//CLD: 2027-01-02T13:00:00+02:00: Owners only (Account::manage), as create
	$canUpdate = \V::app()->user->can('Role::update', [ 'object' => $role ]) && \V::app()->user->can('Account::manage');
	if ($req->is('post') && !$canUpdate)
	    \V::app()->error(403, \V::t('Unauthorized'));

	//apply overrides
	foreach($role->override as $permName => $ovrData)
	    $role->permissions[$permName] = $ovrData;

	if ($req->is('post')) {
	    //process POST data
	    $permissions = $req->getDataParam('permissions', []);
	    if (empty($permissions) || !is_array($permissions))
		\V::app()->error(400, \V::t('Malformed request'));

	    //get all permissions and set to false in `permissions`
	    foreach(\data\SysPermissions::get() as $objectName => $perms) {
		foreach(array_column($perms, 'name') as $permName)
		    $role->permissions[$permName] = [ 'enabled' => false ];
	    }

	    //assign
	    foreach($permissions as $permName => $permData) {
		if (!array_key_exists($permName, $role->permissions))
		    continue;
		$role->permissions[$permName] = [ 'enabled' => (bool)$permData['enabled'], 'scope' => $permData['scope'] ?? 'own' ];
	    }

	    //apply override
	    foreach($role->override as $permName => $permData)
		$role->permissions[$permName] = $permData;

	    //a custom role (no internal name) can be renamed; the system roles (owner, member, participant) keep theirs
	    if (empty($role->iname) && trim((string)$req->getDataParam('name', '')) !== '')
		$role->name = mb_substr(trim((string)$req->getDataParam('name', '')), 0, 100);

	    if ($role->validates()) {
		$role->save();
		$this->addToast('success', \V::t('OK'), \V::t('Role saved!'));
	    } else {
		$this->addToast('error', \V::t('ERROR'), \V::t('Error on save!'));
	    }
	}

	$this->render('update', compact('role', 'canUpdate'));
    }
}