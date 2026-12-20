if (!window.app)
    window.app = {};

//a knowledge base's page (views/knowledge/manage.php): o = its URLs (documents, add, upload, search, remove, fileView), canUpdate and kb (its id)
window.app.knowledgeManage = function(o) {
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
};
