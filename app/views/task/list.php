<?php
$this->pageTitle = \V::t('My tasks');
//CLD: 2026-11-28T10:00:00Z: loaded again when a task is created, completed, expires or is cancelled (app.live: tasks::changed); the page's element stays (its handler with it)
\V::app()->cs->addPageScript("
(() => {
    const page = document.getElementById('task-list-page');
    app.live.on(page, 'tasks::changed live::resync', () => {
	fetch('/task/list', { credentials: 'same-origin', headers: { 'X-PJAX': 'true', 'X-Requested-With': 'XMLHttpRequest' } })
	    .then((r) => r.ok ? r.json() : null)
	    .then((data) => {
		const fresh = data && typeof data.content === 'string' ? new DOMParser().parseFromString(data.content, 'text/html').getElementById('task-list-page') : null;
		if (fresh && page.isConnected)
		    page.innerHTML = fresh.innerHTML;
	    })
	    .catch(() => {});
    });
})();
");
//CLD: 2026-12-12T12:00:00+02:00: .main-body scrolls (the page itself does not): a long list can be read to its end; the heading as on the other pages (h5 without an icon, the body p-4)
$header = \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('My tasks') ],
    ]]))->render(),
]);
//the header (Expand sidebar while it is collapsed, the breadcrumbs) stays outside the part loaded again
echo $header;
echo \util\VString::insert("<div class='main-body p-4' id='task-list-page'><h5 class='mb-3'>{:title}</h5>", [ 'title' => \V::t('My tasks') ]);
if (!$tasks) {
    echo \util\VString::insert("<div class='text-muted'>{:text}</div></div>", [ 'text' => \V::t('No open tasks for you.') ]);
    return;
}
$rowTpl = '
<a class="list-group-item list-group-item-action d-flex align-items-center gap-2" href="/task/{:id}">
    <i class="bi bi-person-check text-primary"></i>
    <span class="flex-fill">{:title}<span class="text-muted small ms-2">{:where}</span></span>
    {:due}{:created}
</a>
';
echo "<div class='list-group'>";
foreach($tasks as $t) {
    //CLD: 2026-12-22T22:45:00Z: relative times (the exact one on hover), overdue in red
    $created = \util\Format::timeagoHtml($t->created_at ?? null);
    $due = \util\Format::timeagoHtml($t->due_at);
    $overdue = $due !== '' && \util\Format::toDateTime($t->due_at)->getTimestamp() <= time();
    echo \util\VString::insert($rowTpl, [
	'id' => \V::app()->html->escape((string)$t->_id),
	'title' => \V::app()->html->escape((string)$t->title),
	'where' => \V::app()->html->escape(trim(($projects[(string)$t->project] ?? '') . ' / ' . ($names[(string)$t->wf] ?? ''), ' /')),
	'due' => $due !== '' ? '<span class="badge ' . ($overdue ? 'text-bg-danger' : 'text-bg-warning') . '">' . ($overdue ? \V::t('overdue: {:date}', [ 'date' => $due ]) : \V::t('due {:date}', [ 'date' => $due ])) . '</span>' : '',
	'created' => $created !== '' ? \util\VString::insert('<span class="text-muted small">{:v}</span>', [ 'v' => \V::t('created {:date}', [ 'date' => $created ]) ]) : '',
    ]);
}
echo "</div></div>";
