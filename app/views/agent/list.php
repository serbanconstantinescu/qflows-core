<?php
//CLD: 2026-12-12T12:00:00+02:00: the page heading as on the other pages (Overview, Data Tables): h5 without an icon, the body p-4

//the agents the user may talk to (AgentController::list); the header: Expand sidebar (while it is collapsed), the breadcrumbs

$this->pageTitle = \V::t('Agents');
$header = \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Agents') ],
    ]]))->render(),
]);
echo $header;
echo \util\VString::insert('<div class="main-body p-4"><div class="d-flex align-items-center mb-3"><h5 class="mb-0 flex-fill">{:title}</h5>{:all}</div>', [
    'title' => \V::t('Agents'),
    'all' => \V::app()->user->can('Account::update') ? '<a class="btn btn-sm btn-outline-secondary" href="/agent/conversations"><i class="bi bi-chat-left-text me-1"></i>' . \V::t('All conversations') . '</a>' : '',
]);
if (!$agents) {
    echo (new \sys\html\EmptyState([
	'icon' => 'bi-robot',
	'text' => \V::t('Agents are workflows you can chat with. To make one, start a workflow with a Chat trigger and publish it.'),
	'buttons' => \V::app()->user->can('Workflow::create') ? [ [ 'label' => \V::t('New workflow'), 'icon' => 'bi-diagram-3', 'href' => '/workflow/create', 'post' => true ] ] : [],
    ]))->render(), '</div>';
    return;
}
$rowTpl = '
<a class="list-group-item list-group-item-action d-flex align-items-center gap-2" href="/agent/{:token}">
    <i class="bi bi-chat-dots text-primary"></i>
    <span class="flex-fill">{:title}<span class="text-muted small ms-2">{:where}</span>{:description}</span>
</a>
';
echo "<div class='list-group'>";
foreach($agents as $wf) {
    //the published Chat trigger: Workflow.live_trigger
    $description = trim((string)($wf->live_trigger['data']['description'] ?? ''));
    $title = trim((string)$wf->live_trigger['title']);
    echo \util\VString::insert($rowTpl, [
	'token' => \V::app()->html->escape($wf->live_trigger['token']),
	'title' => \V::app()->html->escape($title !== '' && $title !== 'Chat' ? $title : (string)$wf->name),
	'where' => \V::app()->html->escape(trim(($projects[(string)$wf->project] ?? '') . ' / ' . $wf->name, ' /')),
	'description' => $description !== '' ? \util\VString::insert('<div class="small text-muted">{:v}</div>', [ 'v' => \V::app()->html->escape($description) ]) : '',
    ]);
}
echo "</div></div>";
