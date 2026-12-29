<?php

namespace controllers;

class AccountController extends \sys\SignedInController {

    //several tabs (?__tab=), in this order: general, inbound, usage, services, mcpservers, oauthapps (the AI policy: AgentController::policy):
    // general (the settings, Account::update) and usage (Account::usage); the first one the user may see by default
    // services (the installation's services, util\Services): without the MultiTenant plugin, for the account's owners (with it: the super-admins' page /services/index)
    // inbound (the account's inbound mail prefix, InboundMailSettings): for who may change the account, where Haraka is found
    // api (the projects whose REST API is on, Account::api_projects): for who may change the account
    // guests (the projects whose tasks may be sent to guests by a link, Account::guest_projects): the same
    // mcpservers (the installation's MCP servers, util\mcp\Servers): without the MultiTenant plugin, for the owners (with it: /mcpservers/index)
    // oauthapps (the OAuth apps of Google, Microsoft, ..., models\OAuthApp): the same (with it: in app.env)
    public function settings($req, $resp) {
	$tabs = array_keys(array_filter([ 'general' => \V::app()->user->can('Account::update'), 'inbound' => \V::app()->user->can('Account::update') && \util\InboundMail::found(),
	    'api' => \V::app()->user->can('Account::update'), 'guests' => \V::app()->user->can('Account::update'),
	    'usage' => \V::app()->user->can('Account::usage'), 'services' => !\util\Services::adminPlugin() && \util\Services::allowed(),
	    'mcpservers' => !\util\Services::adminPlugin() && \util\Services::allowed(),
	    'oauthapps' => \models\OAuthApp::ofAccount() && \util\Services::ownerSignedIn() && \models\OAuthApp::providers() ]));
	if (!$tabs)
	    \V::app()->error(403, \V::t('Unauthorized'));
	$tab = (string)($req->query['__tab'] ?? '');
	if (!in_array($tab, $tabs, true))
	    $tab = $tabs[0];


	if ($tab === 'inbound') {
	    //new settings (not saved yet) for an account without them
	    $settings = \V::app()->om->findOne('InboundMailSettings')
		?: \V::app()->om->create('InboundMailSettings', [ 'aid' => $this->account->_id, 'prefix' => \models\InboundMailSettings::DEFAULT_PREFIX ]);
	    if ($req->is('post')) {
		$settings->assign($req->data, true);
		if ($settings->validates() && $settings->save())
		    $this->addToast('success', \V::t('OK'), \V::t('Inbound mail settings saved!'));
		else
		    $this->addToast('error', \V::t('Not saved'), \V::t('Check the settings marked in the form'));
	    }
	    $domain = \util\InboundMail::domain();
	    $this->render('settings', [ 'account' => $this->account ] + compact('tab', 'tabs', 'settings', 'domain'));
	    return;
	}

	//CLD: 2026-12-26T23:30:00+02:00: the switches, as AgentController::policy's of the MCP server: only the account's projects are kept; the owners of the personal projects name them
	if ($tab === 'api' || $tab === 'guests') {
	    $setting = $tab === 'api' ? 'api_projects' : 'guest_projects';
	    $projects = [];
	    foreach(\V::app()->om->find('Project', [ 'aid' => $this->account->_id ], [ 'sort' => [ 'name' => 1 ] ]) as $p)
		$projects[(string)$p->_id] = $p;
	    if ($req->is('post')) {
		$this->account->$setting = array_values(array_intersect(array_map('strval', (array)($req->data[$setting] ?? [])), array_keys($projects)));
		if ($this->account->validates() && $this->account->save()) {
		    $this->addEvent('sidebar::refresh');
		    $this->addToast('success', \V::t('OK'), \V::t('Preferences saved!'));
		} else
		    $this->addToast('error', \V::t('Not saved'), \V::t('Check the settings marked in the form'));
	    }
	    $owners = [];
	    $ownerIds = array_values(array_filter(array_map(fn($p) => $p->personal ? $p->owner : null, $projects)));
	    if ($ownerIds)
		foreach(\V::app()->om->find('User', [ '_id' => [ '$in' => $ownerIds ] ]) as $u)
		    $owners[(string)$u->_id] = $u;
	    $this->render('settings', [ 'account' => $this->account ] + compact('tab', 'tabs', 'projects', 'owners'));
	    return;
	}

	if ($tab === 'mcpservers') {
	    $servers = \util\mcp\Servers::all();
	    $open = \models\mcp\McpServerSlot::open();
	    $enabled = \models\mcp\McpServerAccess::serversOf($this->account->_id);
	    $this->render('settings', [ 'account' => $this->account ] + compact('tab', 'tabs', 'servers', 'open', 'enabled'));
	    return;
	}

	if ($tab === 'oauthapps') {
	    //each provider with the account's app (null: not set) and its credentials: [ connected with it, with another one ]
	    $providers = [];
	    foreach(\models\OAuthApp::providers() as $id => $p) {
		$app = \models\OAuthApp::find($this->account->_id, $id);
		$providers[$id] = $p + [ 'app' => $app, 'connected' => \models\OAuthApp::connected($this->account->_id, $p['types'], (string)($app->clientId ?? '')) ];
	    }
	    $this->render('settings', [ 'account' => $this->account ] + compact('tab', 'tabs', 'providers'));
	    return;
	}

	if ($tab === 'services') {
	    $services = \util\Services::withStatus();
	    $this->render('settings', [ 'account' => $this->account ] + compact('tab', 'tabs', 'services'));
	    return;
	}

	if ($tab === 'usage') {
	    $usage = \util\Tiers::usage($this->account);
	    $limits = \util\Tiers::limits($this->account);
	    $projects = [];
	    foreach(\V::app()->om->find('Project', [], [ 'sort' => [ 'name' => 1 ] ]) as $p)
		$projects[(string)$p->_id] = $p;
	    $this->render('settings', [ 'account' => $this->account ] + compact('tab', 'tabs', 'usage', 'limits', 'projects'));
	    return;
	}

	if ($req->is('post')) {
	    $this->account->assign($req->data, true);

	    if ($this->account->validates()) {
		$this->account->save();
		//CLD: 2026-12-20T14:00:00+02:00: a changed account language applies to this page already (for the users who chose none)
		\V::app()->translate->use((string)\V::app()->config('rt.user')->language ?: (string)$this->account->language);
		$this->addToast('success', \V::t('OK'), \V::t('Preferences saved!'));
	    }
	}


	$this->render('settings', [ 'account' => $this->account ] + compact('tab', 'tabs'));
    }
}