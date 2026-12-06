<?php

/*
    the requests of the Assistant, served at /assistant/<action>:
	ask      the designer's Assistant
	chat_add, chat_clear  the conversation of the workflow, kept (models\assistant\AssistantChat)
	settings the Assistant's settings of the account
	connect  the models of a server (the settings page's Connect)
*/

namespace controllers;

use util\WorkflowAssistant;
use util\ai\ChatLoop;
use models\assistant\AssistantSettings;
use models\assistant\AssistantUsage;
use models\assistant\AssistantChat;

class AssistantController extends \sys\SignedInController {

    //signed-in people only

    //workflow ?id of the current account that the user may $permName, else 404 / 403 (as WorkflowController::findWorkflow)
    private function findWorkflow($permName) {
	$oid = $this->getOidOrError();
	$wf = \V::app()->om->findOne('Workflow', [ '_id' => $oid ]);
	if (empty($wf))
	    \V::app()->error(404, 'Not found');

	if (!\V::app()->user->can($permName, [ 'object' => $wf ]))
	    \V::app()->error(403, 'Unauthorized');
	return $wf;
    }

    //the designer's Assistant (POST, JSON) on workflow ?id: `message` (the request), `history` (the earlier turns, JSON [ { role, text } ]), `nodes` (the designer's current steps,
    //JSON). Answers WorkflowAssistant::ask() (the new steps for the canvas: the designer applies them, its autosave saves them), or { error }. Workflow::update
    public function ask($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, 'Method not allowed');

	$wf = $this->findWorkflow('Workflow::update');
	$data = is_array($req->data) ? $req->data : [];

	//the Assistant's settings (models\assistant\AssistantSettings): the monthly budget, or System credits reserved, limit the request (ChatLoop::reserve), settled after it
	$settings = \V::app()->om->findOne('AssistantSettings', [ 'aid' => $wf->aid ]);
	try {
	    $reserved = ChatLoop::reserve($wf->aid, $settings);
	} catch (\ErrorException $e) {
	    $resp->sendJSON([ 'error' => $e->getMessage() ], true, $e->getCode() ?: 400);
	}
	$project = \V::app()->om->findOne('Project', [ '_id' => $wf->project, 'aid' => $wf->aid ]);
	if (empty($project))
	    $resp->sendJSON([ 'error' => 'The project of this workflow is not available' ], true, 400);

	$nodes = isset($data['nodes']) ? json_decode((string)$data['nodes'], true) : null;
	if (!is_array($nodes))
	    $nodes = is_array($wf->nodes) ? $wf->nodes : [];

	$history = isset($data['history']) ? json_decode((string)$data['history'], true) : [];

	//the model can take minutes: the session is not held meanwhile (the designer's other requests, e.g. the Executions panel, go on)
	session_write_close();
	set_time_limit(0);
	$assistant = null;
	try {
	    $assistant = new WorkflowAssistant($wf, $project, $settings);
	    [ $assistant->budget, $assistant->rates ] = $reserved;
	    $result = $assistant->ask(is_array($history) ? $history : [], (string)($data['message'] ?? ''), $nodes);
	} catch (\ErrorException $e) {
	    //the tokens of a failed request were spent too
	    ChatLoop::settle($wf->aid, $reserved, $assistant, $wf->_id);
	    $resp->sendJSON([ 'error' => $e->getMessage() ], true, 502);
	}
	//System: the credits it used, and those left
	[ $credits, $left ] = ChatLoop::settle($wf->aid, $reserved, $assistant, $wf->_id);
	if ($reserved[3] !== null)
	    [ $result['credits'], $result['credits_left'] ] = [ $credits, $left ];
	$resp->sendJSON($result);
    }

    //a message of the panel added to the conversation of workflow ?id (POST: `message`, JSON: AssistantChat::clean) => { message }
    //(as kept: + uid, by, at).
    public function chat_add($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, 'Method not allowed');
	$wf = $this->findWorkflow('Workflow::update');
	$data = is_array($req->data) ? $req->data : [];
	$m = isset($data['message']) ? json_decode((string)$data['message'], true) : null;
	if (!is_array($m))
	    $resp->sendJSON([ 'error' => 'No message' ], true, 400);
	$resp->sendJSON([ 'message' => AssistantChat::add($wf, $m) ]);
    }

    //a new conversation of workflow ?id (POST) => { cleared: true }. Workflow::update
    public function chat_clear($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, 'Method not allowed');
	$wf = $this->findWorkflow('Workflow::update');
	AssistantChat::clear($wf);
	$resp->sendJSON([ 'cleared' => true ]);
    }

    //the Assistant's settings of the account (models\assistant\AssistantSettings;), for who may change the account
    //linked from the Settings menu (layouts/main_aside.php)
    public function settings($req, $resp) {
	if (!\V::app()->user->can('Account::update'))
	    \V::app()->error(403, 'Unauthorized');

	$settings = $this->findSettings();

	if ($req->is('post')) {
	    //the saved key belongs to the saved provider and Server URL: another one without a new key starts without it (never sent to another server)
	    $before = [ (string)$settings->provider, trim((string)$settings->url) ];
	    //the form's fields the user may update (an empty API key keeps the stored one: BaseModel::assign)
	    $settings->assign($req->data, true);
	    if ($before !== [ (string)$settings->provider, trim((string)$settings->url) ] && (string)($req->data['api_key'] ?? '') === '')
		$settings->api_key = '';
	    if ($settings->validates() && $settings->save()) {
		$this->addToast('success', 'OK', 'Assistant settings saved!');
		//a budget this model's spending is not counted in
		if (AssistantSettings::budgetOf($settings) !== null && AssistantSettings::pricesOf($settings) === null)
		    $this->addToast('warning', 'Budget', 'qflows does not know the price of this model: what it spends is not counted in the monthly budget');
	    }
	    else
		$this->addToast('error', 'Not saved', 'Check the settings marked in the form');
	}

	//this month's spending, the installation's server (System; null: none)
	$usage = AssistantUsage::current($settings->aid);
	$system = AssistantSettings::system();
	//the System part of the page is the provider's (util\AssistantSystem::settingsHtml: the model, the credits, the monthly limit)
	$systemHtml = $system !== null ? \util\AssistantSystem::provider()->settingsHtml($settings) : null;
	$this->render('settings', compact('settings', 'usage', 'system', 'systemHtml'));
    }

    //the Assistant's settings of the current account; new (not saved) when it has none yet
    private function findSettings() {
	return \V::app()->om->findOne('AssistantSettings') ?: \V::app()->om->create('AssistantSettings', [ 'aid' => $this->account->_id ]);
    }

    //Connect on the settings page (POST, JSON): `provider`, `url`, `api_key` as in the form (not saved yet) => { models: [ { id, label } ] }
    //(ChatLoop::models), or { error }. An empty API key is the saved one, but only for the saved provider and Server URL: never sent to another server
    public function connect($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, 'Method not allowed');
	if (!\V::app()->user->can('Account::update'))
	    \V::app()->error(403, 'Unauthorized');

	$data = is_array($req->data) ? $req->data : [];
	$saved = $this->findSettings();
	$provider = (string)($data['provider'] ?? '');
	//AssistantSettings::providers
	if (!array_key_exists($provider, \models\assistant\AssistantSettings::providers()))
	    $resp->sendJSON([ 'error' => 'Choose a provider' ], true, 400);
	//System: the installation's model, nothing to connect to (its server and key are never used from here)
	if ($provider === 'system')
	    $resp->sendJSON([ 'error' => 'System uses the model of this installation: nothing to connect' ], true, 400);
	$url = trim((string)($data['url'] ?? ''));
	if ($url !== '' && !\util\Validator::rule('httpUrl', $url, 'any', [ 'query' => false ]))
	    $resp->sendJSON([ 'error' => 'Server URL: an http:// or https:// URL, without ? or #' ], true, 400);
	$key = (string)($data['api_key'] ?? '');
	if ($key === '' && $provider === ChatLoop::providerOf($saved) && $url === trim((string)$saved->url))
	    $key = (string)$saved->api_key;

	try {
	    $models = ChatLoop::models((object)[ 'provider' => $provider, 'url' => $url, 'api_key' => $key ]);
	} catch (\ErrorException $e) {
	    $resp->sendJSON([ 'error' => $e->getMessage() ], true, 502);
	}
	if (!$models)
	    $resp->sendJSON([ 'error' => 'Connected, but the server lists no model' ], true, 502);
	$resp->sendJSON([ 'models' => $models ]);
    }

}
