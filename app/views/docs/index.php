<?php
//one page of the documentation (DocsController::index): the page, "On this page" (its h2 / h3; wide screens), previous / next;
//CLD: 2026-11-16T17:00:00+02:00: the contents are in the sidebar's Documentation view (DocsController::nav)

$section = $current['section'];
$page = $current['page'];
$child = $current['child'];
$shown = $child ?? $page;
$this->pageTitle = \V::t('{:page} - Documentation', [ 'page' => $shown['title'] ?? '' ]);

//the breadcrumbs: Documentation, the section, the page (when a child page is shown), the page shown
$crumbs = [
    [ 'label' => \V::t('Home'), 'href' => '/site/index' ],
    [ 'label' => \V::t('Documentation'), 'href' => \V::app()->createUrl('/docs/index') ],
    [ 'label' => \V::app()->html->escape($section['title']), 'href' => \controllers\DocsController::pageUrl($section) ],
];
if ($child)
    $crumbs[] = [ 'label' => \V::app()->html->escape($page['title']), 'href' => \controllers\DocsController::pageUrl($section, $page) ];
$crumbs[] = [ 'label' => \V::app()->html->escape($shown['title']) ];
?>
<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => $crumbs ]))->render() ?>
</div>

<div class="main-body p-3 p-lg-4">
    <div class="row g-4">

	<!-- the page -->
	<div class="col-xl-10">
	    <article style="max-width: 860px">
		<h1 class="h3 mb-2"><?= \V::app()->html->escape($shown['title']) ?></h1>
		<?php if (!empty($shown['summary'])): ?>
		<p class="lead fs-6 text-body-secondary"><?= \V::app()->html->escape($shown['summary']) ?></p>
		<?php endif; ?>

		<?php if (!$child && !empty($page['pages'])): ?>
		<ul>
		    <?php foreach ($page['pages'] as $ch): ?>
		    <li><a href="<?= \V::app()->html->escape(\controllers\DocsController::pageUrl($section, $page, $ch)) ?>"><?= \V::app()->html->escape($ch['title']) ?></a></li>
		    <?php endforeach; ?>
		</ul>
		<?php endif; ?>

		<!-- the page's own HTML (app/data/docs.json, written by the docs site's editor: its links and headings prepared by the controller) -->
		<?php //.docs-content (the theme's page typography: headings, code, tables, callouts; _docs.scss) ?>
		<div class="docs-content">
		    <?= $html ?>
		</div>

		<nav class="d-flex justify-content-between gap-3 border-top mt-5 pt-3">
		    <div>
			<?php if ($prev): ?>
			<a href="<?= \V::app()->html->escape(\controllers\DocsController::pageUrl($prev['section'], $prev['page'], $prev['child'])) ?>" class="text-decoration-none">
			    <small class="d-block text-body-secondary"><?= \V::t('Previous') ?></small><i class="bi bi-arrow-left"></i> <?= \V::app()->html->escape(($prev['child'] ?? $prev['page'])['title']) ?>
			</a>
			<?php endif; ?>
		    </div>
		    <div class="text-end">
			<?php if ($next): ?>
			<a href="<?= \V::app()->html->escape(\controllers\DocsController::pageUrl($next['section'], $next['page'], $next['child'])) ?>" class="text-decoration-none">
			    <small class="d-block text-body-secondary"><?= \V::t('Next') ?></small><?= \V::app()->html->escape(($next['child'] ?? $next['page'])['title']) ?> <i class="bi bi-arrow-right"></i>
			</a>
			<?php endif; ?>
		    </div>
		</nav>
		<?php if ($updated !== ''): ?>
		<p class="small text-body-secondary mt-3"><?= \V::t('Updated {:date}', [ 'date' => \V::app()->html->escape(substr($updated, 0, 10)) ]) ?></p>
		<?php endif; ?>
	    </article>
	</div>

	<!-- on this page: wide screens -->
	<?php if ($toc): ?>
	<div class="col-xl-2 d-none d-xl-block">
	    <nav class="small sticky-top" style="top: 1rem">
		<div class="fw-semibold mb-2"><?= \V::t('On this page') ?></div>
		<ul class="list-unstyled">
		    <?php foreach ($toc as [ $level, $id, $text ]): ?>
		    <li class="<?= $level === 3 ? 'ms-3' : '' ?>"><a href="#<?= \V::app()->html->escape($id) ?>" class="d-block py-1 text-decoration-none text-body-secondary"><?= \V::app()->html->escape($text) ?></a></li>
		    <?php endforeach; ?>
		</ul>
	    </nav>
	</div>
	<?php endif; ?>
    </div>
</div>
