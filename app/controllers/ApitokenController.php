<?php

/*
    CLD: 2026-12-26T23:30:00+02:00: the access tokens of the project's REST API (models\api\ApiToken; the API: ApiController, /api/v1), as TokenController's of the MCP server.
    list (the page; with ?data=1 the grid's data), create (a name, scopes, the last day; the token is shown once, then only its first characters), delete (= revoke).
    A token acts as the user who made it
*/

namespace controllers;

class ApitokenController extends \sys\SignedInController {

    use \controllers\DataTrait;

    public $project = null;

    protected function _init() {
	parent::_init();

	$this->project = $this->currentProjectOrError();
	//the tokens only of a project whose REST API is on (Account::apiEnabled)
	if (!$this->account->apiEnabled($this->project->_id))
	    \V::app()->error(403, \V::t('The REST API of this project is off: the account\'s owners turn it on in Account settings, REST API'));
    }

    public function list($req, $resp) {
	if (!\V::app()->user->can('ApiToken::list'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	if (!empty($req->query['data']))
	    $resp->sendJSON($this->__data('ApiToken', [ 'project' => $this->project->_id ]));

	$this->render('list', [ 'project' => $this->project ]);
    }

    public function create($req, $resp) {
	if (!\V::app()->user->can('ApiToken::create'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	//unsaved until it is valid
	$token = \V::app()->om->create('ApiToken', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'expires_at' => date('Y-m-d', strtotime(\models\api\ApiToken::DEFAULT_VALID)) ]);

	if ($req->is('post')) {
	    $token->assign($req->data, true);
	    $secret = $token->generate();
	    $token->user = \V::app()->user->_id;
	    if ($token->validates()) {
		$token->save();
		$this->addEvent('object::created', [ 'object' => 'ApiToken', 'oid' => (string)$token->_id ]);
		//shown once: the token itself is not kept
		$this->render('created', compact('token', 'secret'));
		return;
	    }
	}

	$this->render('form', compact('token'));
    }

    public function delete($req, $resp) {
	$oid = $this->getOidOrError();
	$token = \V::app()->om->findOne('ApiToken', [ '_id' => $oid, 'project' => $this->project->_id ]);
	if (empty($token))
	    \V::app()->error(404, \V::t('Not found'));

	if (!\V::app()->user->can('ApiToken::delete', [ 'object' => $token ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	if ($req->is('post')) {
	    $token->delete();
	    $this->addToast('success', \V::t('OK'), \V::t('Token revoked'));
	    $this->addEvent('object::deleted', [ 'object' => 'ApiToken', 'oid' => null ]);
	    $this->sendEvents();
	}
    }
}
