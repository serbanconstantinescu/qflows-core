<?php
$this->pageTitle = (string)$task->title;
//CLD: 2026-12-12T12:00:00+02:00: the message scrolls in its own box (at most half the window), the form and buttons below it; the rest scrolls in .main-body (a long form); the title h5, the body p-4, as on the other pages
//the header: Expand sidebar (while it is collapsed), the breadcrumbs
$header = \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('My tasks'), 'href' => '/task/list' ],
	[ 'label' => \V::app()->html->escape((string)$task->title) ],
    ]]))->render(),
]);
$tpl = '
{:header}
<div class="main-body">
<div class="p-4" style="max-width: 900px">
    <div class="card shadow-sm"><div class="card-body">
	<h5 class="mb-2">{:title}</h5>
	{:instructions}
	{:content}
    </div></div>
</div>
</div>
';
if ($task->state !== 'open' || $expired) {
    $content = \util\VString::insert('<div class="alert {:class} mb-0">{:text}</div>', [
	'class' => $task->state === 'done' ? 'alert-success' : 'alert-secondary',
	'text' => $task->state === 'done' ? \V::t('This task was completed.') : \V::t('This task is no longer open.'),
    ]);
} else {
    $form = \util\SmartForm::normalize($task->form ?? []);
    $url = '/task/' . (string)$task->_id;
    $submitLabel = (string)($task->submitLabel ?: \V::t('Complete'));
    $content = $this->renderFile('/views/form/_fill', compact('form', 'url', 'submitLabel'));
}
echo \util\VString::insert($tpl, [
    'header' => $header,
    'title' => \V::app()->html->escape((string)$task->title),
    'instructions' => trim((string)$task->instructions) !== ''
	? \util\VString::insert('<div class="mb-3 overflow-y-auto" style="white-space: pre-line; overflow-wrap: anywhere; max-height: 50vh" tabindex="0">{:text}</div>', [ 'text' => \V::app()->html->escape($task->instructions) ])
	: '',
    'content' => $content,
]);
