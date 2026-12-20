<?php

/*
    the installation's MCP servers (util\mcp\Servers: mcp.json), at /mcpservers/<action>, as the Services (ServicesController):
	index      the servers (with the MultiTenant plugin its super-admins' page; without it a tab of the account's settings: AccountController::settings, views/account/_tools.php)
	edit       GET ?id= (none: a new one): the form; POST: saves it (util\mcp\Servers::validate, put)
	remove     POST id
	test       POST id: connects, the tools, the server's own checks (util\mcp\Servers::test), as a toast
	toggle     POST server, on = 1 | 0: the signed-in user's account may use it (the owners, without the MultiTenant plugin; with it the super-admins switch them on its account page)
    A server an installer wrote (managedBy, e.g. scripts/setup_playwright.sh) is shown and tested, not edited or removed. Every change is in the audit log.
    Who may: with the MultiTenant plugin, its super-admins with 2FA; without it, the account's owners (util\Services::admin / ownerSignedIn)
*/

namespace controllers;

use util\Services;
use util\mcp\Servers;

class McpserversController extends \sys\SignedInController {

    public function _init() {
	parent::_init();

	if (($admin = Services::admin()) !== null)
	    ($admin['require'])();
	elseif (!Services::ownerSignedIn())
	    \V::app()->error(403, \V::t('Unauthorized'));
    }

    public function index($req, $resp) {
	if (!Services::adminPlugin()) {
	    \V::app()->response->redirect(Servers::pageUrl());
	    return;
	}
	$servers = Servers::all();
	$open = \models\mcp\McpServerSlot::open();
	$this->render('index', compact('servers', 'open'));
    }

    public function edit($req, $resp) {
	$id = (string)($req->is('post') ? ($req->data['id'] ?? '') : ($req->query['id'] ?? ''));
	$old = $id !== '' ? (Servers::all()[$id] ?? null) : null;
	$isNew = $req->is('post') ? empty($req->data['existing']) : $old === null;
	if (!$isNew && !$old)
	    \V::app()->error(404, \V::t('Not found'));
	if ($old && !empty($old['managed_by'])) {
	    $this->addToast('error', \V::t('Not editable'), \V::t('{:server} was written by {:by}: change it there', [ 'server' => $old['label'], 'by' => $old['managed_by'] ]));
	    $this->back();
	}
	//the form's values: the server's, or the ones posted
	$values = $old ? [ 'id' => $id, 'label' => $old['label'], 'description' => $old['description'], 'url' => $old['url'],
	    'headers' => implode("\n", array_map(fn($k, $v) => "{$k}: {$v}", array_keys($old['headers']), $old['headers'])),
	    'tools' => implode("\n", (array)$old['tools']), 'maxSessions' => $old['max_sessions'], 'maxSessionsPerAccount' => $old['max_sessions_per_account'] ]
	    : [ 'id' => '', 'label' => '', 'description' => '', 'url' => '', 'headers' => '', 'tools' => '', 'maxSessions' => Servers::MAX_SESSIONS,
	    'maxSessionsPerAccount' => Servers::MAX_SESSIONS_PER_ACCOUNT ];
	if ($req->is('post')) {
	    foreach(array_keys($values) as $k)
		$values[$k] = trim((string)($req->data[$k] ?? ''));
	    $values['id'] = $id;
	    $problem = null;
	    if ($isNew && isset(Servers::all()[$id]))
		$problem = "Id: `{$id}` is taken";
	    if ($problem === null)
		[ $entry, $problem ] = Servers::validate($id, $values);
	    if ($problem === null) {
		try {
		    Servers::put($id, $entry);
		} catch (\ErrorException $e) {
		    $problem = $e->getMessage();
		}
	    }
	    if ($problem === null) {
		\models\AuditLog::record($isNew ? 'mcp_server_add' : 'mcp_server_change', null, ($isNew ? 'added' : 'changed') . " the MCP server {$entry['label']} ({$id}, {$entry['url']})");
		$this->addToast('success', \V::t('Saved'), $isNew ? \V::t('{:server} added', [ 'server' => $entry['label'] ]) : \V::t('{:server} saved', [ 'server' => $entry['label'] ]));
		$this->back();
	    }
	    $this->addToast('error', \V::t('Not saved'), $problem);
	}
	$this->render('edit', compact('values', 'isNew'));
    }

    public function remove($req, $resp) {
	$s = $this->server($req);
	$id = (string)$req->data['id'];
	if (!empty($s['managed_by'])) {
	    $this->addToast('error', \V::t('Not removed'), \V::t('{:server} was written by {:by}: its uninstall removes it', [ 'server' => $s['label'], 'by' => $s['managed_by'] ]));
	    $this->back();
	}
	try {
	    Servers::remove($id);
	} catch (\ErrorException $e) {
	    $this->addToast('error', \V::t('Not removed'), $e->getMessage());
	    $this->back();
	}
	\models\AuditLog::record('mcp_server_remove', null, "removed the MCP server {$s['label']} ({$id})");
	$this->addToast('success', \V::t('Removed'), \V::t('{:server} removed: the AI steps that use it fail until it is removed from them', [ 'server' => $s['label'] ]));
	$this->back();
    }

    public function test($req, $resp) {
	$s = $this->server($req);
	[ $ok, $lines ] = Servers::test($s, 60);
	$this->addToast($ok ? 'success' : 'error', $ok ? \V::t('{:server}: OK', [ 'server' => $s['label'] ]) : \V::t('{:server}: failed', [ 'server' => $s['label'] ]), implode('; ', $lines));
	$this->back();
    }

    public function toggle($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	if (Services::adminPlugin())
	    \V::app()->error(404, \V::t('Not found'));
	$id = (string)($req->data['server'] ?? '');
	$s = Servers::get($id);
	if (!$s)
	    \V::app()->error(404, \V::t('Not found'));
	$on = !empty($req->data['on']);
	\models\mcp\McpServerAccess::set(\V::app()->user->aid, $id, $on);
	\models\AuditLog::record($on ? 'mcp_server_enable' : 'mcp_server_disable', null, ($on ? 'enabled' : 'disabled') . " the MCP server {$s['label']} for the account");
	$this->addToast('success', \V::t('Saved'), $on ? \V::t('{:server} enabled for this account', [ 'server' => $s['label'] ]) : \V::t('{:server} disabled for this account', [ 'server' => $s['label'] ]));
	$this->back();
    }

    //to where the servers are (a route: the toasts kept for that page)
    private function back() {
	if (Services::adminPlugin())
	    $this->redirect('/mcpservers/index');
	$this->redirect('/account/settings', [ '__tab' => 'mcpservers' ]);
    }

    //POST id: the server
    private function server($req) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$s = Servers::get((string)($req->data['id'] ?? ''));
	if (!$s)
	    \V::app()->error(404, \V::t('Not found'));
	return $s;
    }
}
