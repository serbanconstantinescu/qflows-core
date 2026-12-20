<?php
/*
    one knowledge base (KnowledgeController::manage): its documents (status: indexed, pending - the daemon indexes it -, error), adding them
    (uploaded files, project files, a web page, a text: KnowledgeController::upload / add), removing them, a test search (KnowledgeController::search), re-index (when the account's
    embedding model is another), its settings and delete. The documents come from KnowledgeController::documents, polled every 3 s while some are pending or it is re-indexing
    CLD: 2026-11-28T10:00:00Z: loaded again when its documents or state change (app.live: kb::changed; a workflow, another person) and after the live events were away; the poll
    while some are pending every 15 s then (else 3 s)
*/
$this->pageTitle = \V::t('Knowledge base - {:name}', [ 'name' => $kb->name ]);
$id = (string)$kb->_id;

$opts = \util\JSON::encode([
    'documents' => \V::app()->createUrl('/knowledge/documents', [ 'id' => $id ]),
    'add' => \V::app()->createUrl('/knowledge/add', [ 'id' => $id ]),
    'upload' => \V::app()->createUrl('/knowledge/upload', [ 'id' => $id ]),
    'search' => \V::app()->createUrl('/knowledge/search', [ 'id' => $id ]),
    'remove' => \V::app()->createUrl('/knowledge/remove', [ 'id' => $id ]),
    'fileView' => \V::app()->createUrl('/file/view'),
    'canUpdate' => $canUpdate,
    'kb' => $id,
]);

\V::app()->cs->addPageScript('app.knowledgeManage(' . $opts . ');');
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Knowledge bases'), 'href' => '/knowledge/list' ],
	[ 'label' => (string)$kb->name ],
    ]]))->render() ?>
    <div class="spacer"></div>
    <?php if ($canUpdate): ?>
    <a href="<?= \V::app()->createUrl('/knowledge/reindex', [ 'id' => $id ]) ?>" class="btn btn-sm btn-outline-warning py-0 me-1 kb-reindex d-none" data-confirm="<?= \V::app()->html->escape(\V::t('Embed every chunk again with the account\'s model?')) ?>" data-method="post" title="<?= \V::app()->html->escape(\V::t('Embed every chunk again with the account\'s embedding model')) ?>"><i class="bi bi-arrow-repeat me-1"></i><span class="btn-label"><?= \V::t('Re-index') ?></span></a>
    <a href="<?= \V::app()->createUrl('/knowledge/update', [ 'id' => $id ]) ?>" class="btn btn-sm btn-outline-primary py-0 me-1" title="<?= \V::app()->html->escape(\V::t('Name, description, chunk size')) ?>"><i class="bi bi-pencil me-1"></i><span class="btn-label"><?= \V::t('Settings') ?></span></a>
    <?php endif; ?>
    <?php if ($canDelete): ?>
    <a href="<?= \V::app()->createUrl('/knowledge/delete', [ 'id' => $id, 'ret' => 1 ]) ?>" class="btn btn-sm btn-outline-danger py-0" data-confirm="<?= \V::app()->html->escape(\V::t('Delete the knowledge base and its documents?')) ?>" data-method="post" title="<?= \V::app()->html->escape(\V::t('Delete')) ?>"><i class="bi bi-trash me-1"></i><span class="btn-label"><?= \V::t('Delete') ?></span></a>
    <?php endif; ?>
</div>

<div id="knowledge-manage" class="main-body p-4">
    <div class="mb-3">
	<h5 class="mb-1"><i class="bi bi-journal-bookmark me-1"></i><?= \V::app()->html->escape($kb->name) ?></h5>
	<?php if (trim((string)$kb->description) !== ''): ?>
	<div class="text-muted small mb-1" style="white-space: pre-wrap"><?= \V::app()->html->escape($kb->description) ?></div>
	<?php endif; ?>
	<div class="small text-muted kb-stats"></div>
    </div>

    <?php if (!$settings->ready()): ?>
    <div class="alert alert-warning small py-2"><i class="bi bi-exclamation-triangle me-1"></i><?= \V::t('No embedding model is set for the account: documents cannot be added or searched.') ?>
	<?php if (\V::app()->user->can('Account::update')): ?><a href="<?= \V::app()->createUrl('/knowledge/settings') ?>"><?= \V::t('Settings: Knowledge bases') ?></a><?php endif; ?></div>
    <?php endif; ?>
    <div class="kb-notice"></div>

    <div class="row g-4">
	<div class="col-lg-8">
	    <?php if ($canUpdate): ?>
	    <div class="card mb-3">
		<?php //nav-underline in a header without vertical padding, the underline on its border (as the Administration tabs) ?>
		<div class="card-header py-0">
		    <ul class="nav nav-underline" role="tablist">
			<?php if ($canUpload): ?>
			<li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#kb-add-upload" type="button"><i class="bi bi-upload me-1"></i><?= \V::t('Upload files') ?></button></li>
			<?php endif; ?>
			<li class="nav-item"><button class="nav-link<?= $canUpload ? '' : ' active' ?>" data-bs-toggle="tab" data-bs-target="#kb-add-files" type="button"><i class="bi bi-files me-1"></i><?= \V::t('Project files') ?></button></li>
			<li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#kb-add-url" type="button"><i class="bi bi-globe me-1"></i><?= \V::t('Web page') ?></button></li>
			<li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#kb-add-text" type="button"><i class="bi bi-card-text me-1"></i><?= \V::t('Text') ?></button></li>
		    </ul>
		</div>
		<div class="card-body tab-content">
		    <?php if ($canUpload): ?>
		    <form class="kb-add tab-pane fade show active" id="kb-add-upload" data-kind="upload" no-pjax>
			<div class="d-flex gap-2 align-items-start">
			    <input type="file" class="form-control form-control-sm" multiple accept=".pdf,.docx,.pptx,.xlsx,.odt,.ods,.odp,.txt,.md,.csv,.tsv,.html,.htm,.json,.xml,.yaml,.yml,.log">
			    <button type="submit" class="btn btn-sm btn-primary text-nowrap"><?= \V::t('Upload and add') ?></button>
			</div>
			<div class="form-text"><?= \V::t('PDF, Office or text files; they are saved with the project\'s files too.') ?></div>
			<div class="kb-add-status small"></div>
		    </form>
		    <?php endif; ?>
		    <form class="kb-add tab-pane fade<?= $canUpload ? '' : ' show active' ?>" id="kb-add-files" data-kind="files" no-pjax>
			<div class="d-flex gap-2 align-items-start">
			    <select class="form-select form-select-sm" multiple size="5">
				<?php foreach($files as $fid => $fname): ?>
				<option value="<?= \V::app()->html->escape($fid) ?>"><?= \V::app()->html->escape($fname) ?></option>
				<?php endforeach; ?>
			    </select>
			    <button type="submit" class="btn btn-sm btn-primary text-nowrap"><?= \V::t('Add') ?></button>
			</div>
			<div class="form-text"><?= $files ? \V::t('The project\'s PDF, Office and text files; Ctrl / Cmd + click chooses several.') : \V::t('The project has no PDF, Office or text files.') ?></div>
			<div class="kb-add-status small"></div>
		    </form>
		    <form class="kb-add tab-pane fade" id="kb-add-url" data-kind="url" no-pjax>
			<div class="d-flex gap-2">
			    <input type="url" name="url" class="form-control form-control-sm" placeholder="<?= \V::app()->html->escape(\V::t('https://www.example.com/help')) ?>" required>
			    <button type="submit" class="btn btn-sm btn-primary text-nowrap"><?= \V::t('Add') ?></button>
			</div>
			<div class="form-text"><?= \V::t('The page\'s text; added again later, it is replaced.') ?></div>
			<div class="kb-add-status small"></div>
		    </form>
		    <form class="kb-add tab-pane fade" id="kb-add-text" data-kind="text" no-pjax>
			<div class="row g-2 mb-2">
			    <div class="col-8"><input type="text" name="title" class="form-control form-control-sm" placeholder="<?= \V::app()->html->escape(\V::t('Title')) ?>" required></div>
			    <div class="col-4"><input type="text" name="key" class="form-control form-control-sm" placeholder="<?= \V::app()->html->escape(\V::t('Key (optional: the title)')) ?>"></div>
			</div>
			<textarea name="text" class="form-control form-control-sm mb-2" rows="5" placeholder="<?= \V::app()->html->escape(\V::t('The text')) ?>" required></textarea>
			<button type="submit" class="btn btn-sm btn-primary"><?= \V::t('Add') ?></button>
			<div class="kb-add-status small"></div>
		    </form>
		</div>
	    </div>
	    <?php endif; ?>

	    <div class="card">
		<div class="card-header"><b><?= \V::t('Documents') ?></b></div>
		<div class="table-responsive">
		    <?php //the first and last columns indented as the card's header (ps-3 / pe-3) ?>
		    <table class="table table-sm table-hover mb-0 align-middle kb-docs">
			<thead><tr><th class="ps-3"><?= \V::t('Document') ?></th><th class="text-end"><?= \V::t('Chunks') ?></th><th><?= \V::t('Status') ?></th><th><?= \V::t('Updated') ?></th><th class="pe-3"></th></tr></thead>
			<tbody><tr><td colspan="5" class="small text-muted ps-3"><span class="spinner-border spinner-border-sm me-1"></span><?= \V::t('Loading…') ?></td></tr></tbody>
		    </table>
		</div>
	    </div>
	</div>

	<div class="col-lg-4">
	    <div class="card">
		<div class="card-header"><b><?= \V::t('Try a search') ?></b></div>
		<div class="card-body">
		    <form class="kb-search mb-3" no-pjax>
			<div class="input-group input-group-sm">
			    <input type="text" name="query" class="form-control" placeholder="<?= \V::app()->html->escape(\V::t('A question or keywords')) ?>" required>
			    <select name="results" class="form-select" style="max-width: 5rem" title="<?= \V::app()->html->escape(\V::t('Results')) ?>">
				<option value="3">3</option><option value="5" selected>5</option><option value="10">10</option>
			    </select>
			    <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i></button>
			</div>
			<div class="form-text"><?= \V::t('What the workflows and the AI steps find: by meaning and by words.') ?></div>
		    </form>
		    <div class="kb-results"></div>
		</div>
	    </div>
	</div>
    </div>
</div>
