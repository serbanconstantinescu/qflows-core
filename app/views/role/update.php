<?php
$this->pageTitle = \V::t('Update role: {:name}', [ 'name' => $role->name ]);

//the permissions with a description, by group: [ group => [ [ name, description, scope choices, overridden ] ] ]
$groups = [];
foreach(\data\SysPermissions::get() as $name => $permissions) {
    $groups[$name] = [];
    foreach($permissions as $permDef) {
	if (empty($permDef['desc']))
	    continue;

	$permName = $permDef['name'];

	//fill in permission not present in role
	if (empty($role->permissions[$permName]))
	    $role->permissions[$permName] = [ 'enabled' => false, 'scope' => 'global' ];

	//make scope look nice
	$scopeChoices = [];
	foreach($permDef['scopes'] ?? [] as $scope)
	    $scopeChoices[$scope] = "Scope: $scope";

	$groups[$name][] = [ $permName, $permDef['desc'], $scopeChoices, !empty($role->override[$permName]) ];
    }
}
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Roles'), 'href' => '/role/list' ],
	[ 'label' => \V::app()->html->escape($role->name) ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <?= \V::app()->form->create($role) ?>

	<!-- header -->
	<div class="d-flex align-items-center w-100 align-items-top">
	    <div>
		<?php if (empty($role->iname)): ?>
		    <input type="text" name="name" class="form-control form-control-sm mb-1" style="max-width: 20rem" required value="<?= \V::app()->html->escape((string)$role->name) ?>" aria-label="<?= \V::app()->html->escape(\V::t('Role name')) ?>">
		<?php else: ?>
		<h5><?= \V::app()->html->escape($role->name) ?></h5>
		<?php endif; ?>
		<span class="text-muted"><?= \V::t('All permissions for this role') ?></span>
	    </div>
	    <div class="flex-fill"></div>
	    <?php if ($canUpdate): ?>
	    <button type="submit" class="btn btn-primary"><?= \V::t('Save') ?></button>
	    <?php endif; ?>
	</div>

	<div class="pt-4"></div>
	<div class="w-50">

	    <?php foreach($groups as $name => $items): ?>
	    <h6><?= $name ?></h6>
	    <div class="list-group pb-3">
		<?php foreach($items as [ $permName, $desc, $scopeChoices, $permHasOverride ]): ?>
		<div class="list-group-item">
		    <?= \V::app()->form->checkbox("permissions.{$permName}.enabled", [
			'value' => 1,
			'hidden' => true,
			'checked' => $role->permissions[$permName]['enabled'],
			'disabled' => $permHasOverride,
			'class' => 'form-check-input me-1',
		    ]) ?><?= $desc ?>
		    <div class="float-end">
			<?= \V::app()->form->select("permissions.{$permName}.scope", $scopeChoices, [
			    'class' => 'form-select form-select-sm',
			    'value' => $role->permissions[$permName]['scope'] ?? 'own',
			    'disabled' => $permHasOverride,
			]) ?>
		    </div>
		</div>
		<?php endforeach; ?>
	    </div>
	    <?php endforeach; ?>
	</div>
    <?= \V::app()->form->end() ?>
</div>