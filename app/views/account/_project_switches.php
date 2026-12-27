<?php
/*
    CLD: 2026-12-27T12:00:00+02:00: a tab of the account's settings with a switch per project (AccountController::settings: _api.php, _guests.php): $tab, $setting (the Account field: the ids of the
    projects that are on, posted as <setting>[]), $intro (HTML), $label (the switches' column); $projects (id => Project), $owners (id => User): the owners of the personal projects
*/
$on = array_map('strval', (array)($account->$setting ?? []));
$rows = '';
foreach($projects as $id => $p) {
    //a personal project: its owner's name, as every user's is named "Personal"
    $who = $p->personal ? (isset($owners[(string)$p->owner]) ? trim((string)$owners[(string)$p->owner]) : \V::t('a removed user')) : '';
    $rows .= \util\VString::insert('<tr><td class="align-middle"><label for="{:setting}-{:id}">{:name}{:owner}</label></td><td class="text-end"><div class="form-check form-switch d-inline-block mb-0">'
	. '<input class="form-check-input" type="checkbox" role="switch" name="{:setting}[]" value="{:id}" id="{:setting}-{:id}"{:checked}></div></td></tr>', [
	'name' => \V::app()->html->escape((string)$p->name),
	'owner' => $p->personal ? \util\VString::insert(' <span class="text-muted">({:who})</span>', [ 'who' => \V::app()->html->escape($who) ]) : '',
	'setting' => $setting,
	'id' => \V::app()->html->escape($id),
	'checked' => in_array($id, $on, true) ? ' checked' : '',
    ]);
}
?>
    <?= \V::app()->form->create($account, [ 'action' => \V::app()->createUrl('/account/settings', [ '__tab' => $tab ]) ]) ?>
	<div class="row">
	    <div class="col-xl-6">
		<div class="pt-4">
		    <div class="form-text mt-0 mb-2"><?= $intro ?></div>
		    <?php if ($rows === ''): ?>
			<div class="text-muted small"><?= \V::t('The account has no projects yet.') ?></div>
		    <?php else: ?>
			<table class="table table-sm mb-0">
			    <thead><tr><th class="fw-normal text-muted small"><?= \V::t('Project') ?></th><th class="fw-normal text-muted small text-end"><?= $label ?></th></tr></thead>
			    <tbody><?= $rows ?></tbody>
			</table>
		    <?php endif; ?>
		</div>
	    </div>
	</div>

	<div class="pt-4">
	    <button type="submit" class="btn btn-primary"><?= \V::t('Save') ?></button>
	</div>
    <?= \V::app()->form->end() ?>
