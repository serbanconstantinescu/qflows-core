<?php
//Import, step 3 (ProjectController::import): what was done (util\Transfer::apply), what was not and why; workflows come as drafts
$this->pageTitle = \V::t('Imported: {:name}', [ 'name' => $project->name ]);
$settingsUrl = \V::app()->createUrl('/project/settings', [ 'id' => $project->_id, '__tab' => 'transfer' ]);
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => $project->schema['icon']->display() . ' ' . \V::app()->html->escape((string)$project->name), 'href' => $settingsUrl ],
	[ 'label' => \V::t('Import') ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <h5 class="mb-3"><?= \V::t('Imported {:name}', [ 'name' => \V::app()->html->escape((string)$meta['name']) ]) ?></h5>

    <?php if ($result['done']): ?>
    <ul class="list-unstyled mb-3">
	<?php foreach($result['done'] as $line): ?>
	<li class="mb-1"><i class="bi bi-check2 text-success me-2"></i><?= \V::app()->html->escape($line) ?></li>
	<?php endforeach; ?>
    </ul>
    <?php else: ?>
    <div class="alert alert-info"><?= \V::t('Nothing was imported.') ?></div>
    <?php endif; ?>

    <?php if ($result['warnings']): ?>
    <div class="alert alert-warning py-2 small">
	<?php foreach($result['warnings'] as $w): ?>
	<div><i class="bi bi-exclamation-triangle me-2"></i><?= \V::app()->html->escape($w) ?></div>
	<?php endforeach; ?>
    </div>
    <?php endif; ?>

    <p class="small text-body-secondary"><?= \V::t('Imported workflows are drafts: check them in the designer and publish them. Credentials imported without their secrets need them entered (menu: Credentials & variables).') ?></p>
    <a class="btn btn-sm btn-secondary" href="<?= $settingsUrl ?>"><?= \V::t('Back to Export / import') ?></a>
</div>
