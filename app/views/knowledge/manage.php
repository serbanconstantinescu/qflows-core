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

\V::app()->cs->addPageScript("+function(o) {" . <<<'JS'
    const root = document.getElementById('knowledge-manage');
    if (!root)
	return;
    const csrf = () => $('meta[name=csrf-token]').attr('content');
    const tbody = root.querySelector('.kb-docs tbody');
    const stats = root.querySelector('.kb-stats');
    const notice = root.querySelector('.kb-notice');
    let timer = null;

    const sourceIcon = { file: 'bi-file-earmark-text', url: 'bi-globe', text: 'bi-card-text' };
    const status = (d) => {
	if (d.status === 'pending')
	    return '<span class="badge text-bg-secondary"><span class="spinner-border spinner-border-sm me-1" style="width:.7rem;height:.7rem"></span>' + app.utils.t('Indexing') + '</span>';
	if (d.status === 'error')
	    return `<span class="badge text-bg-danger" title="${app.utils.escapeHtml(d.error)}">${app.utils.t('Error')}</span><div class="small text-danger text-wrap">${app.utils.escapeHtml(d.error)}</div>`;
	return '<span class="badge text-bg-success">' + app.utils.t('Indexed') + '</span>';
    };
    const titleOf = (d) => {
	const t = app.utils.escapeHtml(d.title || d.key);
	if (d.source === 'file' && d.file)
	    return `<a href="${app.utils.escapeHtml(o.fileView + '/' + d.file)}">${t}</a>`;
	if (d.source === 'url' && d.url)
	    return `<a href="${app.utils.escapeHtml(d.url)}" target="_blank" rel="noopener noreferrer">${t}</a>`;
	return t;
    };

    const render = (r) => {
	const docs = r.documents || [];
	tbody.innerHTML = docs.length ? docs.map((d) => `<tr>
	    <td class="ps-3"><i class="bi ${sourceIcon[d.source] || 'bi-file-earmark'} me-1 text-muted"></i>${titleOf(d)}${d.source === 'text' && d.key !== d.title ? `<div class="small text-muted">${app.utils.escapeHtml(d.key)}</div>` : ''}</td>
	    <td class="text-end">${d.chunks}</td>
	    <td>${status(d)}</td>
	    <td class="text-nowrap small">${d.updated_at ? app.formatter.timeAgoHtml(d.updated_at, false) : ''}</td>
	    <td class="text-end pe-3">${o.canUpdate ? `<a href="${app.utils.escapeHtml(o.remove + (o.remove.includes('?') ? '&' : '?') + 'doc=' + encodeURIComponent(d.id))}" class="btn btn-sm btn-icon px-1 py-0" data-confirm="${app.utils.t('Remove this document from the knowledge base?')}" data-method="post" title="${app.utils.t('Remove')}"><i class="bi bi-trash"></i></a>` : ''}</td>
	</tr>`).join('') : '<tr><td colspan="5" class="text-muted small ps-3">' + (o.canUpdate ? app.utils.t('No documents yet: add files, a web page or a text above.') : app.utils.t('No documents yet.')) + '</td></tr>';

	const kb = r.kb || {};
	stats.innerHTML = app.utils.tn('{:n} document', '{:n} documents', kb.documents) + ' &middot; ' + app.utils.tn('{:n} chunk', '{:n} chunks', kb.chunks) + (kb.model ? ` &middot; <code>${app.utils.escapeHtml(kb.model)}</code>` : '') + (kb.dims ? ' (' + app.utils.tn('{:n} dimension', '{:n} dimensions', kb.dims) + ')' : '');
	let n = '';
	if (kb.state === 'reindexing')
	    n = '<div class="alert alert-info small py-2"><span class="spinner-border spinner-border-sm me-1"></span>' + app.utils.t('Re-indexing: the chunks are embedded again with the account\'s model. Searches wait until it is done.') + '</div>';
	else if (kb.needsReindex)
	    n = '<div class="alert alert-warning small py-2"><i class="bi bi-exclamation-triangle me-1"></i>' + app.utils.t('Indexed with another model than the account\'s: re-index it before it is searched or added to again.') + '</div>';
	if (kb.state_message)
	    n += `<div class="alert alert-danger small py-2">${app.utils.escapeHtml(kb.state_message)}</div>`;
	notice.innerHTML = n;
	root.querySelectorAll('.kb-reindex').forEach((b) => b.classList.toggle('d-none', !(kb.needsReindex || (kb.state !== 'reindexing' && kb.chunks > 0))));

	clearTimeout(timer);
	if (kb.state === 'reindexing' || docs.some((d) => d.status === 'pending'))
	    timer = setTimeout(load, app.live.connected() ? 15000 : 3000);
    };
    const load = () => $.getJSON(o.documents).done(render);

    //adding
    const say = (form, cls, html) => {
	const el = form.querySelector('.kb-add-status');
	el.className = 'kb-add-status small ' + cls;
	el.innerHTML = html;
    };
    const failed = (x) => app.utils.escapeHtml((x.responseJSON && x.responseJSON.error) || app.utils.t('Failed ({:status})', { status: x.status || app.utils.t('no answer') }));
    const post = (form, data) => {
	const btn = form.querySelector('[type=submit]');
	btn.disabled = true;
	say(form, 'text-muted', '<span class="spinner-border spinner-border-sm me-1"></span>' + app.utils.t('Adding…'));
	$.ajax({ url: o.add, method: 'POST', dataType: 'json', headers: { 'X-Csrf-Token': csrf() }, data: data })
	    .done((r) => { say(form, 'text-success', `<i class="bi bi-check-circle me-1"></i>${(r.queued || []).length} queued: indexed in the background`); form.reset(); load(); })
	    .fail((x) => say(form, 'text-danger', failed(x)))
	    .always(() => { btn.disabled = false; });
    };
    root.querySelectorAll('form.kb-add').forEach((form) => form.addEventListener('submit', (e) => {
	e.preventDefault();
	const kind = form.dataset.kind;
	if (kind === 'files')
	    return post(form, { files: Array.from(form.querySelector('select').selectedOptions).map((op) => op.value) });
	if (kind === 'url')
	    return post(form, { url: form.querySelector('[name=url]').value });
	if (kind === 'text')
	    return post(form, { title: form.querySelector('[name=title]').value, key: form.querySelector('[name=key]').value, text: form.querySelector('[name=text]').value });
	//uploads, one at a time
	const input = form.querySelector('input[type=file]');
	const files = Array.from(input.files || []);
	if (!files.length)
	    return say(form, 'text-danger', app.utils.t('Choose one or more files'));
	const btn = form.querySelector('[type=submit]');
	btn.disabled = true;
	let done = 0;
	const errors = [];
	const next = () => {
	    if (!files.length) {
		btn.disabled = false;
		form.reset();
		say(form, errors.length ? 'text-danger' : 'text-success', (done ? '<i class="bi bi-check-circle me-1"></i>' + app.utils.tn('{:n} uploaded and queued.', '{:n} uploaded and queued.', done) + ' ' : '') + errors.map(app.utils.escapeHtml).join('<br>'));
		load();
		return;
	    }
	    const f = files.shift();
	    say(form, 'text-muted', '<span class="spinner-border spinner-border-sm me-1"></span>' + app.utils.t('Uploading {:name}…', { name: app.utils.escapeHtml(f.name) }));
	    const fd = new FormData();
	    fd.append('file', f);
	    $.ajax({ url: o.upload, method: 'POST', data: fd, processData: false, contentType: false, dataType: 'json', headers: { 'X-Csrf-Token': csrf() } })
		.done(() => { done++; })
		.fail((x) => errors.push(f.name + ': ' + ((x.responseJSON && x.responseJSON.error) || 'failed (' + x.status + ')')))
		.always(next);
	};
	next();
    }));

    //the test search
    const sform = root.querySelector('form.kb-search');
    const results = root.querySelector('.kb-results');
    sform.addEventListener('submit', (e) => {
	e.preventDefault();
	const btn = sform.querySelector('[type=submit]');
	btn.disabled = true;
	results.innerHTML = '<div class="small text-muted"><span class="spinner-border spinner-border-sm me-1"></span>' + app.utils.t('Searching…') + '</div>';
	$.ajax({ url: o.search, method: 'POST', dataType: 'json', headers: { 'X-Csrf-Token': csrf() },
	    data: { query: sform.querySelector('[name=query]').value, results: sform.querySelector('[name=results]').value } })
	    .done((r) => {
		const list = r.results || [];
		results.innerHTML = `<div class="small text-muted mb-2">${list.length} result(s), ${r.ms} ms</div>` + list.map((x, i) => `<div class="border rounded p-2 mb-2">
		    <div class="d-flex align-items-center gap-2 small mb-1">
			<span class="badge text-bg-primary" title="${app.utils.t('Similarity (-1 to 1)')}">${Number(x.score).toFixed(3)}</span>
			<span class="badge text-bg-light border" title="${app.utils.t('Found by meaning, by words, or both')}">${app.utils.escapeHtml(x.match)}</span>
			<span class="fw-semibold text-truncate">${app.utils.escapeHtml(x.title || x.document)}${x.page ? ' &middot; ' + app.utils.t('page {:n}', { n: x.page }) : ''}</span>
		    </div>
		    <div class="small" style="white-space: pre-wrap; max-height: 12rem; overflow-y: auto">${app.utils.escapeHtml(x.text)}</div>
		</div>`).join('');
	    })
	    .fail((x) => { results.innerHTML = `<div class="small text-danger">${failed(x)}</div>`; })
	    .always(() => { btn.disabled = false; });
    });

    app.events.on('object::deleted object::updated', () => load());
    app.live.on(root, 'kb::changed live::resync', (data, type) => {
	if (type !== 'kb::changed' || data.kb === o.kb)
	    load();
    });
    load();
JS . "}({$opts});");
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
