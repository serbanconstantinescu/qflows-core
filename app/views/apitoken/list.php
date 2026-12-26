<?php
//CLD: 2026-12-26T23:30:00+02:00: the project's REST API tokens (as views/token/list.php) and the API's address
$this->pageTitle = \V::t('REST API');

$createBtn = '';
if (\V::app()->user->can('ApiToken::create')) {
    $createBtn = \V::app()->html->link(
	\V::t('Create token'),
	\V::app()->createUrl('/apitoken/create'),
	[ 'class' => 'btn btn-primary btn-sm', 'escape' => false ]
    );
}
$emptyJs = \util\JSON::encode((new \sys\html\EmptyState([
    'icon' => 'bi-braces',
    'text' => \V::t('Other programs can start this project\'s workflows and use its data tables and files through its REST API. Each one signs in with a token.'),
    'buttons' => $createBtn === '' ? [] : [ [ 'label' => \V::t('Create token'), 'icon' => 'bi-plus-lg', 'href' => \V::app()->createUrl('/apitoken/create') ] ],
]))->render());
$deleteAction = '';
if (\V::app()->user->can('ApiToken::delete'))
    $deleteAction = "<a href='/apitoken/delete/{{item._id}}' class='btn btn-sm btn-icon d-inline px-1 py-0 mx-1 row-action-btn' data-confirm='" . \V::app()->html->escape(\V::t('Revoke this token? Programs using it stop working.')) . "' data-method='post' title='" . \V::app()->html->escape(\V::t('Revoke')) . "'><i class='bi bi-trash'></i></a>";

//schema and filtering
$sf = \util\WidgetsUtil::getSchema('ApiToken');
$schema = $sf['schema'];
unset($schema['updated_at'], $schema['project'], $schema['token_hash']);
$schema = \util\JSON::encode($schema);
$filter = \util\JSON::encode($sf['filter']);
$url = \V::app()->html->escape(\V::app()->createAbsoluteUrl('/api/v1'));

$listTitle = \V::app()->html->escape(\V::t('REST API tokens'));
$script = "
+function() {
    const container = document.getElementById('obj-list');
    new app.GridView(container, {
	create: `{$createBtn}`,
	emptyLayout: {$emptyJs},
	title: `<h5 class='h5 mb-0'>{$listTitle}</h5>`,
	dataUrl: '/apitoken/list?data=1',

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
	[ 'label' => \V::t('REST API') ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <div class="text-muted small mb-3">
	<?= \V::t('Programs reach this project\'s workflows, runs, data tables and files at {:url} with a token ({:header}). A token acts as the user who made it, within its access and that user\'s permissions.', [ 'url' => '<code>' . $url . '</code>', 'header' => '<code>Authorization: Bearer &lt;token&gt;</code>' ]) ?>
    </div>
    <div id="obj-list"></div>
</div>
