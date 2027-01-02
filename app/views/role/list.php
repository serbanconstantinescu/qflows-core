<?php

$this->pageTitle = \V::t('Roles');

$createBtn = '';
if (\V::app()->user->can('Role::create') && \V::app()->user->can('Account::manage')) {
    $createBtn = \V::app()->html->link(
	\V::t('Create'),
	\V::app()->createUrl('/role/create'),
	//a POST link (RoleController::create creates the role)
	[ 'class' => 'btn btn-primary btn-sm', 'escape' => false, 'data-method' => 'post' ]
    );
}

//schema and filtering
$sf = \util\WidgetsUtil::getSchema('Role');
$filter = \util\JSON::encode($sf['filter']);
$schema = \util\JSON::encode($sf['schema']);

//CLD: 2026-12-20T18:00:00+02:00: the list's heading translated (\V::t)
$listTitle = \V::app()->html->escape(\V::t('Roles'));
$script = "
+function(){
    new app.ListView(document.getElementById('roles-list'), {
	create: '{$createBtn}',
	title: `<h5 class='h5 mb-0'>{$listTitle}</h5>`,
	itemRender: `
	    <li class='list-group-item d-flex justify-content-between align-items-center bg-white'>
		<a href='/role/update/{{item._id}}' class='text-decoration-none'>
    		    <h6 class='mb-0'>{{item.name}}</h6>
    		    <small class='text-muted'>{{app.formatter.timeAgoHtml((item._iso || {}).updated_at || (item._iso || {}).created_at)}}</small>
		</a>
	    </li>
	`,
	dataUrl: '/role/list?data=1',
	filter: {
	    data: {$filter},
	},
	schema: {
	    readonly: true,
	    data: {$schema},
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
	[ 'label' => \V::t('Roles') ],
    ]]))->render() ?>
</div>

<div id="roles-list" class="main-body p-4"></div>
