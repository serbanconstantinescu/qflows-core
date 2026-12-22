<?php

/*
    a conversation with the Assistant (controllers\ConversationController, util\assistant\Agent), one document each, of two kinds:
	project    of a project, started by a person (uid) (the Assistant page, sidebar: Assistant). Started by someone who may change the project's workflows (Workflow::update in the
	           project): `shared`, everyone who may sees it and writes in it; by anyone else (a Viewer): only they see it
	workflow   the one of a workflow (wf; one per workflow), shared by the people who may change it (Workflow::update): the designer's panel, the canvas in focus
    Each request runs as the person who wrote it (asker): their permissions apply to every tool, only they run or skip its changes.
    Read as arrays and written through ObjectManager's inserts and updates (not save(): never in the audit log; its text is what the people and the model wrote).
    Fields: project, uid (project: who started it), shared (project: see above), wf (workflow: its workflow), title, state (idle | working: a job answers | waiting: a call waits for Run / Skip), job (the job answering),
	stop (someone asked it to stop), asker (who wrote the request being answered, or the last one),
	messages: [ { id, role: user | assistant, at, ... } ] (the newest MAX_MESSAGES)
	    user:      uid, by (their name), text, context: [ { kind, id, label } ] (the @-mentions)
	    assistant: parts: [ { type: text, text, html } | { type: tool, id, tool, title, kind, writes, args, status (running | ok | error | asked | skipped), result, table, log }
	               | { type: chart, chart } | { type: diff, ... } | { type: canvas, nodes, steps, errors, warnings, to_fix, status (new | applied | declined) } ], usage, cost, credits, error
	canvas (workflow: the designer's steps as the request found them, then as the Assistant changed them: { msg, nodes (JSON) }; util\assistant\Canvas),
	pending (state waiting: the model's conversation of the turn as JSON, the round, the results so far, the calls asked, the decisions), integrations ({ key => credential id or '' }: the integrations and MCP servers in use),
	seen ({ workflow id => draft_rev }: the drafts the model read), checkpoints ([ { id, wf, name, nodes, at } ]: the drafts before the Assistant changed them, for Revert),
	created_at, updated_at
    Removed with its project, its person (a project's that is not shared) or its workflow (workflow): sys\Boot
*/

namespace models\assistant;

class AssistantConversation extends \sys\BaseModel {
    protected static $collection = 'assistant_conversations';
    public static $indexes = [
	[ [ 'aid' => 1, 'project' => 1, 'uid' => 1, 'updated_at' => -1 ], [] ],
	//CLD: 2026-12-22T12:00:00+02:00: the shared ones of a project, the latest first (listFor)
	[ [ 'aid' => 1, 'project' => 1, 'shared' => 1, 'updated_at' => -1 ], [] ],
	//one per workflow
	[ [ 'aid' => 1, 'wf' => 1 ], [ 'unique' => true, 'partialFilterExpression' => [ 'wf' => [ '$type' => 'objectId' ] ] ] ],
	//removed with their project, person or workflow
	[ [ 'project' => 1 ], [] ],
	[ [ 'uid' => 1 ], [] ],
	[ [ 'wf' => 1 ], [] ],
    ];

    //the messages kept; the conversations the page lists; the longest message of a person (characters); the checkpoints kept; the largest canvas sent (bytes, as JSON)
    const MAX_MESSAGES = 200;
    const LIST_LIMIT = 50;
    const MAX_MESSAGE = 8000;
    const MAX_CHECKPOINTS = 30;
    const MAX_CANVAS = 4194304;
    //CLD: 2026-12-12T13:00:00+02:00: the longest title (characters): the first message's is cut to it, a rename may not pass it (ConversationController::rename)
    const TITLE_MAX = 80;

    const STATES = [ 'idle', 'working', 'waiting' ];

    public function getSchema() {
	return [
	    [ 'key' => 'project', 'type' => 'object', 'object' => 'Project', 'label' => 'Project', 'help' => false ],
	    [ 'key' => 'uid', 'type' => 'object', 'object' => 'User', 'label' => 'User', 'help' => false ],
	    [ 'key' => 'shared', 'type' => 'checkbox', 'label' => 'Shared', 'help' => false ],
	    [ 'key' => 'wf', 'type' => 'object', 'object' => 'Workflow', 'label' => 'Workflow', 'help' => false ],
	    [ 'key' => 'title', 'type' => 'text', 'label' => 'Title', 'help' => false ],
	    [ 'key' => 'state', 'type' => 'text', 'label' => 'State', 'default' => 'idle', 'help' => false ],
	    [ 'key' => 'messages', 'type' => 'array', 'label' => 'Messages', 'help' => false ],
	];
    }

    //the fields of a new conversation
    private static function fresh() {
	return [ 'state' => 'idle', 'messages' => [], 'integrations' => (object)[], 'seen' => (object)[], 'checkpoints' => [], 'updated_at' => new \MongoDB\BSON\UTCDateTime() ];
    }

    //a new conversation of user $uid in project $project (of account $aid), titled after its first message; $shared: with those who may change the project's workflows => its id
    public static function start($aid, $project, $uid, $title, $shared) {
	$title = trim(preg_replace('/\s+/u', ' ', (string)$title));
	return \V::app()->om->insertOne('AssistantConversation', \V::app()->om->create('AssistantConversation', [ 'aid' => $aid, 'project' => $project, 'uid' => $uid, 'shared' => (bool)$shared,
	    'title' => mb_strlen($title) > self::TITLE_MAX ? mb_substr($title, 0, self::TITLE_MAX - 1) . '…' : $title ] + self::fresh()));
    }

    //the conversation of workflow $wf, made when it has none => it, as an array
    public static function ofWorkflow($wf) {
	$conv = \V::app()->om->findOne('AssistantConversation', [ 'aid' => $wf->aid, 'wf' => $wf->_id ], [ 'arrays' => true ]);
	if ($conv)
	    return $conv;
	try {
	    \V::app()->om->insertOne('AssistantConversation', \V::app()->om->create('AssistantConversation', [ 'aid' => $wf->aid, 'project' => $wf->project, 'wf' => $wf->_id,
		'title' => (string)$wf->name ] + self::fresh()));
	} catch (\MongoDB\Driver\Exception\Exception $e) {
	    //made meanwhile (the unique index): that one
	}
	return \V::app()->om->findOne('AssistantConversation', [ 'aid' => $wf->aid, 'wf' => $wf->_id ], [ 'arrays' => true ]);
    }

    //conversation $id of account $aid as it is now, as an array (who may see it: controllers\ConversationController); null when there is none
    public static function byId($id, $aid) {
	if (!\util\Validator::rule('oid', (string)$id))
	    return null;
	return \V::app()->om->findOne('AssistantConversation', [ '_id' => (string)$id, 'aid' => $aid ], [ 'arrays' => true ]);
    }

    //the conversations of project $project that user $uid sees, newest first: their own that are not shared and, when they may change the project's workflows ($shared), the shared ones:
    //[ { _id, uid, shared, title, state, updated_at } ]
    public static function listFor($aid, $project, $uid, $shared) {
	return \V::app()->om->aggregate('AssistantConversation', [
	    [ '$match' => [ 'aid' => $aid, 'project' => $project, '$or' => array_merge([ [ 'uid' => $uid, 'shared' => [ '$ne' => true ] ] ], $shared ? [ [ 'shared' => true ] ] : []) ] ],
	    [ '$sort' => [ 'updated_at' => -1 ] ],
	    [ '$limit' => self::LIST_LIMIT ],
	    [ '$project' => [ 'uid' => 1, 'shared' => 1, 'title' => 1, 'state' => 1, 'updated_at' => 1 ] ],
	], [ 'typeMap' => \sys\Mongo::TYPEMAP ]);
    }

    //$fields set on conversation $conv (an array: _id, aid), with updated_at; $where: more conditions (e.g. the state it must be in) => whether it was changed
    public static function set(array $conv, array $fields, array $where = []) {
	return \V::app()->om->updateOne('AssistantConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ] + $where,
	    [ '$set' => $fields + [ 'updated_at' => new \MongoDB\BSON\UTCDateTime() ] ]) > 0;
    }

    //message $m added to conversation $conv (the oldest go past MAX_MESSAGES); $fields set with it
    public static function add(array $conv, array $m, array $fields = []) {
	\V::app()->om->updateOne('AssistantConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ],
	    [ '$push' => [ 'messages' => [ '$each' => [ $m ], '$slice' => -self::MAX_MESSAGES ] ], '$set' => $fields + [ 'updated_at' => new \MongoDB\BSON\UTCDateTime() ] ]);
    }

    //message $m (by its id) replaced in conversation $conv; $fields set with it
    public static function replace(array $conv, array $m, array $fields = []) {
	\V::app()->om->updateOne('AssistantConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ],
	    [ '$set' => [ 'messages.$[m]' => $m ] + $fields + [ 'updated_at' => new \MongoDB\BSON\UTCDateTime() ] ], [ 'arrayFilters' => [ [ 'm.id' => (string)$m['id'] ] ] ]);
    }

    //checkpoint $cp (a draft before the Assistant changed it) kept in conversation $conv
    public static function addCheckpoint(array $conv, array $cp) {
	\V::app()->om->updateOne('AssistantConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ],
	    [ '$push' => [ 'checkpoints' => [ '$each' => [ $cp ], '$slice' => -self::MAX_CHECKPOINTS ] ] ]);
    }

    //a project conversation deleted; a workflow's emptied (a new conversation: its messages, what it used and read)
    public static function remove(array $conv) {
	if (!empty($conv['wf']))
	    self::set($conv, [ 'messages' => [], 'integrations' => (object)[], 'seen' => (object)[], 'checkpoints' => [], 'canvas' => null, 'pending' => null ], [ 'state' => 'idle' ]);
	else
	    \V::app()->om->deleteOne('AssistantConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ]);
    }

    //the conversations of a project deleted, or of a person (the shared ones stay: they are the project's) ($o: the deleted model; hook model:after-delete)
    public static function afterModelDelete($o, $data = null) {
	$name = method_exists($o, 'getObjectName') ? $o->getObjectName() : '';
	if (!in_array($name, [ 'Project', 'User' ], true) || empty($o->_id))
	    return;
	\V::app()->om->acrossAccounts(fn() => \V::app()->om->deleteMany('AssistantConversation', $name === 'Project' ? [ 'project' => $o->_id ] : [ 'uid' => $o->_id, 'shared' => [ '$ne' => true ] ]));
    }

    //the conversation of a workflow goes with it (hook workflow:before-delete)
    public static function beforeWorkflowDelete($wf) {
	\V::app()->om->deleteMany('AssistantConversation', [ 'aid' => $wf->aid, 'wf' => $wf->_id ]);
    }
}
