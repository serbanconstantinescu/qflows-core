<?php
$this->pageTitle = \V::t('Overview');

//the placeholder figures ($dashboardCfg, all 0) are replaced by the dashboard (app.Overview, SiteController::overview)
\V::app()->cs->addPageScript("new app.Overview(document.getElementById('qflows-overview'), { url: '/site/overview' });");
?>

<div class="main-header py-2 px-3">
    <?php //shown when the sidebar is kept collapsed (User prefs sidebar_collapsed) ?>
    <a href="#" class="btn-expand-sidebar<?= empty(\V::app()->var('rt.prefs')['sidebar_collapsed']) ? ' d-none' : '' ?>" title="<?= \V::app()->html->escape(\V::t('Expand sidebar')) ?>">
	<i class="bi bi-layout-sidebar-inset"></i>
    </a>

    <!-- breadcrumbs -->
    <nav aria-label="<?= \V::app()->html->escape(\V::t('breadcrumb')) ?>">
	<ol class="breadcrumb mb-0">
	    <li class="breadcrumb-item active" aria-current="page"><?= \V::t('Project Home') ?></li>
	</ol>
    </nav>
    <div class="spacer"></div>
    <!-- right menu here -->
</div>

<div class="main-body p-4">
    <!-- page header -->
    <div class="d-flex align-items-center w-100 align-items-top mb-3">
	<div>
	    <h5><?= \V::t('Overview') ?></h5>
	    <?php //how the project's workflows run ?>
	    <span class="text-muted"><?= \V::t('How this project\'s workflows run') ?></span>
	</div>
	<div class="flex-fill"></div>
    </div>

    <?php //the dashboard (public_html/js/app.overview.js); chart colors as tokens: blue = completed, red = error (validated for color vision
    //deficiency on the light / dark card surface), recessive grid, text in the text tokens ?>
    <style>
    .qflows-overview {
	--ov-completed: #2a78d6;
	--ov-error: #e34948;
	--ov-surface: var(--bs-body-bg);
	--ov-grid: #e7e6e2;
	--ov-text: var(--bs-body-color);
	--ov-muted: var(--bs-secondary-color);
    }
    [data-bs-theme=dark] .qflows-overview {
	--ov-completed: #3987e5;
	--ov-error: #e66767;
	--ov-grid: #343a40;
    }
    .qflows-overview .ov-num { font-variant-numeric: tabular-nums; }
    .qflows-overview .ov-spark { vertical-align: middle; }
    .qflows-overview .ov-periods .btn:not(.active), .qflows-overview .ov-refresh { color: var(--bs-body-color); }
    </style>
    <div class="qflows-overview" id="qflows-overview"></div>
</div>
