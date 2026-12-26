if (!window.app)
    window.app = {};

//CLD: 2026-12-26T14:00:00+02:00: the designer's two dialogs about one step (its toolbar; app.Workflow options onRunStep, onPinStep):
//
//   app.wfStepTools.run({ step, listUrl, runUrl, onStarted(execution) })     Run only this step: the earlier run whose variables it gets, then WorkflowController::step_run
//   app.wfStepTools.pin({ step, resultUrl, onPin(pinned) })                  Pin its result: the variables it sets (JSON) and the output it takes, first those of its last run
//                                                                             (WorkflowController::step_result); onPin(null): unpinned
//step: the designer's step (wfid, title, pinned). The draft is saved before (the page's autosave)
window.app.wfStepTools = (function() {
    const esc = (v) => app.utils.escapeHtml(v);
    const withParams = (url, params) => url + (url.includes('?') ? '&' : '?') + new URLSearchParams(params).toString();

    //a dialog removed once closed; `buttons`: the footer's HTML
    function dialog(title, body, buttons, large) {
	const el = app.utils.el('div', 'modal fade');
	el.tabIndex = -1;
	el.innerHTML = `
	    <div class="modal-dialog ${large ? 'modal-lg' : ''} modal-dialog-scrollable">
		<div class="modal-content">
		    <div class="modal-header">
			<h5 class="modal-title text-truncate">${esc(title)}</h5>
			<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="${app.utils.t('Close')}"></button>
		    </div>
		    <div class="modal-body">${body}</div>
		    <div class="modal-footer">${buttons}</div>
		</div>
	    </div>`;
	document.body.appendChild(el);
	const modal = bootstrap.Modal.getOrCreateInstance(el);
	el.addEventListener('hidden.bs.modal', () => {
	    modal.dispose();
	    el.remove();
	});
	modal.show();
	return { el, modal, find: (s) => el.querySelector(s) };
    }

    const cancel = () => `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">${app.utils.t('Cancel')}</button>`;

    function run(o) {
	const states = { end: app.utils.t('completed'), error: app.utils.t('error'), cancel: app.utils.t('cancelled') };
	const d = dialog(app.utils.t('Run only `{:step}`', { step: o.step.title }), `
	    <p>${app.utils.t('The step really runs: what it sends, creates or changes is real. The steps after it do not run.')}</p>
	    <label class="form-label" for="wf-step-run-from">${app.utils.t('With the variables of')}</label>
	    <select class="form-select" id="wf-step-run-from"><option value="">${app.utils.t('no run: without variables')}</option></select>
	    <div class="form-text">${app.utils.t('The variables as they were at the end of that run')}</div>
	    <div class="alert alert-danger py-2 mt-3 mb-0 d-none"></div>`,
	    `${cancel()}<button type="button" class="btn btn-primary btn-step-run"><i class="bi bi-play me-1"></i>${app.utils.t('Run the step')}</button>`);
	const select = d.find('select');
	$.getJSON(o.listUrl).done((resp) => {
	    const done = (resp.executions || []).filter((e) => states[e.state]);
	    done.forEach((e) => {
		const version = e.version === null ? app.utils.t('draft') : 'v' + e.version;
		select.add(new Option(`${e.started || e.created} (${e.trigger}, ${version}, ${states[e.state]}${e.only_step ? ', ' + app.utils.t('one step') : ''})`, e.id));
	    });
	    //the last whole run
	    const pick = done.find((e) => !e.only_step) || done[0];
	    if (pick)
		select.value = pick.id;
	});
	d.find('.btn-step-run').addEventListener('click', (e) => {
	    const btn = e.currentTarget;
	    btn.disabled = true;
	    app.utils.post(withParams(o.runUrl, { node: o.step.wfid, execution: select.value }))
		.then((resp) => {
		    d.modal.hide();
		    o.onStarted(resp.execution);
		})
		.catch((err) => {
		    btn.disabled = false;
		    const box = d.find('.alert');
		    box.textContent = err.data?.error || app.utils.t('The step could not be started');
		    box.classList.remove('d-none');
		});
	});
    }

    function pin(o) {
	const old = o.step.pinned || null;
	const d = dialog(app.utils.t('Pinned result of `{:step}`', { step: o.step.title }), `
	    <p>${app.utils.t('While it is pinned, runs of the draft use this result and the step does not run. A published version never uses it. Everyone who can open the workflow sees it.')}</p>
	    <div class="d-flex align-items-center mb-1">
		<label class="form-label mb-0" for="wf-step-pin-vars">${app.utils.t('Variables it sets (JSON)')}</label>
		<button type="button" class="btn btn-sm btn-light border ms-auto btn-pin-last"><i class="bi bi-clock-history me-1"></i>${app.utils.t('Take from the last run')}</button>
	    </div>
	    <textarea class="form-control font-monospace small" id="wf-step-pin-vars" rows="14" spellcheck="false"></textarea>
	    <div class="form-text wf-pin-from"></div>
	    <div class="mt-3 d-none wf-pin-port"><label class="form-label" for="wf-step-pin-port">${app.utils.t('Continue on the output')}</label><select class="form-select" id="wf-step-pin-port"></select></div>
	    <div class="alert alert-danger py-2 mt-3 mb-0 d-none"></div>`,
	    `${old ? `<button type="button" class="btn btn-outline-danger me-auto btn-unpin">${app.utils.t('Unpin')}</button>` : ''}${cancel()}<button type="button" class="btn btn-primary btn-pin"><i class="bi bi-pin-angle me-1"></i>${app.utils.t('Pin')}</button>`, true);
	const text = d.find('textarea'), port = d.find('select'), from = d.find('.wf-pin-from');
	let info = { names: [], outputs: [], max: 262144 };
	let source = old ? { from: old.from || null, at: old.at || null } : { from: null, at: null };

	const problem = (message) => {
	    const box = d.find('.alert');
	    box.textContent = message || '';
	    box.classList.toggle('d-none', !message);
	};
	const show = (variables, at) => {
	    //an empty object comes back as [] (PHP)
	    text.value = JSON.stringify(Array.isArray(variables) ? {} : variables, null, 2);
	    from.textContent = at ? app.utils.t('From the run of {:time}', { time: at }) : '';
	};
	//what the last run gave; `asked`: by the button (else the first time only)
	const load = (asked) => $.getJSON(withParams(o.resultUrl, { node: o.step.wfid }))
	    .done((resp) => {
		info = resp;
		if (!port.options.length)
		    (resp.outputs || []).forEach((label, i) => port.add(new Option(label, i)));
		d.find('.wf-pin-port').classList.toggle('d-none', port.options.length < 2);
		if (!asked && old) {
		    port.value = String(old.port || 0);
		    return;
		}
		const r = resp.result;
		if (r && r.variables !== null) {
		    source = { from: r.from, at: r.at };
		    show(r.variables, r.at);
		    port.value = String(r.port || 0);
		    problem('');
		    return;
		}
		if (asked)
		    problem(r ? app.utils.t('What the step gave is too large to pin') : app.utils.t('The step has not finished in any run yet'));
		else
		    show(Object.fromEntries((resp.names || []).map((n) => [ n, null ])), null);
	    })
	    .fail(() => problem(app.utils.t('The last run could not be read')));

	if (old)
	    show(old.variables || {}, old.at);
	load(false);
	d.find('.btn-pin-last').addEventListener('click', () => load(true));
	//written by hand: no longer that run's
	text.addEventListener('input', () => {
	    source = { from: null, at: null };
	    from.textContent = '';
	});
	d.find('.btn-unpin')?.addEventListener('click', () => {
	    d.modal.hide();
	    o.onPin(null);
	});
	d.find('.btn-pin').addEventListener('click', () => {
	    let variables;
	    try {
		variables = JSON.parse(text.value.trim() || '{}');
	    } catch (err) {
		problem(app.utils.t('Not JSON: {:error}', { error: err.message }));
		return;
	    }
	    if (!variables || typeof variables !== 'object' || Array.isArray(variables)) {
		problem(app.utils.t('An object is expected: { "variable": value }'));
		return;
	    }
	    const bad = Object.keys(variables).find((k) => !/^[A-Za-z_][A-Za-z0-9_]*$/.test(k));
	    if (bad !== undefined) {
		problem(app.utils.t('`{:name}` cannot be the name of a variable', { name: bad }));
		return;
	    }
	    const pinned = Object.assign({ port: Number(port.value || 0), variables }, source.from ? source : {});
	    if (new TextEncoder().encode(JSON.stringify(pinned)).length > info.max) {
		problem(app.utils.t('Too large to pin: at most {:size}', { size: Math.round(info.max / 1024) + ' KB' }));
		return;
	    }
	    d.modal.hide();
	    o.onPin(pinned);
	});
    }

    return { run, pin };
})();
