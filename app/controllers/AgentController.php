<?php

/*
    the agents, in the app (a workflow that starts with a Chat trigger, published; models\node\NodeTriggerChat):
	/agent/list           the agents the user may talk to (Participants too: the project's membership is enough)
	/agent/<token>        the chat page: the user's conversations with it (GET ?conversation=<id> opens one)
	/agent/send           POST (JSON { agent, conversation, message, label }): a message: starts a run, queued for the daemon => { conversation, messages, status }; 409 while a run answers; 429 too many
	/agent/poll           GET ?conversation=&after=: what is new => { messages, status }
	/agent/remove         POST (JSON { conversation }): the user's own conversation goes
	/agent/conversations  the owners (Account::update): every conversation of the account; ?id= one of them, read only
	/agent/policy         the account's AI policy: what the agents may do, the projects' MCP server (policy())
*/

namespace controllers;

use \models\agent\AgentConversation;
use \models\node\NodeTriggerChat;

class AgentController extends \sys\SignedInController {

    //the workflow of the published Chat trigger $token (Workflow.live_trigger) in this account, when the user may talk to it; null: not
    private function agent($token) {
	if (!\models\TriggerToken::isToken((string)$token, 'hex'))
	    return null;
	$wf = \V::app()->om->findOne('Workflow', [ 'live_trigger.fqname' => 'trigger::chat', 'live_trigger.token' => (string)$token, 'aid' => $this->account->_id ]);
	return $wf && NodeTriggerChat::allows(\V::app()->user, $wf) ? $wf : null;
    }

    public function list($req, $resp) {
	$agents = [];
	$projects = [];
	foreach(\V::app()->om->find('Workflow', [ 'aid' => $this->account->_id, 'live_trigger.fqname' => 'trigger::chat', 'status' => \models\Workflow::PUBLISHED ],
	    [ 'sort' => [ 'live_trigger.title' => 1 ] ]) as $wf) {
	    if (!NodeTriggerChat::allows(\V::app()->user, $wf))
		continue;
	    $pid = (string)$wf->project;
	    if (!isset($projects[$pid]))
		$projects[$pid] = (string)(\V::app()->om->findOne('Project', [ '_id' => $wf->project, 'aid' => $wf->aid ])->name ?? '');
	    $agents[] = $wf;
	}
	$this->render('list', compact('agents', 'projects'));
    }

    public function open($req, $resp) {
	$agent = $this->agent($req->query['id'] ?? '');
	$live = $agent ? NodeTriggerChat::live($agent) : null;
	if (!$live)
	    \V::app()->error(404, \V::t('This agent does not exist, is not published, or is not for you.'));
	[ $wf, , $node ] = $live;
	$conversations = \V::app()->om->find('AgentConversation', [ 'aid' => $wf->aid, 'wf' => $wf->_id, 'user' => (string)\V::app()->user->_id ],
	    [ 'arrays' => true, 'sort' => [ 'last_at' => -1 ], 'limit' => AgentConversation::LIST_LIMIT ]);
	$current = null;
	foreach($conversations as $c)
	    if ((string)$c['_id'] === (string)($req->query['conversation'] ?? ''))
		$current = $c;
	$title = trim((string)($node['title'] ?? '')) !== '' ? (string)$node['title'] : (string)$wf->name;
	$this->render('open', [ 'link' => $link, 'title' => $title === 'Chat' ? (string)$wf->name : $title, 'greeting' => (string)($node['config']['greeting'] ?? ''), 'conversations' => $conversations, 'current' => $current,
	    'messages' => $current ? AgentConversation::messagesAfter($current) : [], 'status' => $current ? AgentConversation::status($current) : 'idle' ]);
    }

    public function send($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$body = is_array($req->data) ? $req->data : [];
	$agent = $this->agent($body['agent'] ?? '');
	$live = $agent ? NodeTriggerChat::live($agent) : null;
	if (!$live)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('This agent is not available.') ], true, 404);
	[ $wf, $copy, $node ] = $live;
	$text = trim((string)($body['message'] ?? ''));
	if ($text === '' || mb_strlen($text) > AgentConversation::MAX_MESSAGE)
	    $resp->sendJSON([ 'ok' => false, 'error' => $text === '' ? 'Write a message first.' : 'The message is too long (at most ' . AgentConversation::MAX_MESSAGE . ' characters).' ], true, 422);
	$key = 'chat_user:' . (string)\V::app()->user->_id;
	if (\models\user\LoginThrottle::lockedFor($key) > 0)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('Too many messages: try again in a few minutes.') ], true, 429);
	$user = \V::app()->user;
	$conv = null;
	if (!empty($body['conversation'])) {
	    $conv = AgentConversation::read((string)$body['conversation'], $wf->aid);
	    //user ?? '': a conversation of another channel has none
	    if (!$conv || (string)$conv['wf'] !== (string)$wf->_id || (string)($conv['user'] ?? '') !== (string)$user->_id)
		$resp->sendJSON([ 'ok' => false, 'error' => \V::t('This conversation is not yours.') ], true, 404);
	}
	//a new conversation made here, through save() (the defaults and last_at: AgentConversation)
	if (!$conv) {
	    $new = \V::app()->om->create('AgentConversation', [ 'aid' => $wf->aid, 'project' => $wf->project, 'wf' => $wf->_id, 'node' => (string)$node['wfid'], 'channel' => 'app',
		'user' => (string)$user->_id, 'user_name' => (string)$user->name, 'user_email' => (string)$user->email, 'who' => 'u:' . (string)$user->_id ]);
	    if (!$new->save())
		$resp->sendJSON([ 'ok' => false, 'error' => \V::t('The conversation could not be started.') ], true, 500);
	    $conv = $new->data();
	}
	$after = (int)$conv['seq'];
	$label = isset($body['label']) && is_string($body['label']) ? mb_substr(trim($body['label']), 0, 200) : null;
	try {
	    $exe = AgentConversation::startTurn($copy, $node, $conv, $text, [ 'label' => $label ]);
	} catch (\ErrorException $e) {
	    $resp->sendJSON([ 'ok' => false, 'error' => $e->getMessage() ], true, 409);
	}
	if (!$exe)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('The agent is still answering your last message.') ], true, 409);
	\models\user\LoginThrottle::fail($key);
	$exe->queue();
	$conv = AgentConversation::read($conv['_id'], $conv['aid']);
	$resp->sendJSON([ 'ok' => true, 'conversation' => (string)$conv['_id'], 'messages' => AgentConversation::messagesAfter($conv, $after), 'status' => AgentConversation::status($conv) ]);
    }

    //the user's own conversation ?conversation / $id, else 404
    private function own($id, $resp) {
	$conv = AgentConversation::read((string)$id, $this->account->_id);
	//user ?? '': a conversation of another channel has none
	if (!$conv || (string)($conv['user'] ?? '') !== (string)\V::app()->user->_id)
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('This conversation is not yours.') ], true, 404);
	return $conv;
    }

    public function poll($req, $resp) {
	$conv = $this->own($req->query['conversation'] ?? '', $resp);
	$resp->sendJSON([ 'ok' => true, 'messages' => AgentConversation::messagesAfter($conv, (int)($req->query['after'] ?? 0)), 'status' => AgentConversation::status($conv) ]);
    }

    public function remove($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$conv = $this->own(is_array($req->data) ? ($req->data['conversation'] ?? '') : '', $resp);
	if (AgentConversation::busy($conv))
	    $resp->sendJSON([ 'ok' => false, 'error' => \V::t('The agent is still answering: try again when it has finished.') ], true, 409);
	AgentConversation::remove($conv);
	$resp->sendJSON([ 'ok' => true ]);
    }

    //the AI policy page (Settings, AI policy), in tabs (?__tab=), the first one the user may see by default; each tab's form saves only its own fields:
    // integrations, limits: what the agents may do (models\agent\AgentPolicy), for the owners (util\Services::ownerSignedIn: the role `owner`)
    // mcp: the projects whose MCP server is on (Account::mcp_projects), for who may change the account (Account::update)
    public function policy($req, $resp) {
	$canPolicy = \util\Services::ownerSignedIn();
	$tabs = array_keys(array_filter([ 'integrations' => $canPolicy, 'limits' => $canPolicy, 'mcp' => \V::app()->user->can('Account::update') ]));
	if (!$tabs)
	    \V::app()->error(403, \V::t('Unauthorized'));
	$tab = (string)($req->query['__tab'] ?? '');
	if (!in_array($tab, $tabs, true))
	    $tab = $tabs[0];

	//the switches: only the account's projects are kept; the owners of the personal projects name them
	if ($tab === 'mcp') {
	    $projects = [];
	    foreach(\V::app()->om->find('Project', [], [ 'sort' => [ 'name' => 1 ] ]) as $p)
		$projects[(string)$p->_id] = $p;
	    if ($req->is('post')) {
		$this->account->mcp_projects = array_values(array_intersect(array_map('strval', (array)($req->data['mcp_projects'] ?? [])), array_keys($projects)));
		if ($this->account->validates() && $this->account->save()) {
		    $this->addEvent('sidebar::refresh');
		    $this->addToast('success', \V::t('OK'), \V::t('AI policy saved'));
		} else
		    $this->addToast('error', \V::t('Not saved'), \V::t('Check the settings marked in the form'));
	    }
	    $owners = [];
	    $ownerIds = array_values(array_filter(array_map(fn($p) => $p->personal ? $p->owner : null, $projects)));
	    if ($ownerIds)
		foreach(\V::app()->om->find('User', [ '_id' => [ '$in' => $ownerIds ] ]) as $u)
		    $owners[(string)$u->_id] = $u;
	    $this->render('policy', [ 'account' => $this->account ] + compact('tab', 'tabs', 'projects', 'owners'));
	    return;
	}

	//integrations: the switches name the families allowed (denied_families: the others); limits: the writes and the budget. A new document saved only when something is posted
	$policy = \models\agent\AgentPolicy::ofAccount($this->account->_id);
	if ($req->is('post')) {
	    if ($tab === 'integrations')
		$data = [ 'denied_families' => array_values(array_diff(array_keys(\util\agent\Tools::families()), array_map('strval', (array)($req->data['allowed_families'] ?? [])))) ];
	    else
		$data = array_intersect_key((array)$req->data, array_flip([ 'write_mode', 'writes_need_approval', 'budget' ]))
		    + [ 'allowed_writes' => array_map('strval', (array)($req->data['allowed_writes'] ?? [])) ];
	    $policy->assign($data, true);
	    $policy->aid = $this->account->_id;
	    if ($policy->validates() && $policy->save())
		$this->addToast('success', \V::t('OK'), \V::t('AI policy saved'));
	    else
		$this->addToast('error', \V::t('Not saved'), \V::t('Check the settings marked in the form'));
	}
	$spent = $tab === 'limits' ? \models\agent\AgentUsage::spent($this->account->_id) : 0;
	$this->render('policy', [ 'account' => $this->account ] + compact('tab', 'tabs', 'policy', 'spent'));
    }

    //the owners' view
    public function conversations($req, $resp) {
	if (!\V::app()->user->can('Account::update'))
	    \V::app()->error(403, \V::t('Unauthorized'));
	if (isset($req->query['id'])) {
	    $conv = AgentConversation::read((string)$req->query['id'], $this->account->_id);
	    if (!$conv)
		\V::app()->error(404, \V::t('Not found'));
	    if ($req->is('post')) {
		AgentConversation::remove($conv);
		\models\AuditLog::record('agent.conversation.delete', null, 'a conversation with ' . $this->workflowName($conv) . ' of ' . ($conv['user_name'] ?: $conv['user_email'] ?: 'a guest') . ' (' . (string)$conv['_id'] . ')');
		$this->addToast('success', \V::t('Deleted'), \V::t('The conversation was deleted'));
		$this->redirect('/agent/conversations');
	    }
	    $this->render('conversation', [ 'conv' => $conv, 'agent' => $this->workflowName($conv), 'turns' => AgentConversation::messagesAfter($conv), 'tools' => AgentConversation::turns($conv) ]);
	    return;
	}
	$list = [];
	foreach(\V::app()->om->find('AgentConversation', [ 'aid' => $this->account->_id ], [ 'arrays' => true, 'sort' => [ 'last_at' => -1 ], 'limit' => 200, 'projection' => [ 'guest_key' => 0 ] ]) as $c)
	    $list[] = $c + [ 'agent' => $this->workflowName($c) ];
	$this->render('conversations', [ 'list' => $list, 'retention' => (int)$this->account->execution_log_retention ]);
    }

    //the name of the workflow of conversation $c ('' when it is gone)
    private function workflowName($c) {
	return (string)(\V::app()->om->findOne('Workflow', [ '_id' => $c['wf'], 'aid' => $this->account->_id ])->name ?? '');
    }
}
