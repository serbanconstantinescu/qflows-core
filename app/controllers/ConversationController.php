<?php

/*
    the conversations with the Assistant (models\assistant\AssistantConversation; the answers: util\assistant\Agent, a daemon job per message, as the person who wrote it):
	a project's   the Assistant page of the current project (listed in the sidebar's Assistant: layouts/main_aside.php): shared by the people who may change the project's workflows
	              (Workflow::update in the project); a person who may not has their own, seen only by them
	a workflow's  the designer's panel (views/assistant/_designer_panel.php): one per workflow, for the people who may change it (Workflow::update), the canvas in focus
    /conversation/<action>:
	index        GET ?conversation=   the page: the conversation (js/app.assistant.js), none: a new one
	view         GET ?conversation=   a conversation as the pages show it (also polled; assistant::changed says when)
	send         POST { conversation | wf (a workflow's), message, context: [ { kind, id, label } ], nodes (a workflow's: the designer's canvas, JSON) }
	decide       POST { conversation, decisions: { call id: run | skip } }   the calls waiting for the person who asked
	stop         POST { conversation }
	revert       POST { conversation, checkpoint }   a workflow change put back (util\assistant\Drafts::revert)
	canvas       POST { conversation, message, status: applied | declined }   a workflow's: what became of the canvas an answer built (the designer put it on its canvas, or not)
	save_table   POST { conversation, message, part, name }   a result's table saved as a new data table of the project
	remove       POST { conversation }   a project's deleted (who started it, or Project::update); a workflow's emptied (a new conversation)
	rename       GET | POST ?conversation=   a project's title: the dialog (the page's breadcrumb, the sidebar's menu), saved through app.pjax (title)
	mentions     GET ?q=&conversation= | &wf=   the @-mention picker (util\assistant\Mentions::search), in the conversation's project (else the current one)
    The Assistant's settings of the account are the conversations': none without a provider and model (Assistant settings).
*/

namespace controllers;

use models\assistant\AssistantConversation;
use util\assistant\Agent;

class ConversationController extends \sys\SignedInController {
    public function index($req, $resp) {
	$project = $this->currentProjectOrError();
	$current = !empty($req->query['conversation']) ? $this->find($req->query['conversation'], false) : null;
	if ($current && (!empty($current['wf']) || (string)$current['project'] !== (string)$project->_id))
	    $current = null;
	$settings = \V::app()->om->findOne('AssistantSettings', [ 'aid' => $this->account->_id ]);
	$this->render('index', [
	    'project' => $project,
	    'shared' => $project->checkAccess(\V::app()->user->_id, 'Workflow::update'),
	    'current' => $current ? $this->shown($current) : null,
	    'ready' => $settings && \util\ai\ChatLoop::isReady($settings),
	    'readsData' => \models\assistant\AssistantSettings::readsData($this->account->_id),
	    'canSettings' => \V::app()->user->can('Account::update'),
	]);
    }

    public function view($req, $resp) {
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->find($req->query['conversation'] ?? '')) ]);
    }

    public function send($req, $resp) {
	$body = $this->post($req);
	$text = trim((string)($body['message'] ?? ''));
	if ($text === '' || mb_strlen($text) > AssistantConversation::MAX_MESSAGE)
	    $this->fail($text === '' ? 'Write a message first.' : 'The message is too long (at most ' . AssistantConversation::MAX_MESSAGE . ' characters).', 422);
	$settings = \V::app()->om->findOne('AssistantSettings', [ 'aid' => $this->account->_id ]);
	if (!$settings || !\util\ai\ChatLoop::isReady($settings))
	    $this->fail('Set up the Assistant first: connect to a server and choose a model in Assistant settings (Settings menu).', 400);
	$fields = [];
	if (!empty($body['wf'])) {
	    //a workflow's: its conversation, the designer's canvas (unsaved changes included; none: the draft's)
	    $wf = $this->workflow($body['wf']);
	    $conv = AssistantConversation::ofWorkflow($wf);
	    $nodes = isset($body['nodes']) && strlen((string)$body['nodes']) <= AssistantConversation::MAX_CANVAS ? json_decode((string)$body['nodes'], true) : null;
	    if (!is_array($nodes))
		$nodes = is_array($wf->nodes) ? $wf->nodes : [];
	    $fields['canvas'] = [ 'msg' => null, 'nodes' => \util\JSON::encode(array_values(array_filter($nodes, 'is_array')), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'changed' => false ];
	} elseif (!empty($body['conversation'])) {
	    $conv = $this->find($body['conversation']);
	} else {
	    $project = $this->currentProjectOrError();
	    $conv = $this->find(AssistantConversation::start($this->account->_id, $project->_id, \V::app()->user->_id, $text, $project->checkAccess(\V::app()->user->_id, 'Workflow::update')));
	    $this->listChanged($conv);
	}
	$context = [];
	foreach(array_slice(is_array($body['context'] ?? null) ? $body['context'] : [], 0, \util\assistant\Mentions::MAX_MENTIONS) as $c)
	    if (is_array($c) && isset(\util\assistant\Mentions::KINDS[(string)($c['kind'] ?? '')]) && trim((string)($c['id'] ?? '')) !== '')
		$context[] = [ 'kind' => (string)$c['kind'], 'id' => mb_substr((string)$c['id'], 0, 200), 'label' => mb_substr((string)($c['label'] ?? ''), 0, 200) ];
	$m = [ 'id' => bin2hex(random_bytes(6)), 'role' => 'user', 'at' => new \MongoDB\BSON\UTCDateTime(), 'uid' => (string)\V::app()->user->_id, 'by' => (string)\V::app()->user->name,
	    'text' => $text, 'context' => $context ];
	//one request at a time: taken only while the conversation is idle
	if (!AssistantConversation::set($conv, [ 'state' => 'working', 'stop' => false, 'pending' => null, 'job' => null, 'asker' => \V::app()->user->_id ] + $fields,
	    [ 'state' => [ '$in' => [ 'idle', null ] ] ]))
	    $this->fail('The Assistant is still answering' . (!empty($conv['wf']) || !empty($conv['shared']) ? ' (someone else\'s request, maybe)' : '') . ': wait for it, or stop it.', 409);
	AssistantConversation::add($conv, $m);
	$this->queue($conv);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->find($conv['_id'])) ]);
    }

    //only the person who asked decides: the changes run as them
    public function decide($req, $resp) {
	$body = $this->post($req);
	$conv = $this->find($body['conversation'] ?? '');
	if (($conv['state'] ?? '') !== 'waiting' || !is_array($conv['pending'] ?? null))
	    $this->fail('Nothing waits for your decision now.', 409);
	if ((string)($conv['asker'] ?? '') !== (string)\V::app()->user->_id)
	    $this->fail('Only the person who asked decides: the changes run as them.', 403);
	$given = is_array($body['decisions'] ?? null) ? $body['decisions'] : [];
	$decisions = [];
	foreach((array)$conv['pending']['asked'] as $a)
	    $decisions[(string)$a['id']] = ($given[(string)$a['id']] ?? 'skip') === 'run' ? 'run' : 'skip';
	if (!AssistantConversation::set($conv, [ 'state' => 'working', 'stop' => false, 'job' => null, 'pending.decisions' => (object)$decisions ], [ 'state' => 'waiting' ]))
	    $this->fail('Nothing waits for your decision now.', 409);
	$this->queue($conv);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->find($conv['_id'])) ]);
    }

    //stop: the job stops at its next step; one that no longer runs (failed, the daemon restarted) leaves the conversation idle at once
    public function stop($req, $resp) {
	$body = $this->post($req);
	$conv = $this->find($body['conversation'] ?? '');
	if (($conv['state'] ?? 'idle') === 'idle')
	    $resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($conv) ]);
	AssistantConversation::set($conv, [ 'stop' => true ]);
	if (($conv['state'] ?? '') === 'waiting' || !$this->jobRuns($conv))
	    $this->release($conv, ($conv['state'] ?? '') === 'waiting' ? null : 'Stopped: the Assistant was no longer working on it.');
	Agent::changed($conv);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->find($conv['_id'])) ]);
    }

    public function revert($req, $resp) {
	$body = $this->post($req);
	$conv = $this->find($body['conversation'] ?? '');
	$cp = (string)($body['checkpoint'] ?? '');
	try {
	    [ $wf, $rev ] = \util\assistant\Drafts::revert($conv, $cp, $this->projectOf($conv));
	} catch (\ErrorException $e) {
	    $this->fail($e->getMessage(), 409);
	}
	//the cards of that change marked; the draft as the model last knew it is no longer
	foreach((array)$conv['messages'] as $m) {
	    $changed = false;
	    foreach((array)($m['parts'] ?? []) as $i => $p)
		if (($p['type'] ?? '') === 'diff' && (string)($p['checkpoint'] ?? '') === $cp) {
		    $m['parts'][$i]['reverted'] = true;
		    $changed = true;
		}
	    if ($changed)
		AssistantConversation::replace($conv, $m);
	}
	AssistantConversation::set($conv, [ 'seen.' . (string)$wf->_id => $rev ]);
	Agent::changed($conv);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->find($conv['_id'])) ]);
    }

    //a workflow's: the canvas part of answer `message` applied or declined by the designer (once: a part already decided stays as it is)
    public function canvas($req, $resp) {
	$body = $this->post($req);
	$conv = $this->find($body['conversation'] ?? '');
	$status = ($body['status'] ?? '') === 'applied' ? 'applied' : 'declined';
	foreach((array)$conv['messages'] as $m) {
	    if ((string)($m['id'] ?? '') !== (string)($body['message'] ?? ''))
		continue;
	    foreach((array)($m['parts'] ?? []) as $i => $p)
		if (($p['type'] ?? '') === 'canvas' && ($p['status'] ?? '') === 'new')
		    $m['parts'][$i]['status'] = $status;
	    AssistantConversation::replace($conv, $m);
	    Agent::changed($conv);
	}
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->find($conv['_id'])) ]);
    }

    public function save_table($req, $resp) {
	$body = $this->post($req);
	$conv = $this->find($body['conversation'] ?? '');
	$table = null;
	foreach((array)$conv['messages'] as $m)
	    if ((string)($m['id'] ?? '') === (string)($body['message'] ?? ''))
		$table = $m['parts'][(int)($body['part'] ?? -1)]['table'] ?? null;
	if (!is_array($table) || !$table['columns'])
	    $this->fail('This result has no table.', 404);
	$name = trim((string)($body['name'] ?? ''));
	try {
	    $result = \util\assistant\Tables::save($name, $table, $this->projectOf($conv));
	} catch (\ErrorException $e) {
	    $this->fail($e->getMessage(), 422);
	}
	$resp->sendJSON([ 'ok' => true ] + $result);
    }

    public function remove($req, $resp) {
	$body = $this->post($req);
	$conv = $this->find($body['conversation'] ?? '');
	if (!$this->canRemove($conv))
	    $this->fail('Only the person who started this conversation, or who may change the project, deletes it.', 403);
	if (($conv['state'] ?? '') === 'working' && $this->jobRuns($conv))
	    $this->fail('The Assistant is still answering: stop it first.', 409);
	AssistantConversation::remove($conv);
	Agent::changed($conv);
	$this->listChanged($conv);
	$resp->sendJSON([ 'ok' => true ]);
    }

    //CLD: 2026-12-12T13:00:00+02:00: a project's conversation renamed in a dialog (sys\html\Modal, as a workflow's Edit): the title trimmed, at most TITLE_MAX characters (as
    //AssistantConversation::start); saved: the sidebar rendered again, the Assistant page's breadcrumb and tab told (object::updated: label escaped, title as written), the dialog closed
    public function rename($req, $resp) {
	$conv = $this->find($req->query['conversation'] ?? '');
	if (!empty($conv['wf']))
	    $this->fail('A workflow\'s conversation has no title of its own.', 404);
	$title = (string)($conv['title'] ?? '');
	$error = '';
	if ($req->is('post')) {
	    $title = trim(preg_replace('/\s+/u', ' ', (string)($req->data['title'] ?? '')));
	    if ($title === '')
		$error = 'Write a title.';
	    elseif (mb_strlen($title) > AssistantConversation::TITLE_MAX)
		$error = 'At most ' . AssistantConversation::TITLE_MAX . ' characters.';
	    else {
		AssistantConversation::set($conv, [ 'title' => $title ]);
		Agent::changed($conv);
		$this->addToast('success', \V::t('OK'), \V::t('Conversation renamed'));
		$this->addEvent('sidebar::refresh');
		$this->addEvent('object::updated', [ 'object' => 'AssistantConversation', 'oid' => (string)$conv['_id'], 'title' => $title, 'label' => \V::app()->html->escape($title) ]);
		$this->sendEvents();
	    }
	}
	$this->render('rename', [ 'conv' => $conv, 'title' => $title, 'error' => $error ]);
    }

    public function mentions($req, $resp) {
	if (!empty($req->query['wf']))
	    $project = $this->projectOf([ 'project' => $this->workflow($req->query['wf'])->project ]);
	elseif (!empty($req->query['conversation']))
	    $project = $this->projectOf($this->find($req->query['conversation']));
	else
	    $project = $this->currentProjectOrError();
	$resp->sendJSON([ 'ok' => true, 'items' => \util\assistant\Mentions::search($project, mb_substr((string)($req->query['q'] ?? ''), 0, 100)) ]);
    }

    // ------------------------------------------------------------------------------------

    //the body of a POST (JSON)
    private function post($req) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	return is_array($req->data) ? $req->data : [];
    }

    private function fail($message, $status) {
	\V::app()->response->sendJSON([ 'ok' => false, 'error' => $message ], true, $status);
    }

    //conversation $id when the signed-in person may see it: a workflow's they may change; a project's (they still see the project) that is shared, when they may change its workflows,
    //or their own that is not; none: 404 ($orFail false: null)
    private function find($id, $orFail = true) {
	$conv = AssistantConversation::byId((string)$id, $this->account->_id);
	if ($conv && !empty($conv['wf'])) {
	    $wf = \V::app()->om->findOne('Workflow', [ '_id' => $conv['wf'], 'aid' => $this->account->_id ]);
	    if (!$wf || !\V::app()->user->can('Workflow::update', [ 'object' => $wf ]))
		$conv = null;
	} elseif ($conv) {
	    $me = \V::app()->user->_id;
	    $project = \V::app()->om->findOne('Project', [ '_id' => $conv['project'], 'aid' => $this->account->_id ]);
	    if (!$project || !$project->checkAccess($me, 'Project::read')
		|| !(!empty($conv['shared']) ? $project->checkAccess($me, 'Workflow::update') : (string)($conv['uid'] ?? '') === (string)$me))
		$conv = null;
	}
	if (!$conv && $orFail)
	    $this->fail('You may not see this conversation, or it is no longer there.', 404);
	return $conv;
    }

    //workflow $id of the account that the signed-in person may change, else 404 / 403
    private function workflow($id) {
	$wf = \util\Validator::rule('oid', (string)$id) ? \V::app()->om->findOne('Workflow', [ '_id' => (string)$id, 'aid' => $this->account->_id ]) : null;
	if (!$wf)
	    $this->fail('Not found', 404);
	if (!\V::app()->user->can('Workflow::update', [ 'object' => $wf ]))
	    $this->fail('You may not change this workflow.', 403);
	return $wf;
    }

    //the project of conversation $conv
    private function projectOf(array $conv) {
	$project = \V::app()->om->findOne('Project', [ '_id' => $conv['project'] ?? null, 'aid' => $this->account->_id ]);
	if (!$project)
	    $this->fail('The project is no longer there.', 404);
	return $project;
    }

    //CLD: 2026-12-22T12:00:00+02:00: whether the signed-in person may delete conversation $conv (one they see): a workflow's (emptied) any of its people; a project's who started it, or who may change
    //the project (Project::update)
    private function canRemove(array $conv) {
	return !empty($conv['wf']) || (string)($conv['uid'] ?? '') === (string)\V::app()->user->_id
	    || \V::app()->user->can('Project::update', [ 'object' => $this->projectOf($conv) ]);
    }

    //CLD: 2026-12-22T12:00:00+02:00: a shared conversation is new or gone: the project's other open pages render their sidebar's list again (app.live: sidebar::changed)
    private function listChanged(array $conv) {
	if (!empty($conv['shared']))
	    \util\Daemon::push('sidebar::changed', [ 'aid' => $conv['aid'], 'project' => $conv['project'] ]);
    }

    //the job answering conversation $conv queued (it is `working`)
    private function queue(array $conv) {
	AssistantConversation::set($conv, [ 'job' => Agent::queue($conv) ]);
	Agent::changed($conv);
    }

    //whether the job of conversation $conv is still to run or running
    //(no job yet: being queued, it runs)
    private function jobRuns(array $conv) {
	if (empty($conv['job']))
	    return true;
	$job = \V::app()->om->findOne('Job', [ '_id' => $conv['job'] ], [ 'arrays' => true ]);
	return $job && in_array($job['state'] ?? '', [ 'new', 'run' ], true);
    }

    //conversation $conv idle again (its job gone), the calls waiting skipped; $error: said under the last answer
    private function release(array $conv, $error) {
	AssistantConversation::set($conv, [ 'state' => 'idle', 'pending' => null, 'stop' => false ]);
	foreach(array_reverse((array)$conv['messages']) as $m) {
	    if (($m['role'] ?? '') !== 'assistant')
		continue;
	    foreach((array)($m['parts'] ?? []) as $i => $p)
		if (in_array($p['status'] ?? '', [ 'asked', 'running' ], true))
		    $m['parts'][$i]['status'] = 'skipped';
	    if ($error !== null)
		$m['error'] = $error;
	    AssistantConversation::replace($conv, $m);
	    return;
	}
    }

    //conversation $conv as the pages show it: { id, title, wf, state, asker, mine (the person asked the request being answered), canRemove, messages }; a canvas that was
    //applied or declined without its steps; a `working` one whose job failed is released first
    private function shown(array $conv) {
	if (($conv['state'] ?? '') === 'working' && !$this->jobRuns($conv)) {
	    $this->release($conv, 'The Assistant stopped before it finished (its work failed): write your request again.');
	    $conv = $this->find($conv['_id']);
	}
	$messages = [];
	foreach((array)$conv['messages'] as $m) {
	    $m['at'] = \util\Format::datetime($m['at'] ?? null);
	    foreach((array)($m['parts'] ?? []) as $i => $p)
		if (($p['type'] ?? '') === 'canvas' && ($p['status'] ?? '') !== 'new')
		    unset($m['parts'][$i]['nodes']);
	    $messages[] = $m;
	}
	$me = (string)\V::app()->user->_id;
	return [ 'id' => (string)$conv['_id'], 'title' => (string)($conv['title'] ?? ''), 'wf' => isset($conv['wf']) ? (string)$conv['wf'] : null, 'state' => (string)($conv['state'] ?? 'idle'),
	    'mine' => (string)($conv['asker'] ?? '') === $me, 'canRemove' => $this->canRemove($conv), 'messages' => $messages ];
    }
}
