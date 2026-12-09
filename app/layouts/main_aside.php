<?php
$user = \V::app()->user;
$crtProject = \V::app()->om->findById('Project', $user->crtProject);
$crtAccount = \V::app()->var('rt.account');
$projectLabel = $crtProject->schema['icon']->display() . ' ' . $crtProject->schema['name']->display();

//the other projects of the person (the header's dropdown)
$otherProjects = [];
foreach (\V::app()->om->find('Project', [ 'aid' => $crtAccount->_id, '$or' => [ [ 'owner' => $user->_id ], [ 'members.' . $user->_id => [ '$ne' => null ] ] ] ]) as $p) {
    if ($p->_id != $crtProject->_id)
	$otherProjects[] = [
	    'label' => $p->schema['icon']->display() . ' ' . $p->schema['name']->display(),
	    'url' => \V::app()->createUrl('/site/switch_project', [ 'id' => $p->_id ]),
	];
}
$canUpdateProject = $user->can('Project::update', [ 'object' => $crtProject ]);
$canCreateProject = $user->can('Project::create');
$canCreateWf = $user->can('Workflow::create');

//CLD: 2026-12-09T14:00:00Z: the New menu above Overview: a chat (a new conversation with the Assistant), a workflow, a project, each for who may create it
$newMenu = array_filter([
    [ 'icon' => 'bi-stars', 'label' => 'Chat', 'url' => '/conversation/index', 'post' => false ],
    $canCreateWf ? [ 'icon' => 'bi-diagram-3', 'label' => 'Workflow', 'url' => '/workflow/create', 'post' => true ] : null,
    $canCreateProject ? [ 'icon' => 'bi-folder2', 'label' => 'Project', 'url' => '/project/create', 'post' => true ] : null,
]);

//CLD: 2026-11-28T10:00:00Z: the My tasks badge (qf-tasks-badge) is kept up to date by app.live (tasks::changed)
$openTasks = count(\models\wf\WfTask::openFor($user, $crtProject->aid, null));

//CLD: 2026-12-09T14:00:00Z: Agents with a robot icon (bi-chat-dots was the chats'); the Assistant is a heading of its own, with the person's conversations (below)
$topMenu = [
    [ 'icon' => 'bi-speedometer', 'label' => \V::t('Overview'), 'url' => '/site/index' ],
    [ 'icon' => 'bi-ui-checks', 'label' => 'Forms', 'url' => '/form/list' ],
    [ 'icon' => 'bi-robot', 'label' => 'Agents', 'url' => '/agent/list' ],
    [ 'icon' => 'bi-person-check', 'label' => 'My tasks', 'url' => '/task/list', 'badge' => $openTasks ],
];

//the project's workspace; the MCP server link (its tokens) when the project's MCP server is on (Account::mcpEnabled)
$workspaceMenu = array_filter([
    $user->can('Credential::list') ? [ 'icon' => 'bi-key', 'label' => 'Credentials & variables', 'url' => '/credential/list' ] : null,
    $user->can('DataTable::list') ? [ 'icon' => 'bi-table', 'label' => 'Data Tables', 'url' => '/datatable/list' ] : null,
    $user->can('KnowledgeBase::list') ? [ 'icon' => 'bi-journal-bookmark', 'label' => 'Knowledge bases', 'url' => '/knowledge/list' ] : null,
    $user->can('File::list') ? [ 'icon' => 'bi-files', 'label' => 'Files', 'url' => '/file/list' ] : null,
    $crtAccount->mcpEnabled($crtProject->_id) && $user->can('McpToken::list') ? [ 'icon' => 'bi-plug', 'label' => 'MCP server', 'url' => '/token/list' ] : null,
]);

//the project's workflows
$wfTemplate = \V::app()->om->create('Workflow', [ 'aid' => $crtProject->aid, 'project' => $crtProject->_id ]);
$canReadWf = $user->can('Workflow::read');
$wfs = $canReadWf ? iterator_to_array(\V::app()->om->find('Workflow', [ 'project' => $crtProject->_id ]), false) : [];
//CLD: 2026-11-27T15:00:00+02:00: in the project's order (workflow_order: a name dragged up or down, app.js; WorkflowController::order), the others after them as created;
//who can change the project's workflows (Workflow::update) can drag (the list's data-order-url)
$rank = array_flip(array_map('strval', iterator_to_array($crtProject->workflow_order ?? [], false)));
usort($wfs, fn($a, $b) => [ $rank[(string)$a->_id] ?? PHP_INT_MAX, (string)$a->_id ] <=> [ $rank[(string)$b->_id] ?? PHP_INT_MAX, (string)$b->_id ]);
$canOrderWf = $canReadWf && count($wfs) > 1 && $user->can('Workflow::update', [ 'object' => $wfTemplate ]);
//CLD: 2026-11-11T12:00:00+02:00: Duplicate in each workflow's menu: Workflow::create in this project, as the designer's $canDuplicate
$canDuplicateWf = $user->can('Workflow::create', [ 'object' => $wfTemplate ]);

//CLD: 2026-11-20T12:00:00+02:00: a menu (three dots) per workflow: Edit (icon and name, the designer's gear dialog), Publish (the designer's Publish dialog: shown when
//not published, or the draft changed since), Unpublish (published), Share (not in a personal project), Move (as Delete: it leaves this project), Duplicate (the saved
//draft), Delete; each with its permission (as the designer's status menu), with the designer's confirmations; none allowed: no menu
$workflows = [];
foreach ($wfs as $w) {
    $published = $w->status === \models\Workflow::PUBLISHED;
    $canPublish = $user->can('Workflow::publish', [ 'object' => $w ]);
    $active = $canPublish && $published ? $w->publishedVersion() : null;
    $canDelete = $user->can('Workflow::delete', [ 'object' => $w ]);
    $actions = [
	$user->can('Workflow::update', [ 'object' => $w ]) ? [ 'icon' => 'bi-pencil', 'label' => 'Edit…', 'href' => '/workflow/update_name' ] : null,
	$canPublish && (!$published || !$active || !$w->draftMatches($active)) ? [ 'icon' => 'bi-broadcast', 'label' => 'Publish…', 'href' => '/workflow/publish' ] : null,
	$canPublish && $published ? [ 'icon' => 'bi-pause-circle', 'label' => 'Unpublish', 'href' => '/workflow/unpublish', 'post' => true, 'confirm' => 'Unpublish: its trigger stops starting runs?' ] : null,
	!$crtProject->personal && $user->can('Workflow::share', [ 'object' => $w ]) ? [ 'icon' => 'bi-share', 'label' => 'Share…', 'href' => '/share/manage', 'object' => true ] : null,
	$canDelete ? [ 'icon' => 'bi-folder-symlink', 'label' => 'Move to project…', 'href' => '/share/move', 'object' => true ] : null,
	$canDuplicateWf ? [ 'icon' => 'bi-copy', 'label' => 'Duplicate', 'href' => '/workflow/duplicate', 'post' => true, 'confirm' => 'Create a new workflow from the saved draft?' ] : null,
	$canDelete ? [ 'icon' => 'bi-trash', 'label' => 'Delete', 'href' => '/workflow/delete', 'post' => true, 'danger' => true, 'confirm' => 'Delete this workflow with all its versions and executions? This cannot be undone.' ] : null,
    ];
    $workflows[] = [
	'id' => (string)$w->_id,
	'url' => \V::app()->createUrl('/workflow/index', [ 'id' => $w->_id ]),
	'label' => $w->schema['icon']->display() . ' ' . $w->schema['name']->display(),
	'published' => $published,
	'actions' => array_map(fn($a) => [
	    'href' => \V::app()->createUrl($a['href'], empty($a['object']) ? [ 'id' => $w->_id ] : [ 'object' => 'Workflow', 'id' => $w->_id ]),
	    'post' => !empty($a['post']),
	    'danger' => !empty($a['danger']),
	    'confirm' => $a['confirm'] ?? '',
	] + $a, array_values(array_filter($actions))),
    ];
}

//the workflows other projects share with this one: what they offer, in a dialog (WorkflowController::shared)
$sharedWfs = array_filter(iterator_to_array(\V::app()->om->find('Workflow', [ 'aid' => $crtProject->aid, 'shares.project' => $crtProject->_id ], [ 'sort' => [ 'name' => 1 ] ]), false),
    fn($w) => $user->can('Workflow::viewShared', [ 'object' => $w ]));
$sourceProjects = [];
if ($sharedWfs)
    foreach (\V::app()->om->find('Project', [ '_id' => [ '$in' => array_values(array_map(fn($w) => $w->project, $sharedWfs)) ] ]) as $p)
	$sourceProjects[(string)$p->_id] = (string)$p;
$sharedWorkflows = array_map(fn($w) => [
    'url' => \V::app()->createUrl('/workflow/shared', [ 'id' => $w->_id ]),
    'title' => 'From project ' . ($sourceProjects[(string)$w->project] ?? ''),
    'name' => (string)$w->name,
], array_values($sharedWfs));

//CLD: 2026-12-09T14:00:00Z: the person's conversations with the Assistant in this project (private: AssistantConversation::listFor), the latest first: the first
//$chatsShown, the others (up to its LIST_LIMIT) behind Show all; each with Delete (app.js: .qf-chat-remove)
$chatsShown = 10;
$chats = [];
foreach (\models\assistant\AssistantConversation::listFor($crtAccount->_id, $crtProject->_id, $user->_id) as $i => $c)
    $chats[] = [
	'id' => (string)$c['_id'],
	'url' => \V::app()->createUrl('/conversation/index', [ 'conversation' => $c['_id'] ]),
	'title' => (string)($c['title'] ?? '') !== '' ? (string)$c['title'] : 'A conversation',
	'more' => $i >= $chatsShown,
    ];
$chatsMore = max(0, count($chats) - $chatsShown);

//the Settings view; the plugins add theirs (layout:settings-menu), the system logs after them
$settingsMenu = array_filter([
    [ 'icon' => 'bi-person-circle', 'label' => 'Personal', 'url' => '/user/profile' ],
    \V::app()->auth->getUserRole()->getPermissionScope('User::read') === 'global' ? [ 'icon' => 'bi-person-vcard', 'label' => 'Users', 'url' => '/user/list' ] : null,
    $user->can('Role::list') ? [ 'icon' => 'bi-person-lines-fill', 'label' => 'Roles', 'url' => '/role/list' ] : null,
    $user->can('Account::update') || $user->can('Account::usage') ? [ 'icon' => 'bi-house-gear', 'label' => 'Account settings', 'url' => '/account/settings' ] : null,
    ...($user->can('Account::update') ? [
	[ 'icon' => 'bi-stars', 'label' => 'Assistant', 'url' => '/assistant/settings' ],
	[ 'icon' => 'bi-journal-bookmark', 'label' => 'Knowledge bases', 'url' => '/knowledge/settings' ],
	[ 'icon' => 'bi-diagram-3', 'label' => 'LDAP sign-in', 'url' => '/ldap/settings' ],
	[ 'icon' => 'bi-shield-lock', 'label' => 'SAML single sign-on', 'url' => '/saml/settings' ],
    ] : []),
    //the installation's services and MCP servers (util\mcp\Servers: mcp.json): only with the MultiTenant plugin, its super-admins' pages; without it tabs of the account's settings
    ...(\util\Services::adminPlugin() && \util\Services::allowed() ? [
	[ 'icon' => 'bi-gear-wide-connected', 'label' => 'Services', 'url' => '/services/index' ],
	[ 'icon' => 'bi-plug', 'label' => 'MCP servers', 'url' => '/mcpservers/index' ],
    ] : []),
]);
$logsMenu = array_filter([
    $user->can('AuditLog::list', [ 'object' => \V::app()->om->create('AuditLog', [ 'aid' => $crtAccount->_id, 'project' => null ]) ]) ? [ 'icon' => 'bi-journal-text', 'label' => 'System audit log', 'url' => '/audit/list?scope=system' ] : null,
    $user->can('ExecutionLog::list', [ 'object' => \V::app()->om->create('ExecutionLog', [ 'aid' => $crtAccount->_id, 'project' => null ]) ]) ? [ 'icon' => 'bi-activity', 'label' => 'System execution log', 'url' => '/audit/list?log=execution&scope=system' ] : null,
]);

$roleName = (string)\V::app()->om->findById('Role', $user->role)->name;

\V::app()->cs->addPageScript("app.sidebar.highlight();");
?>

<!-- header -->
<div class="sidebar-header p-2">
    <div>
	<a href="<?= \V::app()->createUrl('/' . \V::app()->config('default.controller')) ?>" no-pjax class="d-inline text-decoration-none py-1 pe-2">
	    <img src="/img/app-logo.svg" style="height:1rem">
	</a>
	<?php if (!$otherProjects): ?>
	<span class="py-1"><?= $projectLabel ?></span>
	<?php else: ?>
	<div class="dropdown d-inline">
	    <a href="#" class="py-1 dropdown-toggle text-decoration-none" data-bs-toggle="dropdown" aria-expanded="false"><?= $projectLabel ?></a>
	    <div class="dropdown-menu">
		<?php foreach ($otherProjects as $p): ?>
		<a href="<?= \V::app()->html->escape($p['url']) ?>" no-pjax class="dropdown-item"><?= $p['label'] ?></a>
		<?php endforeach; ?>
	    </div>
	</div>
	<?php endif; ?>
    </div>
    <div class="sidebar-header-actions">
	<?php if ($canUpdateProject): ?>
	<?php //CLD: 2026-11-20T16:00:00+02:00: a tooltip: the gear alone did not say what it opens ?>
	<a href="<?= \V::app()->createUrl('/project/settings') ?>" class="p-1" title="Project settings"><i class="bi bi-gear"></i></a>
	<?php endif; ?>

	<a href="#" class="btn-collapse-sidebar p-1" title="Collapse sidebar">
	    <i class="bi bi-layout-sidebar-inset"></i>
	</a>
    </div>
</div>

<!-- body -->
<div class="sidebar-body">
    <!-- PRIMARY VIEW -->
    <div class="sidebar-view sidebar-view-primary">

	<!-- top menu -->
	<div class="flex-shrink-0 px-2">
	    <?php //CLD: 2026-12-09T17:00:00Z: the New menu stands out: small, filled in the emphasis color (dark; light in the dark theme), the sidebar's only filled button ?>
	    <div class="dropdown mt-1 mb-2">
		<button type="button" class="btn btn-sm w-100 d-flex align-items-center dropdown-toggle" style="--bs-btn-bg: var(--bs-emphasis-color); --bs-btn-color: var(--bs-body-bg); --bs-btn-border-color: var(--bs-emphasis-color); --bs-btn-hover-bg: var(--bs-secondary-color); --bs-btn-hover-color: var(--bs-body-bg); --bs-btn-hover-border-color: var(--bs-secondary-color); --bs-btn-active-bg: var(--bs-secondary-color); --bs-btn-active-color: var(--bs-body-bg); --bs-btn-active-border-color: var(--bs-secondary-color)" id="newMenuBtn" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-plus-lg me-2"></i><span class="flex-fill text-start">New</span></button>
		<div class="dropdown-menu py-0 bg-white w-100" aria-labelledby="newMenuBtn">
		    <?php foreach ($newMenu as $item): ?>
		    <a class="dropdown-item px-2" href="<?= \V::app()->html->escape($item['url']) ?>"<?php if ($item['post']): ?> data-method="post"<?php endif; ?>><i class="bi <?= $item['icon'] ?> me-2"></i><?= \V::app()->html->escape($item['label']) ?></a>
		    <?php endforeach; ?>
		</div>
	    </div>
	    <nav class="nav flex-column d-flex min-height-0 overflow-hidden flex-fill">
		<?php foreach ($topMenu as $item): ?>
		<a href="<?= \V::app()->html->escape($item['url']) ?>" class="nav-link"><i class="bi <?= $item['icon'] ?>"></i> <?= \V::app()->html->escape($item['label']) ?><?php if (!empty($item['badge'])): ?> <span class="badge rounded-pill text-bg-primary ms-1 qf-tasks-badge"><?= $item['badge'] ?></span><?php endif; ?></a>
		<?php endforeach; ?>
	    </nav>
	</div>

	<!-- scrollable menu -->
	<div class="d-flex flex-column flex-fill min-height-0">
	    <?php //CLD: 2026-11-16T16:00:00+02:00: as the docs' sidebar: each heading (.sidebar-heading, with an icon) over its links (.sidebar-group: indented, a line on their left) ?>
	    <div class="overflow-y-auto min-height-0 px-2">
		<div class="sidebar-heading"><i class="bi bi-briefcase"></i><span>Project workspace</span></div>
		<ul class="nav flex-column sidebar-group">
		    <?php foreach ($workspaceMenu as $item): ?>
		    <li class="nav-item"><a href="<?= \V::app()->html->escape($item['url']) ?>" class="nav-link"><i class="bi <?= $item['icon'] ?>"></i> <?= \V::app()->html->escape($item['label']) ?></a></li>
		    <?php endforeach; ?>
		    <?php \V::app()->hooks->applyHook('layout:aside-project-menu', [ $crtProject ]) ?>
		</ul>

		<?php if ($canReadWf || $canCreateWf): ?>
		<div class="sidebar-heading">
		    <i class="bi bi-diagram-3"></i><span>Workflows</span>
		    <?php if ($canCreateWf): ?>
		    <a href="/workflow/create" class="ms-auto" title="New workflow" data-method="post"><i class="bi bi-plus-lg"></i></a>
		    <?php endif; ?>
		</div>
		<ul class="nav flex-column sidebar-group<?= $canOrderWf ? ' sidebar-sortable' : '' ?>"<?php if ($canOrderWf): ?> data-order-url="<?= \V::app()->createUrl('/workflow/order') ?>"<?php endif; ?>>
		    <?php foreach ($workflows as $wf): ?>
		    <?php require __DIR__ . '/_aside_workflow.php' ?>
		    <?php endforeach; ?>
		</ul>
		<?php endif; ?>

		<?php if ($sharedWorkflows): ?>
		<div class="sidebar-heading"><i class="bi bi-share"></i><span>Shared workflows</span></div>
		<ul class="nav flex-column sidebar-group">
		    <?php foreach ($sharedWorkflows as $item): ?>
		    <li class="nav-item"><a href="<?= \V::app()->html->escape($item['url']) ?>" class="nav-link text-truncate" title="<?= \V::app()->html->escape($item['title']) ?>"><i class="bi bi-share me-1"></i><?= \V::app()->html->escape($item['name']) ?></a></li>
		    <?php endforeach; ?>
		</ul>
		<?php endif; ?>

		<div class="sidebar-heading">
		    <i class="bi bi-stars"></i><span>Assistant</span>
		    <a href="/conversation/index" class="ms-auto" title="New chat"><i class="bi bi-plus-lg"></i></a>
		</div>
		<ul class="nav flex-column sidebar-group">
		    <?php foreach ($chats as $chat): ?>
		    <?php // the hidden ones: .collapse on the item, its row inside (d-flex is !important: it would keep them shown) ?>
		    <li class="nav-item<?= $chat['more'] ? ' collapse qf-chats-more' : '' ?>"><div class="d-flex align-items-center">
			<a href="<?= \V::app()->html->escape($chat['url']) ?>" class="nav-link flex-fill text-truncate" title="<?= \V::app()->html->escape($chat['title']) ?>"><?= \V::app()->html->escape($chat['title']) ?></a>
			<div class="dropdown flex-shrink-0 sidebar-item-menu">
			    <a href="#" class="px-2 py-1 d-block text-body-secondary" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" title="Actions"><i class="bi bi-three-dots-vertical small"></i></a>
			    <ul class="dropdown-menu dropdown-menu-end py-0 bg-white">
				<a class="dropdown-item text-danger px-2 qf-chat-remove" href="#" data-conversation="<?= \V::app()->html->escape($chat['id']) ?>"><i class="bi bi-trash me-2"></i>Delete</a>
			    </ul>
			</div>
		    </div></li>
		    <?php endforeach; ?>
		    <?php if ($chatsMore): ?>
		    <li class="nav-item"><a href="#" class="nav-link text-body-secondary small qf-chats-toggle" data-bs-toggle="collapse" data-bs-target=".qf-chats-more" aria-expanded="false">Show all (<?= $chatsMore ?> more)</a></li>
		    <?php endif; ?>
		</ul>
	    </div>
	</div>

	<!-- two-level menu, pinned to the bottom of the sidebar -->
	<div class="sidebar-bottom-menu">
	    <div class="d-flex align-items-center justify-content-between px-2 py-2">
		<?php //CLD: 2026-11-28T10:00:00Z: beside the version, whether the live updates are connected (app.live paints [data-live-status]: on, connecting, down, off) ?>
		<span class="small text-muted">v<?= \V::app()->html->escape(\data\Version::NUMBER) ?><span class="qf-live-status text-secondary ms-2" data-live-status title="Live updates: off" role="img" aria-label="Live updates: off"><i class="bi bi-circle-fill" style="font-size: .5rem; vertical-align: .15em" aria-hidden="true"></i></span></span>
		<?php //CLD: 2026-11-21T10:00:00+02:00: the documentation (opens the sidebar's Documentation view, as Settings) and the theme, one button: auto > light > dark (app.theme; the icon follows the choice, theme _app.scss) ?>
		<a href="/docs/index" class="btn btn-sm btn-outline-secondary py-0 ms-auto me-1 open-docs-menu" title="Documentation"><i class="bi bi-book" aria-hidden="true"></i><span class="visually-hidden">Documentation</span></a>
		<button type="button" class="btn btn-sm btn-outline-secondary py-0" data-theme-cycle title="Theme: automatic, light or dark (click to change)" aria-label="Color theme (change)">
		    <i class="bi bi-circle-half theme-icon-auto" aria-hidden="true"></i><i class="bi bi-sun theme-icon-light" aria-hidden="true"></i><i class="bi bi-moon-stars theme-icon-dark" aria-hidden="true"></i>
		</button>
	    </div>
	</div>

    </div> <!-- sidebar-primary-view -->

    <!-- SECONDARY VIEW -->
    <div class="sidebar-view sidebar-view-secondary d-none">
	<nav class="nav flex-column px-2">
	    <a href="#" class="nav-link close-secondary-menu" style="border-bottom: var(--bs-border-width) solid var(--bs-border-color)">
		<i class="bi bi-arrow-left"></i> <b>Settings</b>
	    </a>
	    <?php foreach ($settingsMenu as $item): ?>
	    <a href="<?= \V::app()->html->escape($item['url']) ?>" class="nav-link"><i class="bi <?= $item['icon'] ?>"></i> <?= \V::app()->html->escape($item['label']) ?></a>
	    <?php endforeach; ?>
	    <?php \V::app()->hooks->applyHook('layout:settings-menu') ?>
	    <?php foreach ($logsMenu as $item): ?>
	    <a href="<?= \V::app()->html->escape($item['url']) ?>" class="nav-link"><i class="bi <?= $item['icon'] ?>"></i> <?= \V::app()->html->escape($item['label']) ?></a>
	    <?php endforeach; ?>
	    <form method="post" action="/site/logout" no-pjax class="m-0">
		<input type="hidden" name="<?= \V::app()->csrf->csrf_key ?>" value="<?= \V::app()->html->escape(\V::app()->csrf->getToken(false)) ?>">
		<button type="submit" class="nav-link w-100 text-start border-0 bg-transparent">
		    <i class="bi bi-box-arrow-right"></i> Logout
		</button>
	    </form>
	</nav>
    </div>

    <!-- DOCUMENTATION VIEW: the contents (DocsController::nav), fetched by app.sidebar when the view opens -->
    <div class="sidebar-view sidebar-view-docs d-none">
	<nav class="nav flex-column px-2 flex-shrink-0">
	    <a href="#" class="nav-link close-secondary-menu" style="border-bottom: var(--bs-border-width) solid var(--bs-border-color)">
		<i class="bi bi-arrow-left"></i> <b>Documentation</b>
	    </a>
	</nav>
	<nav class="docs-nav overflow-y-auto flex-fill min-height-0 px-2 pb-3" aria-label="Documentation"></nav>
    </div>
</div>

<!-- footer -->
<a href="#" class="sidebar-footer open-secondary-menu text-decoration-none p-2">
    <div class="avatar avatar-md">
	<?= $user->avatar('md') ?>
    </div>
    <div class="flex-grow-1 min-width-0">
	<div class="text-truncate"><?= \V::app()->html->escape((string)$user->name) ?></div>
	<div class="text-muted small"><?= \V::app()->html->escape($roleName) ?></div>
    </div>

    <div class="float-end mb-3">
	<i class="bi bi-chevron-up float-end"></i>
    </div>
</a>

<div class="sidebar-resize-handle"></div>
