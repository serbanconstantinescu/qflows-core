<?php

/*
    the audit log (models\AuditLog): list (newest first), its data for the grid, one entry's details (dialog).
    AuditLog::read: global scope = every entry of the account, project scope = the entries of the current project (member of it)
    also the execution log (models\ExecutionLog, ExecutionLog::read): ?log=execution on every action (default: the audit log)
*/

namespace controllers;

class AuditController extends \sys\BaseController {

    use DataTrait;

    //the log shown: AuditLog | ExecutionLog
    private $log = 'AuditLog';

    //?scope=system: the system log (every entry of the account; global scope only); else the current project's log (its entries only, also for global scope)
    private $system = false;

    //?agent=1: only the tool calls of the agents (the audit log)
    private $agent = false;

    public function _init() {
	parent::_init();

	if (\V::app()->user->isGuest)
	    \V::app()->response->redirect(\V::app()->user->getLoginUrl());
	//the request's account (rt.account, set at sign-in), for the actions
	$this->account = \V::app()->config('rt.account');

	if ((\V::app()->request->query['log'] ?? '') === 'execution')
	    $this->log = 'ExecutionLog';
	$this->system = (\V::app()->request->query['scope'] ?? '') === 'system';
	//CLD: 2026-12-04T10:00:00Z: a project's log needs the current project (the system log is the account's)
	$this->project = $this->system ? null : $this->currentProjectOrError();
	$this->agent = $this->log === 'AuditLog' && !empty(\V::app()->request->query['agent']);
    }

    //the query string of this log's URLs (log, scope)
    private function logQuery() {
	$params = [];
	if ($this->log == 'ExecutionLog')
	    $params['log'] = 'execution';
	if ($this->system)
	    $params['scope'] = 'system';
	return $params ? '?' . http_build_query($params) : '';
    }

    public function list($req, $resp) {
	//the object for the list check: an unsaved entry of the current project (project scope = membership); the system log's has no project (only global scope may list it)
	$entry = \V::app()->om->create($this->log, [ 'aid' => $this->account->_id, 'project' => $this->project?->_id ]);
	if (!\V::app()->user->can($this->log . '::list', [ 'object' => $entry ]))
	    \V::app()->error(403, 'Unauthorized');

	if (!empty($req->query['data']))
	    //the system log: the whole account; the project log: only the current project's entries
	    $resp->sendJSON($this->__data($this->log, ($this->system ? [] : [ 'project' => $this->project->_id ]) + ($this->agent ? [ 'action' => \models\AuditLog::AGENT_ACTION ] : [])));

	$system = $this->system;
	$log = $this->log;
	$agent = $this->agent;
	//the same log with / without the agents' filter (logQuery: without it)
	$q = $this->logQuery();
	$qData = $agent ? ($q === '' ? '?agent=1' : "{$q}&agent=1") : $q;
	$this->render('list', compact('system', 'log', 'q', 'qData', 'agent'));
    }

    //one entry (dialog): who / what acted, when, what, and the changed values
    public function view($req, $resp) {
	$oid = $this->getOidOrError();
	$entry = \V::app()->om->findOne($this->log, [ '_id' => $oid ]);
	if (empty($entry))
	    \V::app()->error(404, 'Not found');

	if (!\V::app()->user->can($this->log . '::read', [ 'object' => $entry ]))
	    \V::app()->error(403, 'Unauthorized');

	$this->render('view', compact('entry'));
    }
}
