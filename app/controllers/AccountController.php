<?php

namespace controllers;

class AccountController extends \sys\SignedInController {

    //several tabs (?__tab=), in this order: general, inbound, usage, services, mcpservers (the AI policy: AgentController::policy):
    // general (the settings, Account::update) and usage (Account::usage); the first one the user may see by default
    // services (the installation's services, util\Services): without the MultiTenant plugin, for the account's owners (with it: the super-admins' page /services/index)
    // inbound (the account's inbound mail prefix, InboundMailSettings): for who may change the account, where Haraka is found
    // mcpservers (the installation's MCP servers, util\mcp\Servers): without the MultiTenant plugin, for the owners (with it: /mcpservers/index)
    public function settings($req, $resp) {
	$tabs = array_keys(array_filter([ 'general' => \V::app()->user->can('Account::update'), 'inbound' => \V::app()->user->can('Account::update') && \util\InboundMail::found(),
	    'usage' => \V::app()->user->can('Account::usage'), 'services' => !\util\Services::adminPlugin() && \util\Services::allowed(),
	    'mcpservers' => !\util\Services::adminPlugin() && \util\Services::allowed() ]));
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

	if ($tab === 'mcpservers') {
	    $servers = \util\mcp\Servers::all();
	    $open = \models\mcp\McpServerSlot::open();
	    $enabled = \models\mcp\McpServerAccess::serversOf($this->account->_id);
	    $this->render('settings', [ 'account' => $this->account ] + compact('tab', 'tabs', 'servers', 'open', 'enabled'));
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