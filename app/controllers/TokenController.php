<?php

/*
    the access tokens of the project's MCP server (models\mcp\McpToken; the server: McpController, POST /mcp).
    list (the page; with ?data=1 the grid's data, as FileController::list), create (a name and the last day it works; the token is shown once, then only its first characters), delete (= revoke).
    A token acts as the user who made it
*/

namespace controllers;

class TokenController extends \sys\SignedInController {

    use \controllers\DataTrait;

    public $project = null;

    protected function _init() {
	parent::_init();

	$this->project = $this->currentProjectOrError();
	//the tokens only of a project whose MCP server is on (Account::mcpEnabled)
	if (!$this->account->mcpEnabled($this->project->_id))
	    \V::app()->error(403, \V::t('The MCP server of this project is off: the account\'s owners turn it on in Settings, AI policy'));
    }

    public function list($req, $resp) {
	if (!\V::app()->user->can('McpToken::list'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	if (!empty($req->query['data']))
	    $resp->sendJSON($this->__data('McpToken', [ 'project' => $this->project->_id ]));

	$this->render('list', [ 'project' => $this->project ]);
    }

    public function create($req, $resp) {
	if (!\V::app()->user->can('McpToken::create'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	//unsaved until it is valid
	$token = \V::app()->om->create('McpToken', [ 'aid' => $this->account->_id, 'project' => $this->project->_id, 'expires_at' => date('Y-m-d', strtotime(\models\mcp\McpToken::DEFAULT_VALID)) ]);

	if ($req->is('post')) {
	    $token->assign($req->data, true);
	    $secret = $token->generate();
	    $token->user = \V::app()->user->_id;
	    if ($token->validates()) {
		$token->save();
		$this->addEvent('object::created', [ 'object' => 'McpToken', 'oid' => (string)$token->_id ]);
		//shown once: the token itself is not kept
		$this->render('created', compact('token', 'secret'));
		return;
	    }
	}

	$this->render('form', compact('token'));
    }

    public function delete($req, $resp) {
	$oid = $this->getOidOrError();
	$token = \V::app()->om->findOne('McpToken', [ '_id' => $oid, 'project' => $this->project->_id ]);
	if (empty($token))
	    \V::app()->error(404, \V::t('Not found'));

	if (!\V::app()->user->can('McpToken::delete', [ 'object' => $token ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	if ($req->is('post')) {
	    $token->delete();
	    $this->addToast('success', \V::t('OK'), \V::t('Token revoked'));
	    $this->addEvent('object::deleted', [ 'object' => 'McpToken', 'oid' => null ]);
	    $this->sendEvents();
	}
    }
}
