<?php
/*
    CLD: 2026-12-26T23:30:00+02:00: the REST API tab of the account's settings (AccountController::settings), for who may change the account: the projects whose REST API is on (switches
    api_projects[]: Account::apiEnabled); $projects (id => Project), $owners (id => User): the owners of the personal projects
*/
$on = array_map('strval', (array)($account->api_projects ?? []));
$rows = '';
foreach($projects as $id => $p) {
    //a personal project: its owner's name, as every user's is named "Personal"
    $who = $p->personal ? (isset($owners[(string)$p->owner]) ? trim((string)$owners[(string)$p->owner]) : \V::t('a removed user')) : '';
    $rows .= \util\VString::insert('<tr><td class="align-middle"><label for="api-{:id}">{:name}{:owner}</label></td><td class="text-end"><div class="form-check form-switch d-inline-block mb-0">'
	. '<input class="form-check-input" type="checkbox" role="switch" name="api_projects[]" value="{:id}" id="api-{:id}"{:checked}></div></td></tr>', [
	'name' => \V::app()->html->escape((string)$p->name),
	'owner' => $p->personal ? \util\VString::insert(' <span class="text-muted">({:who})</span>', [ 'who' => \V::app()->html->escape($who) ]) : '',
	'id' => \V::app()->html->escape($id),
	'checked' => in_array($id, $on, true) ? ' checked' : '',
    ]);
}
?>
    <?= \V::app()->form->create($account, [ 'action' => \V::app()->createUrl('/account/settings', [ '__tab' => 'api' ]) ]) ?>
	<div class="row">
	    <div class="col-xl-6">
		<div class="pt-4">
		    <div class="form-text mt-0 mb-2"><?= \V::t('Other programs can work with a project through its REST API: start and follow its workflows, read and change its data tables and files, with a token and the rights of the user who made it. When it is on, the project\'s menu shows <strong>REST API</strong>, where its members make their tokens. When it is off, the project\'s tokens stop working.') ?></div>
		    <?php if ($rows === ''): ?>
			<div class="text-muted small"><?= \V::t('The account has no projects yet.') ?></div>
		    <?php else: ?>
			<table class="table table-sm mb-0">
			    <thead><tr><th class="fw-normal text-muted small"><?= \V::t('Project') ?></th><th class="fw-normal text-muted small text-end"><?= \V::t('REST API') ?></th></tr></thead>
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
