<?php
//CLD: 2026-12-12T12:00:00+02:00: the page heading as on the other pages (Overview, Data Tables): h5 without an icon, the body p-4

//the published forms of the current project (FormController::list); the header: Expand sidebar (while it is collapsed), the breadcrumbs

$this->pageTitle = \V::t('Forms');
$header = \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Forms') ],
    ]]))->render(),
]);
echo $header;
echo \util\VString::insert("<div class='main-body p-4'><h5 class='mb-3'>{:title}</h5>", [ 'title' => \V::t('Forms') ]);
if (!$forms) {
    echo (new \sys\html\EmptyState([
	'icon' => 'bi-ui-checks',
	'text' => \V::t('Forms start workflows: people fill them in here or on a public page. To make one, start a workflow with a Form trigger and publish it.'),
	'buttons' => \V::app()->user->can('Workflow::create') ? [ [ 'label' => \V::t('New workflow'), 'icon' => 'bi-diagram-3', 'href' => '/workflow/create', 'post' => true ] ] : [],
    ]))->render(), '</div>';
    return;
}
$rowTpl = '
<a class="list-group-item list-group-item-action d-flex align-items-center gap-2" href="/form/{:token}">
    <i class="bi bi-ui-checks text-primary"></i>
    <span class="flex-fill">{:title}<span class="text-muted small ms-2">{:where}</span></span>
    {:notPublished}<span class="badge {:accessClass}">{:access}</span>
</a>
';
echo "<div class='list-group'>";
foreach($forms as $wf) {
    //the published Form trigger: Workflow.live_trigger (its access in its data)
    $public = ($wf->live_trigger['data']['access'] ?? 'members') === 'public';
    echo \util\VString::insert($rowTpl, [
	'token' => \V::app()->html->escape($wf->live_trigger['token']),
	'title' => \V::app()->html->escape($wf->live_trigger['title'] ?: \V::t('Form')),
	'where' => \V::app()->html->escape(trim(($projects[(string)$wf->project] ?? '') . ' / ' . $wf->name, ' /')),
	'notPublished' => $wf->status !== \models\Workflow::PUBLISHED ? '<span class="badge text-bg-secondary">' . \V::t('not published') . '</span>' : '',
	'accessClass' => $public ? 'text-bg-warning' : 'text-bg-light border',
	'access' => $public ? \V::t('anyone with the link') : \V::t('members'),
    ]);
}
echo "</div></div>";
