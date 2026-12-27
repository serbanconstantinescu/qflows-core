<?php
//CLD: 2026-12-27T12:00:00+02:00: a Human task's page for a guest (GuestController::open): $task, $open (it can be completed), $account, $url; the form layout: no sidebar
$this->pageTitle = (string)$task->title;
$form = \util\SmartForm::normalize($task->form ?? []);
$submitLabel = (string)($task->submitLabel ?: \V::t('Complete'));
$instructions = trim((string)$task->instructions);
$from = (string)$account->name ?: (string)$account->hostname;
?>
<div class="card shadow-sm"><div class="card-body">
    <h4 class="mb-1"><?= \V::app()->html->escape((string)$task->title) ?></h4>
    <div class="text-muted small mb-3"><?= \V::app()->html->escape($from) ?></div>
    <?php if (!$open): ?>
	<div class="alert <?= $task->state === 'done' ? 'alert-success' : 'alert-secondary' ?> mb-0"><?= $task->state === 'done' ? \V::t('This task was completed.') : \V::t('This task is no longer open.') ?></div>
    <?php else: ?>
	<?php if ($instructions !== ''): ?>
	    <div class="mb-3" style="white-space: pre-line; overflow-wrap: anywhere"><?= \V::app()->html->escape($instructions) ?></div>
	<?php endif; ?>
	<?= $this->renderFile('/views/form/_fill', compact('form', 'url', 'submitLabel')) ?>
    <?php endif; ?>
</div></div>
