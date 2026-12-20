<?php // a workflow of the sidebar's list (layouts/main_aside.php: $wf, one of its $workflows; $canOrderWf: no native drag of the link, app.js moves it) ?>
<li class="nav-item d-flex align-items-center" data-id="<?= \V::app()->html->escape($wf['id']) ?>">
    <a href="<?= \V::app()->html->escape($wf['url']) ?>" class="nav-link flex-fill text-truncate"<?php if ($canOrderWf): ?> draggable="false"<?php endif; ?>><?= $wf['label'] ?><?php if ($wf['published']): ?> <i class="bi bi-circle-fill text-success ms-1" style="font-size: .45rem; vertical-align: middle" title="<?= \V::t('Published') ?>"></i><?php endif; ?></a>
    <?php if ($wf['actions']): ?>
    <?php // the menu opens fixed (popper strategy), so the scrolling list does not clip it ?>
    <div class="dropdown flex-shrink-0 sidebar-item-menu">
	<a href="#" class="px-2 py-1 d-block text-body-secondary" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" title="<?= \V::t('Actions') ?>"><i class="bi bi-three-dots-vertical small"></i></a>
	<ul class="dropdown-menu dropdown-menu-end py-0 bg-white">
	    <?php foreach ($wf['actions'] as $action): ?>
	    <a class="dropdown-item px-2<?= $action['danger'] ? ' text-danger' : '' ?>" href="<?= \V::app()->html->escape($action['href']) ?>"<?php if ($action['post']): ?> data-method="post"<?php endif; ?><?php if ($action['confirm'] !== ''): ?> data-confirm="<?= \V::app()->html->escape($action['confirm']) ?>"<?php endif; ?>><i class="bi <?= $action['icon'] ?> me-2"></i><?= \V::app()->html->escape($action['label']) ?></a>
	    <?php endforeach; ?>
	</ul>
    </div>
    <?php endif; ?>
</li>
