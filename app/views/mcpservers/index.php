<?php
/*
    the installation's MCP servers, the MultiTenant plugin's super-admins' page (McpserversController::index): $servers, $open (_table.php)
*/
$this->pageTitle = 'MCP servers';
$enabled = null;
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [ [ 'label' => 'Home', 'href' => '/site/index' ], [ 'label' => 'MCP servers' ] ] ]))->render() ?>
</div>

<div class="main-body p-4">
    <?php require(dirname(__FILE__) . '/_table.php'); ?>
</div>
