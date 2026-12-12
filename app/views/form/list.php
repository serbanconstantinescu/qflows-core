<?php
//CLD: 2026-12-12T12:00:00+02:00: the page heading as on the other pages (Overview, Data Tables): h5 without an icon, the body p-4

//the published forms of the current project (FormController::list); the header: Expand sidebar (while it is collapsed), the breadcrumbs

$this->pageTitle = 'Forms';
$header = \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => 'Home', 'href' => '/site/index' ],
	[ 'label' => 'Forms' ],
    ]]))->render(),
]);
echo $header;
echo "<div class='main-body p-4'><h5 class='mb-3'>Forms</h5>";
if (!$forms) {
    echo "<div class='text-muted'>No published forms: add a Form trigger to a workflow and publish it.</div></div>";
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
	'title' => \V::app()->html->escape($wf->live_trigger['title'] ?: 'Form'),
	'where' => \V::app()->html->escape(trim(($projects[(string)$wf->project] ?? '') . ' / ' . $wf->name, ' /')),
	'notPublished' => $wf->status !== \models\Workflow::PUBLISHED ? '<span class="badge text-bg-secondary">not published</span>' : '',
	'accessClass' => $public ? 'text-bg-warning' : 'text-bg-light border',
	'access' => $public ? 'anyone with the link' : 'members',
    ]);
}
echo "</div></div>";
