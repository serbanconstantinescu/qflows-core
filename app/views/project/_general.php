<?php
//CLD: 2026-11-21T09:00:00+02:00: General: left the icon and name (saved here) and the project's facts (owner, created, personal); right what the project holds (linked to
//their lists when it is the current project: the lists show the current one) and what it shares with other projects or they with it; below, Delete project (Project::delete,
//not personal; only an empty project: ProjectController::delete)
$om = \V::app()->om;
$inProject = [ 'aid' => $project->aid, 'project' => $project->_id ];
$isCurrent = (string)\V::app()->user->crtProject === (string)$project->_id;
$owner = $project->owner ? $om->findById('User', $project->owner) : null;
$projectNames = [];
foreach($om->find('Project', [ 'aid' => $project->aid ]) as $p)
    $projectNames[(string)$p->_id] = (string)$p->name;

//what it holds: [ label, count, list url ]; the first five keep it from being deleted
$contents = [
    [ 'workflows', $om->count('Workflow', $inProject), null ],
    [ 'credentials and variables', $om->count('Credential', $inProject), '/credential/list' ],
    [ 'data tables', $om->count('DataTableDef', $inProject), '/datatable/list' ],
    [ 'knowledge bases', $om->count('KnowledgeBase', $inProject), '/knowledge/list' ],
    [ 'files', $om->count('File', $inProject), '/file/list' ],
];
$blocking = array_filter($contents, fn($c) => $c[1] > 0);

//shared: by this project (its items with shares) and with it (other projects' items shared with this one)
$sharedBy = [];
$sharedWith = [];
foreach([ 'Workflow' => 'bi-diagram-3', 'Credential' => 'bi-key', 'DataTableDef' => 'bi-table' ] as $object => $icon) {
    foreach($om->find($object, $inProject + [ 'shares.0' => [ '$exists' => true ] ], [ 'sort' => [ 'name' => 1 ] ]) as $o)
	$sharedBy[] = [ $icon, (string)$o->name, implode(', ', array_map(fn($s) => $projectNames[(string)$s['project']] ?? '?', (array)$o->shares)) ];
    foreach($om->find($object, [ 'aid' => $project->aid, 'shares.project' => $project->_id ], [ 'sort' => [ 'name' => 1 ] ]) as $o)
	$sharedWith[] = [ $icon, (string)$o->name, $projectNames[(string)$o->project] ?? '?' ];
}

//Delete project: not personal, the right to; only an empty project (else what it still holds)
$canDelete = !$project->personal && \V::app()->user->can('Project::delete', [ 'object' => $project ]);
$blockingText = implode(', ', array_map(fn($c) => $c[1] . ' ' . $c[0], $blocking));
?>

<div class="row g-4 pt-4">
    <div class="col-12 col-xl-6">
	<?= \V::app()->form->create($project, [ 'action' => \V::app()->createUrl('', [ 'id' => $project->_id, '__tab' => $tab ]) ]) ?>
	<div class="mb-2">
	    <label class="form-label">Icon and project name</label>
	    <div class="d-flex gap-2">
		<?= $project->schema['icon']->input([ 'bare' => true ]); ?>
		<?= $project->schema['name']->input([ 'bare' => true ]); ?>
	    </div>
	</div>
	<button class="btn btn-primary mt-2" type="submit">Save</button>
	<?= \V::app()->form->end(); ?>

	<dl class="row small mt-4 mb-0">
	    <dt class="col-4 fw-normal text-body-secondary">Owner</dt><dd class="col-8 mb-1"><?= $owner ? \V::app()->html->escape((string)$owner) : '&mdash;' ?></dd>
	    <?php if ($project->created_at): ?>
	    <dt class="col-4 fw-normal text-body-secondary">Created</dt><dd class="col-8 mb-1"><?= \V::app()->html->escape(\util\Format::datetime($project->created_at)) ?></dd>
	    <?php endif; ?>
	    <dt class="col-4 fw-normal text-body-secondary">Kind</dt><dd class="col-8 mb-1"><?= $project->personal ? 'Personal: only you' : 'Shared with its members' ?></dd>
	</dl>
    </div>

    <div class="col-12 col-xl-6">
	<h6 class="mb-2">In this project</h6>
	<ul class="list-group small mb-4">
	    <?php foreach($contents as [ $label, $count, $url ]): ?>
	    <li class="list-group-item d-flex justify-content-between align-items-center py-1">
		<?php if ($url && $isCurrent): ?><a href="<?= $url ?>"><?= ucfirst($label) ?></a><?php else: ?><?= ucfirst($label) ?><?php endif; ?>
		<span class="badge rounded-pill text-bg-secondary"><?= $count ?></span>
	    </li>
	    <?php endforeach; ?>
	    <li class="list-group-item d-flex justify-content-between align-items-center py-1">
		<a href="<?= \V::app()->createUrl('/project/settings', [ 'id' => $project->_id, '__tab' => 'members' ]) ?>">Members</a>
		<span class="badge rounded-pill text-bg-secondary"><?= count((array)$project->members) ?></span>
	    </li>
	</ul>

	<?php if (!$project->personal): ?>
	<h6 class="mb-2">Shared</h6>
	<?php if ($sharedBy || $sharedWith): ?>
	<ul class="list-group small">
	    <?php foreach($sharedBy as [ $icon, $name, $to ]): ?>
	    <li class="list-group-item py-1"><i class="bi <?= $icon ?> me-2 text-body-secondary"></i><?= \V::app()->html->escape($name) ?> <span class="text-body-secondary">&rarr; <?= \V::app()->html->escape($to) ?></span></li>
	    <?php endforeach; ?>
	    <?php foreach($sharedWith as [ $icon, $name, $from ]): ?>
	    <li class="list-group-item py-1"><i class="bi <?= $icon ?> me-2 text-body-secondary"></i><?= \V::app()->html->escape($name) ?> <span class="text-body-secondary">from <?= \V::app()->html->escape($from) ?></span></li>
	    <?php endforeach; ?>
	</ul>
	<?php else: ?>
	<p class="small text-body-secondary mb-0">Nothing is shared with other projects, or by them with this one.</p>
	<?php endif; ?>
	<?php endif; ?>
    </div>
</div>

<?php if ($canDelete): ?>
<div class="border border-danger-subtle rounded p-3 mt-4">
    <h6 class="text-danger mb-1"><i class="bi bi-trash me-2"></i>Delete project</h6>
    <?php if ($blocking): ?>
    <p class="small mb-0">Only an empty project can be deleted. This one still has <?= $blockingText ?>: move workflows, credentials and data tables to another project (Move to project), and delete the rest.</p>
    <?php else: ?>
    <p class="small mb-2">The project is empty. Deleting it also removes its MCP tokens and pending invitations, and ends what other projects share with it. Its members move to their personal project. This cannot be undone.</p>
    <form method="post" action="<?= \V::app()->createUrl('/project/delete', [ 'id' => $project->_id ]) ?>" class="d-flex flex-wrap gap-2 align-items-end">
	<div>
	    <label class="form-label small mb-1" for="project-delete-confirm">Type the project's name, <b><?= \V::app()->html->escape((string)$project->name) ?></b>, to confirm</label>
	    <input type="text" id="project-delete-confirm" name="confirm" class="form-control form-control-sm" required autocomplete="off" style="min-width: 16rem">
	</div>
	<button type="submit" class="btn btn-sm btn-danger"><i class="bi bi-trash me-1"></i>Delete project</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>
