if (!window.app)
    window.app = {};

//the designer's Tests panel, a class as app.WfExecutions / app.WfDebug
//
//   const tests = new app.WfTests(panel, options);     (the panel element: .tests-panel, or its selector)
//
//the workflow's test cases (left) and, on the right, the results of a test run (pass / fail per case and per check, tokens, cost, the difference from the run before it, the last runs in a list) or the case being edited.
//Run tests runs the saved draft in the daemon (EvalController), refreshed every 2 s while one runs.
//CLD: 2026-11-28T10:00:00Z: while open, loaded again when a test run of this workflow changes (app.live: testrun::changed, options.wf; at most once a LIVE_MIN ms, not while a case
//is edited) and after the live events were away (live::resync); the 2 s timer only while they are not connected, else every SAFETY ms. The top-bar button (.btn-tests-toggle) toggles it. options: urls (data, detail, save, del, start, stop, required), whenSaved(fn),
//onOpen() / onClose() (the page: one bottom panel at a time), onShowExecution(execution, trace). Methods: open(), close(), toggle(), isOpen(), refresh(), editCase(case), destroy()
window.app.WfTests = (function() {
    let current = null;

    const NS = '.wftests';
    const active = (state) => state === 'queued' || state === 'running';
    const LIVE_MIN = 1000;
    const SAFETY = 30000;
    const muted = (html) => `<span style='color: var(--qflows-debug-muted)'>${html}</span>`;

    function runBadge(state) {
	const colors = { passed: 'success', failed: 'danger', error: 'danger', running: 'primary', queued: 'info', stopped: 'secondary' };
	const words = { passed: app.utils.t('passed'), failed: app.utils.t('failed'), error: app.utils.t('error'), running: app.utils.t('running'), queued: app.utils.t('queued'), stopped: app.utils.t('stopped') };
	return app.utils.badge(colors[state] || 'secondary', words[state] || state);
    }

    function caseBadge(state) {
	const shown = { pass: [ 'success', app.utils.t('pass') ], fail: [ 'danger', app.utils.t('fail') ], error: [ 'danger', app.utils.t('could not run') ], stopped: [ 'secondary', app.utils.t('stopped') ] }[state] || [ 'secondary', state ];
	return app.utils.badge(shown[0], shown[1]);
    }

    function changeText(d) {
	if (!d)
	    return '';
	const shown = { new: [ 'info', app.utils.t('new') ], fixed: [ 'success', app.utils.t('fixed') ], broken: [ 'danger', app.utils.t('broken') ] }[d.change];
	const parts = [];
	if (shown)
	    parts.push(app.utils.badge(shown[0], shown[1]));
	if (d.tokens)
	    parts.push(app.utils.escapeHtml(app.utils.t('{:n} tokens', { n: app.formatter.number(d.tokens, true) })));
	if (d.cost_usd)
	    parts.push(app.utils.escapeHtml((d.cost_usd > 0 ? '+$' : '-$') + Math.abs(d.cost_usd).toFixed(4)));
	if (d.answer_changed)
	    parts.push(app.utils.t('answer changed'));
	return parts.join(', ') || app.utils.t('no change');
    }

    class WfTests {
	constructor(panel, options) {
	    if (current)
		current.destroy();
	    current = this;

	    this.el = typeof panel === 'string' ? document.querySelector(panel) : panel;
	    this.o = Object.assign({ urls: {}, whenSaved: (fn) => fn(), onOpen: () => {}, onClose: () => {}, onShowExecution: () => {} }, options || {});
	    this.data = null;
	    this.runId = null;
	    this.detail = null;
	    this.editing = null;
	    this.openRows = new Set();
	    this.timer = null;
	    this.askDelete = false;
	    this.bound = [];
	    //the live events: the last load (the safety timer), the throttle
	    this.loadedAt = 0;
	    this.liveTimer = null;
	    this.livePending = false;
	    if (this.el)
		app.live.on(this.el, 'testrun::changed live::resync', (data, type) => {
		    if (current === this && (type !== 'testrun::changed' || data.wf === this.o.wf))
			this.liveLoad();
		});

	    this.on($('.btn-tests-toggle'), 'click', (e) => {
		e.preventDefault();
		this.toggle();
	    });
	    if (!this.el)
		return;
	    const $p = $(this.el);
	    const click = (selector, fn) => this.on($p, 'click', (e) => {
		e.preventDefault();
		fn(e.currentTarget, e);
	    }, selector);
	    click('.btn-tests-close', () => this.close());
	    click('.btn-tests-refresh', () => this.refresh());
	    click('.btn-tests-run', () => this.start());
	    click('.btn-tests-stop', () => this.stop());
	    click('.btn-tests-new', () => this.editCase({ name: '', vars: {}, tools: 'mock', mocks: [], checks: [], steps: [], notes: [] }));
	    click('.tests-case', (t) => {
		const c = (this.data.cases || []).find((x) => x.id === t.dataset.id);
		if (c)
		    this.editCase(c);
	    });
	    click('.tests-row', (t) => {
		const id = t.dataset.case;
		if (this.openRows.has(id))
		    this.openRows.delete(id);
		else
		    this.openRows.add(id);
		this.renderRight();
	    });
	    click('.tests-trace', (t, e) => {
		e.stopPropagation();
		this.o.onShowExecution(t.dataset.execution, t.dataset.trace || '');
	    });
	    click('.btn-case-save', () => this.saveCase());
	    click('.btn-case-cancel', () => {
		this.editing = null;
		this.renderRight();
	    });
	    click('.btn-case-delete', () => {
		this.askDelete = true;
		this.renderRight();
	    });
	    click('.btn-case-delete-no', () => {
		this.askDelete = false;
		this.renderRight();
	    });
	    click('.btn-case-delete-yes', () => this.deleteCase());
	    click('.btn-check-remove', (t) => {
		this.readForm();
		this.editing.checks.splice(Number(t.dataset.i), 1);
		this.renderRight();
	    });
	    click('.btn-check-arg', (t) => {
		this.readForm();
		const c = this.editing.checks[Number(t.dataset.i)];
		c.args = (c.args || []).concat([ { path: '', op: 'equals', value: '' } ]);
		this.renderRight();
	    });
	    click('.btn-arg-remove', (t) => {
		this.readForm();
		this.editing.checks[Number(t.dataset.i)].args.splice(Number(t.dataset.a), 1);
		this.renderRight();
	    });
	    this.on($p, 'change', (e) => {
		this.readForm();
		const type = e.currentTarget.value;
		e.currentTarget.value = '';
		if (type) {
		    this.editing.checks.push({ type: type, path: '', op: 'equals', value: '', tool: '', args: [], text: '', rubric: '' });
		    this.renderRight();
		}
	    }, '.tests-add-check');
	    this.on($p, 'change', (e) => {
		this.runId = e.currentTarget.value;
		this.detail = null;
		this.editing = null;
		this.loadDetail();
	    }, '.tests-run-select');
	    this.on($p, 'change', (e) => this.setRequired(e.currentTarget.checked), '.tests-required');
	}

	on($el, type, fn, selector) {
	    if (selector)
		$el.on(type + NS, selector, fn);
	    else
		$el.on(type + NS, fn);
	    this.bound.push($el);
	}

	destroy() {
	    clearInterval(this.timer);
	    clearTimeout(this.liveTimer);
	    this.liveTimer = null;
	    this.bound.splice(0).forEach(($el) => $el.off(NS));
	    if (current === this)
		current = null;
	}

	find(selector) {
	    return this.el.querySelector(selector);
	}

	isOpen() {
	    return !!this.el && !this.el.classList.contains('d-none');
	}

	toggle() {
	    if (this.isOpen())
		this.close();
	    else
		this.open();
	}

	open() {
	    if (!this.el)
		return;
	    this.o.onOpen();
	    if (this.el.classList.contains('d-none')) {
		this.el.classList.remove('d-none');
		if (this.el.offsetHeight < 120)
		    this.el.style.height = '360px';
	    }
	    this.refresh();
	    if (!this.timer)
		this.timer = setInterval(() => this.tick(), 2000);
	}

	close() {
	    if (this.el)
		this.el.classList.add('d-none');
	    clearInterval(this.timer);
	    this.timer = null;
	    this.o.onClose();
	}

	//while a run is on (the live events load it while they are connected: liveLoad)
	tick() {
	    if (app.live.connected() && Date.now() - this.loadedAt < SAFETY)
		return;
	    const latest = this.data && (this.data.runs || [])[0];
	    if (this.isOpen() && latest && active(latest.state))
		this.refresh();
	}

	//a test run changed (app.live): loaded again while the panel is open and no case is edited; at most once a LIVE_MIN ms, a change meanwhile loaded after it
	liveLoad() {
	    if (this.liveTimer) {
		this.livePending = true;
		return;
	    }
	    if (this.isOpen() && !this.editing && document.body.contains(this.el))
		this.refresh();
	    this.liveTimer = setTimeout(() => {
		this.liveTimer = null;
		if (this.livePending) {
		    this.livePending = false;
		    this.liveLoad();
		}
	    }, LIVE_MIN);
	}

	refresh() {
	    this.loadedAt = Date.now();
	    return $.getJSON(this.o.urls.data).done((data) => {
		this.data = data;
		const runs = data.runs || [];
		//the newest while one runs, or when none is chosen; a run chosen that is gone: the newest
		if (!runs.some((r) => r.id === this.runId) || (runs[0] && active(runs[0].state)))
		    this.runId = runs[0] ? runs[0].id : null;
		this.renderTop();
		this.renderCases();
		this.loadDetail();
	    });
	}

	loadDetail() {
	    if (!this.runId) {
		this.detail = null;
		this.renderRight();
		return;
	    }
	    const url = this.o.urls.detail + (this.o.urls.detail.includes('?') ? '&' : '?') + 'run=' + encodeURIComponent(this.runId);
	    $.getJSON(url).done((resp) => {
		this.detail = resp;
		this.renderRight();
	    });
	}

	renderTop() {
	    const d = this.data;
	    const latest = (d.runs || [])[0];
	    const running = latest && active(latest.state);
	    const box = this.find('.tests-actions');
	    box.innerHTML = `
		<div class='form-check form-switch mb-0 me-2 small' title='${app.utils.escapeHtml(d.gate.message)}'>
		    <input class='form-check-input tests-required' type='checkbox' id='tests-required' ${d.required ? 'checked' : ''} ${d.canPublish ? '' : 'disabled'}>
		    <label class='form-check-label' for='tests-required'>${app.utils.t('Tests must pass to publish')}</label>
		</div>
		${d.canEdit && running ? `<button type='button' class='btn btn-sm btn-outline-danger py-0 btn-tests-stop'><i class='bi bi-stop-circle me-1'></i>${app.utils.t('Stop')}</button>` : ''}
		${d.canEdit && !running ? `<button type='button' class='btn btn-sm btn-success py-0 btn-tests-run' ${(d.cases || []).length ? '' : 'disabled'}><i class='bi bi-play-fill me-1'></i>${app.utils.t('Run tests')}</button>` : ''}`;
	}

	renderCases() {
	    const d = this.data;
	    const box = this.find('.tests-cases');
	    const results = {};
	    ((this.detail && this.detail.run && this.detail.run.cases) || []).forEach((c) => results[c.case] = c.state);
	    const rows = (d.cases || []).map((c) => `
		<div class='tests-case exec-row d-flex align-items-center gap-2 px-1 rounded${this.editing && this.editing.id === c.id ? ' exec-selected' : ''}' data-id='${app.utils.escapeHtml(c.id)}' style='cursor: pointer'>
		    ${results[c.id] ? caseBadge(results[c.id]) : ''}<span class='text-truncate' title='${app.utils.escapeHtml(c.name)}'>${app.utils.escapeHtml(c.name)}</span>
		    <span class='ms-auto flex-shrink-0'>${muted(app.utils.escapeHtml(app.utils.tn('{:n} check', '{:n} checks', (c.checks || []).length)))}</span>
		</div>`).join('');
	    box.innerHTML = `<div class='debug-panel-title mb-1 d-flex align-items-center'>${app.utils.t('Test cases')}${d.canEdit ? `<button type='button' class='debug-icon-btn btn-tests-new ms-auto' title='${app.utils.t('Write a test case by hand')}'><i class='bi bi-plus-lg'></i></button>` : ''}</div>`
		+ (rows || `<div>${muted(app.utils.t('None yet: open an execution and use Save as test case, or write one with +'))}</div>`);
	}

	renderRight() {
	    const box = this.find('.tests-detail');
	    if (!box || !this.data)
		return;
	    this.renderCases();
	    if (this.editing) {
		//what is being typed stays: the 2 s refresh does not come here while editing
		box.innerHTML = this.editorHtml();
		return;
	    }
	    const top = box.scrollTop;
	    box.innerHTML = this.resultsHtml();
	    box.scrollTop = top;
	}

	/* ---------------- results ---------------- */
	resultsHtml() {
	    const runs = this.data.runs || [];
	    if (!runs.length)
		return muted(app.utils.t('No test runs yet'));
	    const options = runs.map((r) => `<option value='${app.utils.escapeHtml(r.id)}' ${r.id === this.runId ? 'selected' : ''}>${app.utils.escapeHtml(r.created || '')} - ${app.utils.escapeHtml({ passed: app.utils.t('passed'), failed: app.utils.t('failed'), error: app.utils.t('error'), running: app.utils.t('running'), queued: app.utils.t('queued'), stopped: app.utils.t('stopped') }[r.state] || r.state)}${r.totals ? ` (${r.totals.passed}/${r.totals.cases})` : ''}</option>`).join('');
	    const select = `<select class='form-select form-select-sm w-auto tests-run-select' aria-label='${app.utils.t('Test run')}'>${options}</select>`;
	    if (!this.detail)
		return select;
	    const run = this.detail.run;
	    const diff = this.detail.diff || {};
	    const changes = diff.cases || {};
	    const rows = (run.cases || []).map((c) => {
		const failed = (c.checks || []).filter((k) => !k.pass).length;
		const open = this.openRows.has(c.case);
		const checks = (c.checks || []).map((k) => {
		    const moved = ((changes[c.case] || {}).checks || []).find((x) => x.label === k.label);
		    return `<div class='d-flex gap-2'><i class='bi ${k.pass ? 'bi-check-lg text-success' : 'bi-x-lg text-danger'}'></i><span>${app.utils.escapeHtml(k.label)}${k.detail ? ' ' + muted('- ' + app.utils.escapeHtml(k.detail)) : ''}${moved ? ' ' + app.utils.badge(moved.now ? 'success' : 'danger', moved.now ? app.utils.t('fixed') : app.utils.t('broken')) : ''}</span></div>`;
		}).join('');
		const more = !open ? '' : `<tr><td colspan='6' class='small'>
		    ${c.error ? `<div class='text-danger mb-1'>${app.utils.escapeHtml(c.error)}</div>` : ''}
		    ${checks || muted(app.utils.t('No checks: the run only has to finish'))}
		    ${(c.notes || []).map((n) => `<div class='mt-1'>${muted('<i class="bi bi-info-circle me-1"></i>' + app.utils.escapeHtml(n))}</div>`).join('')}
		    ${c.answer ? `<div class='debug-panel-title mt-2 mb-1'>${app.utils.t('Answer')}</div><pre class='mb-1 small' style='color: inherit; white-space: pre-wrap'>${app.utils.escapeHtml(c.answer)}</pre>` : ''}
		    ${c.execution ? `<a href='#' class='tests-trace small' data-execution='${app.utils.escapeHtml(c.execution)}' data-trace='${app.utils.escapeHtml(c.trace || '')}'>${app.utils.t('Open its execution')}</a>` : ''}
		</td></tr>`;
		return `<tr class='tests-row' data-case='${app.utils.escapeHtml(c.case)}' style='cursor: pointer'>
		    <td><i class='bi bi-chevron-${open ? 'down' : 'right'} me-1'></i>${app.utils.escapeHtml(c.name)}</td>
		    <td>${caseBadge(c.state)}</td>
		    <td class='text-nowrap'>${(c.checks || []).length - failed} / ${(c.checks || []).length}</td>
		    <td class='text-nowrap'>${app.utils.escapeHtml(app.formatter.tokens(c.tokens))}</td>
		    <td class='text-nowrap'>${app.utils.escapeHtml(app.formatter.cost(c.cost))}</td>
		    <td>${changeText(changes[c.case])}</td>
		</tr>${more}`;
	    }).join('');
	    const t = run.totals || {};
	    const removed = (diff.removed || []).length ? `<div class='small mt-1'>${muted(app.utils.t('Not in this run: {:cases}', { cases: app.utils.escapeHtml(diff.removed.join(', ')) }))}</div>` : '';
	    return `<div class='d-flex flex-wrap align-items-center gap-2 mb-2'>${select}${runBadge(run.state)}
		    <span class='small'>${muted(app.utils.escapeHtml(app.utils.t('{:passed} of {:cases} passed, {:tokens} tokens', { passed: t.passed || 0, cases: t.cases || 0, tokens: app.formatter.tokens(t.tokens) }) + (app.formatter.cost(t.cost) ? ', ' + app.formatter.cost(t.cost) : '') + (run.by ? ', ' + app.utils.t('by {:name}', { name: run.by }) : '')))}</span></div>
		${run.error ? `<div class='text-danger small mb-1'>${app.utils.escapeHtml(run.error)}</div>` : ''}
		${rows ? `<table class='table table-sm table-dark table-hover align-middle small mb-0' style='--bs-table-bg: transparent'>
		    <thead><tr><th>${app.utils.t('Case')}</th><th>${app.utils.t('Result')}</th><th>${app.utils.t('Checks')}</th><th>${app.utils.t('Tokens')}</th><th>${app.utils.t('Cost')}</th><th>${diff.previous ? app.utils.t('Since the last run') : app.utils.t('First run')}</th></tr></thead><tbody>${rows}</tbody></table>` : muted(active(run.state) ? app.utils.t('Running the first case…') : app.utils.t('No results'))}
		${removed}`;
	}

	/* ---------------- a case ---------------- */
	editCase(c) {
	    this.editing = JSON.parse(JSON.stringify(c));
	    this.askDelete = false;
	    if (!this.isOpen())
		this.open();
	    this.renderRight();
	}

	stepSelect(c, i) {
	    const steps = this.data.steps || [];
	    if (steps.length < 2)
		return '';
	    return `<select class='form-select form-select-sm w-auto' data-field='step' data-i='${i}' aria-label='${app.utils.t('AI step')}'><option value=''>${app.utils.t('Any AI step')}</option>${steps.map((s) => `<option value='${app.utils.escapeHtml(s.id)}' ${c.step === s.id ? 'selected' : ''}>${app.utils.escapeHtml(s.title)}</option>`).join('')}</select>`;
	}

	opSelect(op, attrs) {
	    return `<select class='form-select form-select-sm w-auto' ${attrs} aria-label='${app.utils.t('Comparison')}'>${Object.entries(this.data.operators).map(([ k, v ]) => `<option value='${app.utils.escapeHtml(k)}' ${op === k ? 'selected' : ''}>${app.utils.escapeHtml(v)}</option>`).join('')}</select>`;
	}

	checkHtml(c, i) {
	    const input = (field, value, placeholder, cls) => `<input type='text' class='form-control form-control-sm ${cls || ''}' data-field='${field}' data-i='${i}' value='${app.utils.escapeHtml(value)}' placeholder='${app.utils.escapeHtml(placeholder)}' aria-label='${app.utils.escapeHtml(placeholder)}'>`;
	    let body = '';
	    if (c.type === 'json_field')
		body = input('path', c.path, app.utils.t('Field, e.g. category or items.0.id')) + this.opSelect(c.op, `data-field='op' data-i='${i}'`) + (c.op === 'exists' || c.op === 'absent' ? '' : input('value', c.value, app.utils.t('Value or pattern')));
	    else if (c.type === 'tool_called' || c.type === 'tool_not_called')
		body = input('tool', c.tool, app.utils.t('Tool name; * for any part')) + `<button type='button' class='btn btn-sm btn-outline-secondary py-0 btn-check-arg text-nowrap' data-i='${i}'>+ ${app.utils.t('argument')}</button>`;
	    else if (c.type === 'contains' || c.type === 'not_contains')
		body = input('text', c.text, app.utils.t('Text')) + `<div class='form-check mb-0 text-nowrap'><input class='form-check-input' type='checkbox' id='case-sens-${i}' data-field='case_sensitive' data-i='${i}' ${c.case_sensitive ? 'checked' : ''}><label class='form-check-label small' for='case-sens-${i}'>${app.utils.t('Exact case')}</label></div>`;
	    else if (c.type === 'judged')
		body = `<textarea class='form-control form-control-sm' rows='2' data-field='rubric' data-i='${i}' placeholder='${app.utils.t('What a good answer does, in a sentence or two')}' aria-label='${app.utils.t('Rubric')}'>${app.utils.escapeHtml(c.rubric)}</textarea>`;
	    const args = (c.type === 'tool_called' || c.type === 'tool_not_called') ? (c.args || []).map((a, n) => `<div class='d-flex gap-1 align-items-center ms-4 mt-1'>
		<input type='text' class='form-control form-control-sm' data-arg='path' data-i='${i}' data-a='${n}' value='${app.utils.escapeHtml(a.path)}' placeholder='${app.utils.t('Argument')}' aria-label='${app.utils.t('Argument')}'>
		${this.opSelect(a.op, `data-arg='op' data-i='${i}' data-a='${n}'`)}
		${a.op === 'exists' || a.op === 'absent' ? '' : `<input type='text' class='form-control form-control-sm' data-arg='value' data-i='${i}' data-a='${n}' value='${app.utils.escapeHtml(a.value)}' placeholder='${app.utils.t('Value or pattern')}' aria-label='${app.utils.t('Value or pattern')}'>`}
		<button type='button' class='debug-icon-btn btn-arg-remove' data-i='${i}' data-a='${n}' title='${app.utils.t('Remove')}'><i class='bi bi-x-lg'></i></button></div>`).join('') : '';
	    return `<div class='mb-1'><div class='d-flex gap-1 align-items-center'><span class='small text-nowrap'>${app.utils.escapeHtml(this.data.checkTypes[c.type] || c.type)}</span>${this.stepSelect(c, i)}${body}
		<button type='button' class='debug-icon-btn btn-check-remove ms-auto' data-i='${i}' title='${app.utils.t('Remove this check')}'><i class='bi bi-x-lg'></i></button></div>${args}</div>`;
	}

	editorHtml() {
	    const c = this.editing;
	    const canEdit = this.data.canEdit;
	    const types = Object.entries(this.data.checkTypes).map(([ k, v ]) => `<option value='${app.utils.escapeHtml(k)}'>${app.utils.escapeHtml(v)}</option>`).join('');
	    const modes = Object.entries(this.data.modes).map(([ k, v ]) => `<option value='${app.utils.escapeHtml(k)}' ${c.tools === k ? 'selected' : ''}>${app.utils.escapeHtml(v)}</option>`).join('');
	    const del = !c.id || !canEdit ? '' : this.askDelete
		? `<span class='small'>${app.utils.t('Delete this test case?')}</span><button type='button' class='btn btn-sm btn-danger py-0 btn-case-delete-yes'>${app.utils.t('Yes')}</button><button type='button' class='btn btn-sm btn-outline-secondary py-0 btn-case-delete-no'>${app.utils.t('No')}</button>`
		: `<button type='button' class='btn btn-sm btn-outline-danger py-0 btn-case-delete'>${app.utils.t('Delete')}</button>`;
	    return `<fieldset ${canEdit ? '' : 'disabled'}>
		<div class='row g-2 mb-2'>
		    <div class='col-md-7'><label class='form-label small mb-0' for='case-name'>${app.utils.t('Name')}</label><input type='text' id='case-name' class='form-control form-control-sm' value='${app.utils.escapeHtml(c.name)}' maxlength='200'></div>
		    <div class='col-md-5'><label class='form-label small mb-0' for='case-tools'>${app.utils.t('Tool calls')}</label><select id='case-tools' class='form-select form-select-sm'>${modes}</select></div>
		</div>
		<div class='row g-2 mb-2'>
		    <div class='col-md-6'><label class='form-label small mb-0' for='case-vars'>${app.utils.t('Inputs: the first variables, as JSON')}</label><textarea id='case-vars' class='form-control form-control-sm font-monospace' rows='4'>${app.utils.escapeHtml(JSON.stringify(c.vars || {}, null, 2))}</textarea></div>
		    <div class='col-md-6'><label class='form-label small mb-0' for='case-mocks'>${app.utils.t('Recorded tool results ({:n}), as JSON', { n: (c.mocks || []).length })}</label><textarea id='case-mocks' class='form-control form-control-sm font-monospace' rows='4'>${app.utils.escapeHtml(JSON.stringify(c.mocks || [], null, 2))}</textarea></div>
		</div>
		${(c.steps || []).length ? `<div class='small mb-1'>${muted(app.utils.t('Recorded, not run in a test: {:steps}', { steps: app.utils.escapeHtml(c.steps.join(', ')) }))}</div>` : ''}
		${(c.notes || []).map((n) => `<div class='small mb-1'>${muted('<i class="bi bi-info-circle me-1"></i>' + app.utils.escapeHtml(n))}</div>`).join('')}
		<div class='debug-panel-title mb-1'>${app.utils.t('Checks')}</div>
		${(c.checks || []).map((k, i) => this.checkHtml(k, i)).join('')}
		<select class='form-select form-select-sm w-auto tests-add-check mb-2' aria-label='${app.utils.t('Add a check')}'><option value=''>${app.utils.t('Add a check…')}</option>${types}</select>
		</fieldset>
		<div class='d-flex align-items-center gap-1'>
		    ${canEdit ? `<button type='button' class='btn btn-sm btn-primary py-0 btn-case-save'>${app.utils.t('Save')}</button>` : ''}
		    <button type='button' class='btn btn-sm btn-outline-secondary py-0 btn-case-cancel'>${canEdit ? app.utils.t('Cancel') : app.utils.t('Close')}</button>
		    <span class='ms-auto d-inline-flex align-items-center gap-1'>${del}</span>
		</div>`;
	}

	//what the form says now, into this.editing (the JSON texts kept as text until saved: raw*)
	readForm() {
	    const c = this.editing;
	    if (!c || !this.find('#case-name'))
		return;
	    c.name = this.find('#case-name').value;
	    c.tools = this.find('#case-tools').value;
	    try {
		c.vars = JSON.parse(this.find('#case-vars').value || '{}');
	    } catch (e) {}
	    try {
		c.mocks = JSON.parse(this.find('#case-mocks').value || '[]');
	    } catch (e) {}
	    this.el.querySelectorAll('.tests-detail [data-field]').forEach((f) => {
		const k = c.checks[Number(f.dataset.i)];
		if (k)
		    k[f.dataset.field] = f.type === 'checkbox' ? f.checked : f.value;
	    });
	    this.el.querySelectorAll('.tests-detail [data-arg]').forEach((f) => {
		const k = c.checks[Number(f.dataset.i)];
		if (k && k.args && k.args[Number(f.dataset.a)])
		    k.args[Number(f.dataset.a)][f.dataset.arg] = f.value;
	    });
	}

	saveCase() {
	    this.readForm();
	    const c = this.editing;
	    let vars;
	    let mocks;
	    try {
		vars = JSON.parse(this.find('#case-vars').value || '{}');
		mocks = JSON.parse(this.find('#case-mocks').value || '[]');
	    } catch (e) {
		app.utils.toastText('error', app.utils.t('Not saved'), app.utils.t('Inputs and Recorded tool results must be valid JSON: {:error}', { error: e.message }));
		return;
	    }
	    app.utils.post(this.o.urls.save, { case_id: c.id || '', case: JSON.stringify({ name: c.name, vars: vars, tools: c.tools, mocks: mocks, checks: c.checks }) })
		.then(() => {
		    app.utils.toastText('success', app.utils.t('Saved'), app.utils.t('The test case is saved'));
		    this.editing = null;
		    this.refresh();
		})
		.catch((err) => app.utils.toastText('error', app.utils.t('Not saved'), err.data?.error || app.utils.t('The test case could not be saved')));
	}

	deleteCase() {
	    const url = this.o.urls.del + (this.o.urls.del.includes('?') ? '&' : '?') + 'case=' + encodeURIComponent(this.editing.id);
	    app.utils.post(url).then(() => {
		this.editing = null;
		this.refresh();
	    }).catch((err) => app.utils.toastText('error', app.utils.t('Not deleted'), err.data?.error || app.utils.t('The test case could not be deleted')));
	}

	/* ---------------- a run ---------------- */
	//once the changes are saved: what runs is the saved draft
	start() {
	    this.o.whenSaved(() => {
		app.utils.post(this.o.urls.start).then((resp) => {
		    this.runId = resp.run.id;
		    this.editing = null;
		    this.detail = null;
		    this.refresh();
		}).catch((err) => app.utils.toastText('error', app.utils.t('Not started'), err.data?.error || app.utils.t('The tests could not be started')));
	    });
	}

	stop() {
	    const url = this.o.urls.stop + (this.o.urls.stop.includes('?') ? '&' : '?') + 'run=' + encodeURIComponent((this.data.runs[0] || {}).id || '');
	    app.utils.post(url).catch(() => {}).finally(() => this.refresh());
	}

	setRequired(on) {
	    app.utils.post(this.o.urls.required, { required: on ? 1 : 0 }).catch((err) => app.utils.toastText('error', app.utils.t('Not changed'), err.data?.error || app.utils.t('The setting could not be changed'))).finally(() => this.refresh());
	}
    }

    return WfTests;
})();
