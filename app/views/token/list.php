<?php
//the project's MCP server tokens (app.GridView, as views/variable/list.php) and the server's URL
$this->pageTitle = \V::t('MCP server');

$createBtn = '';
if (\V::app()->user->can('McpToken::create')) {
    $createBtn = \V::app()->html->link(
	\V::t('Create token'),
	\V::app()->createUrl('/token/create'),
	[ 'class' => 'btn btn-primary btn-sm', 'escape' => false ]
    );
}
$emptyJs = \util\JSON::encode((new \sys\html\EmptyState([
    'icon' => 'bi-plug',
    'text' => \V::t('AI clients such as Claude can use this project\'s workflows and data through its MCP server. Each one signs in with a token.'),
    'buttons' => $createBtn === '' ? [] : [ [ 'label' => \V::t('Create token'), 'icon' => 'bi-plus-lg', 'href' => \V::app()->createUrl('/token/create') ] ],
]))->render());
$deleteAction = '';
if (\V::app()->user->can('McpToken::delete'))
    $deleteAction = "<a href='/token/delete/{{item._id}}' class='btn btn-sm btn-icon d-inline px-1 py-0 mx-1 row-action-btn' data-confirm='" . \V::app()->html->escape(\V::t('Revoke this token? Clients using it stop working.')) . "' data-method='post' title='" . \V::app()->html->escape(\V::t('Revoke')) . "'><i class='bi bi-trash'></i></a>";

//schema and filtering
$sf = \util\WidgetsUtil::getSchema('McpToken');
$schema = $sf['schema'];
unset($schema['updated_at'], $schema['project'], $schema['token_hash']);
$schema = \util\JSON::encode($schema);
$filter = \util\JSON::encode($sf['filter']);
$url = \V::app()->html->escape(\V::app()->createAbsoluteUrl('/mcp'));

//CLD: 2026-12-20T18:00:00+02:00: the list's heading translated (\V::t)
$listTitle = \V::app()->html->escape(\V::t('MCP server tokens'));
$script = "
+function() {
    const container = document.getElementById('obj-list');
    new app.GridView(container, {
	create: `{$createBtn}`,
	emptyLayout: {$emptyJs},
	title: `<h5 class='h5 mb-0'>{$listTitle}</h5>`,
	dataUrl: '/token/list?data=1',

	schema: {
	    readonly: true,
	    data: {$schema},
	},

	filter: {
		data: {$filter},
	},

	grid: {
		createRowUrl: false,
		rowActions: {
		    delete: `{$deleteAction}`,
		}
	},
	onInit: () => {
	    app.events.on('object::deleted object::created object::updated', (e) => {
		container._dataView.reload();
	    });
	},
    });
}();
";

\V::app()->cs->addPageScript($script);

?>
<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('MCP server') ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <div class="text-muted small mb-3">
	<?= \V::t('MCP clients (Claude Code, Claude Desktop, AI steps, ...) reach this project\'s data tables, workflows, files and variables at {:url} with a token ({:header}). A token acts as the user who made it, within that user\'s permissions.', [ 'url' => '<code>' . $url . '</code>', 'header' => '<code>Authorization: Bearer &lt;token&gt;</code>' ]) ?>
    </div>
    <div id="obj-list"></div>
</div>
