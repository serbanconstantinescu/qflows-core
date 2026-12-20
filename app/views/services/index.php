<?php
/*
    the installation's services (ServicesController::index):
    $services, each with its `status` (util\Services::status); start / stop / restart (ServicesController::control)
*/
$this->pageTitle = \V::t('Services');
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [ [ 'label' => \V::t('Home'), 'href' => '/site/index' ], [ 'label' => \V::t('Services') ] ] ]))->render() ?>
</div>

<div class="main-body p-4">
    <?php require(dirname(__FILE__) . '/_table.php'); ?>
</div>
