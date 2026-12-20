<?php
//CLD: 2026-12-12T12:00:00+02:00: in the app the body p-4, as on the other pages (Overview, Data Tables); the card title stays h4
//the page of a Form trigger (FormController::open): its title and the form; in the app ($inApp: a member, the app's layout) under the header (Expand sidebar while it is
//collapsed, the breadcrumbs), else alone (the form layout: no sidebar)
$this->pageTitle = $title;
$header = $inApp ? \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Forms'), 'href' => '/form/list' ],
	[ 'label' => \V::app()->html->escape($title) ],
    ]]))->render(),
]) : '';
$tpl = $inApp ? '{:header}<div class="main-body p-4"><div class="card shadow-sm" style="max-width: 860px"><div class="card-body"><h4 class="mb-3">{:title}</h4>{:form}</div></div></div>'
    : '<div class="card shadow-sm"><div class="card-body"><h4 class="mb-3">{:title}</h4>{:form}</div></div>';
echo \util\VString::insert($tpl, [
    'header' => $header,
    'title' => \V::app()->html->escape($title),
    'form' => $this->renderFile('/views/form/_fill', compact('form', 'url', 'submitLabel')),
]);
