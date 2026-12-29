<?php
/*
    the account's settings, in tabs (AccountController::settings: $tab, $tabs):
	general (_general.php: the settings, $account)
	and usage (_usage.php: $usage, $limits, $projects)
*/
$this->pageTitle = \V::t('Account settings');

//the tabs besides Settings and Usage: Services (_services.php: $services) and MCP servers (_mcpservers.php: $servers, $open, $enabled)
//without the MultiTenant plugin; Inbound mail (_inbound.php: $settings, $domain; where Haraka is found);
//OAuth apps (_oauthapps.php: $providers), also without that plugin
$labels = [
    'general' => \V::t('Settings'),
    'inbound' => \V::t('Inbound mail'),
    'api' => \V::t('REST API'),
    'guests' => \V::t('Guest links'),
    'usage' => \V::t('Usage'),
    'services' => \V::t('Services'),
    'mcpservers' => \V::t('MCP servers'),
    'oauthapps' => \V::t('OAuth apps')
];
$items = [];
foreach($tabs as $t)
    $items[$t] = [ 'label' => $labels[$t], 'href' => \V::app()->createUrl('/account/settings', [ '__tab' => $t ]) ];
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Account settings') ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <div class="d-flex align-items-center w-100 align-items-top">
	<h5 class="mb-0"><i class="bi bi-house-gear"></i> <?= \V::app()->html->escape((string)$account->name !== '' ? (string)$account->name : \V::t('Account settings')) ?></h5>
	<div class="flex-fill"></div>
    </div>
    <?= (new \sys\html\Nav([ 'items' => $items, 'active' => $tab ]))->render() ?>
    <?php require(dirname(__FILE__) . '/_' . $tab . '.php'); ?>
</div>
