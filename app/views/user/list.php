<?php
$this->pageTitle = \V::t('Users');

$createBtn = '';
//User::create
if (\V::app()->user->can('User::create')) {
    $createBtn = \V::app()->html->link(
	\V::t('Create'),
	\V::app()->createUrl('/user/create'),
	[ 'class' => 'btn btn-primary btn-sm', 'escape' => false ]
    );
}

//schema and filtering
//the users' schema
$sf = \util\WidgetsUtil::getSchema('User');
$schema = \util\JSON::encode($sf['schema']);
$filter = \util\JSON::encode($sf['filter']);

//app.formatter.timeAgoHtml (the date and time in the account's format as a tooltip; from _iso: DataTrait, ISO 8601); the row menu:
//Edit (UserController::update)
//CLD: 2026-12-20T18:00:00+02:00: the list's heading translated (\V::t)
$listTitle = \V::app()->html->escape(\V::t('Users'));
$script = "
+function(){
    new app.ListView(document.getElementById('users-list'), {
	create: '{$createBtn}',
	title: `<h5 class='h5 mb-0'>{$listTitle}</h5>`,
	itemRender: `
	<li class='list-group-item d-flex justify-content-between align-items-center bg-white'>
	    <div class='col-5'>
		<a href='/user/update/{{item._id}}' class='text-decoration-none'>
    		    <h6 class='mb-0'>{{item.firstname}} {{item.lastname}}</h6>
    		    <small class='text-muted'>{{app.formatter.timeAgoHtml((item._iso || {}).updated_at || (item._iso || {}).created_at)}}</small>
		</a>
	    </div>
	    <div class='col-2'>
		<h6>{{item.role}}</h6>
	    </div>
	    <div class='col'>
		<div class='dropdown float-end'>
		    <button class='btn btn-icon' data-bs-toggle='dropdown' aria-expanded='false' aria-label='" . \V::app()->html->escape(\V::t('Actions')) . "'>
			<i class='bi bi-three-dots-vertical'></i>
		    </button>
		    <ul class='dropdown-menu dropdown-menu-end'>
			<li><a class='dropdown-item' href='/user/update/{{item._id}}'><i class='bi bi-pencil me-2'></i>Edit</a></li>
		    </ul>
		</div>
	    </div>
	</li>
	`,
	dataUrl: '/user/list?data=1',
	schema: {
	    readonly: true,
	    //updateColumnUrl: '',
	    //createColumnUrl: '',
	    data: {$schema},
	},

	filter: {
	    data: {$filter},
	},
    });
}();
";
\V::app()->cs->addPageScript($script);

?>
<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [ [ 'label' => \V::t('Home'), 'href' => '/site/index' ], [ 'label' => \V::t('Users') ] ]]))->render() ?>
</div>

<div id="users-list" class="main-body p-4"></div>
