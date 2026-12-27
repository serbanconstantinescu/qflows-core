if (!window.app)
    window.app = {};

//the designer's Run and Executions panel, a class as app.Workflow:
//
//   const executions = new app.WfExecutions(panel, options);     (the panel element: .exec-panel, or its selector)
//
//Run starts the saved workflow at its trigger (WfNode::startNow; runs on the server after the answer); the panel lists the latest executions and shows one (summary, log,
//variables), refreshed every 2 s while one is new / running; an execution of the draft that has finished can be deleted, or all of them (asked again in place);
//one that is new / running / waiting can be killed (asked again in place; urls.kill: WorkflowController::execution_kill)
//options: urls { run, list, detail, del, delAll, kill }, canRun (the user may run the workflow), runTriggers (the triggers Run can start: fqnames), whenSaved(fn) (fn once the
//changes are saved: Run starts the saved draft), onOpen() / onClose() (the page: one bottom panel at a time, the one last open remembered).
//The page tells it of the steps: onDataChange(workflow, serialized) (the Run button's state; the first call is the saved state), markSaved(serialized) (autosave); `dirty`:
//changes not saved yet. Methods: run(), open(), close(), toggle(), refresh(), destroy(). One per designer page: a new one destroys the previous one (its timer stopped, its
//listeners removed).
//onShow(run): the selected execution's steps and connections (detail.run, WorkflowController::runStatus) for the canvas, refreshed with it; null when
//none is shown (the panel closed, the execution deleted). Opened with none selected: the latest one still running / waiting is selected (the live one on the canvas).
//The execution on the canvas (`shown`) stays when the panel is closed, refreshed every 2 s while it runs; showLive(): the latest one running / waiting is shown
//without opening the panel (the page, when the designer opens). A chip at the top of the canvas (options.chip(): the canvas element) says which one: a click opens it in the panel,
//its x takes the marks off (hide()).
//An AI step's trace in the details (urls.trace: WorkflowController::execution_trace): its visits, opened one loaded and followed while it runs; rounds collapsed, a tool call
//opens on its arguments and result (what is open stays over the refreshes: traceKeys); Run again with the same inputs (urls.again: execution_again, asked again in place); openTrace(execution, trace).
//The variables as a tree: each object / list opens and closes as the trace's rounds (closed at first; what is open stays over the refreshes: traceKeys)
//CLD: 2026-11-22T00:00:00Z: the server sends a view of them (WorkflowController::variablesView): a closed object / list is its size only, an open one its first 100 entries
//(Show more: 100 more, varMore), a long text its start (Show all); the paths open and the counts shown go with each load (varsQuery), so a large run stays light to refresh
//CLD: 2026-11-28T10:00:00Z: loaded again when an execution of this workflow changes (app.live: execution::changed, options.wf; at most once a LIVE_MIN ms, the last change
//not lost) and after the live events were away (live::resync); the 2 s timer only while they are not connected, else every SAFETY ms
window.app.WfExecutions = (function() {
    //the one of the current designer page
    let current = null;

    const active = (state) => state === 'new' || state === 'run';
    const LIVE_MIN = 1000;
    const SAFETY = 30000;
    const NS = '.wfexecutions';

    //the published version an execution ran, or the draft
    const versionLabel = (e) => e.version === null || e.version === undefined ? '(' + app.utils.t('draft') + ')' : '(v' + e.version + ')';

    function badge(state) {
	const colors = { end: 'success', error: 'danger', run: 'primary', new: 'info', sleep: 'warning', cancel: 'secondary' };
	const labels = { end: app.utils.t('completed'), run: app.utils.t('running'), sleep: app.utils.t('sleeping'), error: app.utils.t('error'), new: app.utils.t('new'), cancel: app.utils.t('cancelled') };
	return app.utils.badge(colors[state] || 'secondary', labels[state] || state);
    }

    //the trace: its state; an estimated cost or credits; a text cut; a tool call's approval
    function traceBadge(state) {
	const colors = { running: 'primary', waiting: 'warning', done: 'success', error: 'danger', stopped: 'secondary' };
	const labels = { running: app.utils.t('running'), waiting: app.utils.t('waiting for approval'), done: app.utils.t('done'), error: app.utils.t('failed'), stopped: app.utils.t('stopped') };
	return app.utils.badge(colors[state] || 'secondary', labels[state] || state);
    }

    const muted = (html) => `<span style='color: var(--qflows-debug-muted)'>${html}</span>`;
    const cutNote = (shown, full) => full ? `<div class='small' style='color: var(--qflows-debug-muted)'>${app.utils.t('Cut: the first {:shown} of {:n} characters', { shown: app.utils.escapeHtml(app.formatter.number(String(shown || '').length)), n: app.utils.escapeHtml(app.formatter.number(full)) })}</div>` : '';
    const block = (text) => `<pre class='mb-1 small' style='color: inherit; white-space: pre-wrap'>${app.utils.escapeHtml(text)}</pre>`;

    function approvalBadge(a, waiting) {
	if (!a)
	    return '';
	const by = a.by ? ' ' + app.utils.t('by {:name}', { name: a.by }) : '';
	const shown = { asked: waiting ? [ 'warning', app.utils.t('waiting for approval') ] : [ 'secondary', app.utils.t('not decided') ], approved: [ 'success', app.utils.t('approved') + by ], rejected: [ 'danger', app.utils.t('rejected') + by ],
	    expired: [ 'secondary', app.utils.t('not approved in time') ], 'not asked': [ 'secondary', app.utils.t('not asked: a limit stopped the agent') ] }[a.state] || [ 'secondary', a.state ];
	return app.utils.badge(shown[0], shown[1]);
    }

    class WfExecutions {
	constructor(panel, options) {
	    if (current)
		current.destroy();
	    current = this;

	    this.el = typeof panel === 'string' ? document.querySelector(panel) : panel;
	    this.o = Object.assign({ urls: {}, canRun: false, runTriggers: [], whenSaved: (fn) => fn(), onOpen: () => {}, onClose: () => {}, onShow: () => {}, chip: () => null, onCaseSaved: () => {} }, options || {});
	    //baseline: the last saved state (markSaved), current: the latest, dirty: changes not saved yet
	    this.baseline = null;
	    this.current = null;
	    this.dirty = false;
	    this.hasTrigger = false;
	    this.list = [];
	    this.selected = null;
	    this.detail = null;
	    this.timer = null;
	    //the execution on the canvas (its id, its details), whether the panel is open or not; the chip saying which
	    this.shown = null;
	    this.shownDetail = null;
	    this.chipEl = null;
	    //the traces: those loaded (id => with its rounds), being loaded, whether opened by the user (id => yes / no; not told: the only one of a run is open), the rounds and calls open, one to show
	    this.traces = {};
	    this.traceLoading = new Set();
	    this.traceOpen = new Map();
	    this.traceKeys = new Set();
	    this.traceToShow = null;
	    //CLD: 2026-12-23T01:30:00+02:00: the step selected on the canvas (showStep): its log lines are marked; the first one to be scrolled to once the details are shown
	    this.step = null;
	    this.stepToShow = false;
	    //the variables: entries shown of an open object / list, a text shown in full (key => count; 1 for a text)
	    this.varMore = new Map();
	    //the elements its listeners are on (removed by destroy)
	    this.bound = [];
	    //the live events: the last load (the safety timer), the throttle
	    this.loadedAt = 0;
	    this.liveTimer = null;
	    this.livePending = false;
	    if (this.el)
		app.live.on(this.el, 'execution::changed live::resync', (data, type) => {
		    if (current === this && (type !== 'execution::changed' || data.wf === this.o.wf))
			this.liveLoad();
		});

	    this.on($('.btn-run-wf'), 'click', (e) => {
		e.preventDefault();
		this.run();
	    });
	    this.on($('.btn-exec-toggle'), 'click', (e) => {
		e.preventDefault();
		this.toggle();
	    });
	    if (!this.el)
		return;
	    const $panel = $(this.el);
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.refresh();
	    }, '.btn-exec-refresh');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.close();
	    }, '.btn-exec-close');
	    this.on($panel, 'click', (e) => this.select(e.currentTarget.dataset.id), '.exec-row');
	    //delete an execution of the draft (asked again in place)
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.confirmDelete();
	    }, '.btn-exec-delete');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.remove();
	    }, '.btn-exec-delete-yes');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.renderDetail();
	    }, '.btn-exec-delete-no');
	    //delete all executions of the draft (asked again in place)
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.confirmDeleteAll();
	    }, '.btn-exec-delete-all');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.removeAll();
	    }, '.btn-exec-delete-all-yes');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.restoreDeleteAll();
	    }, '.btn-exec-delete-all-no');
	    //kill a new / running / waiting execution (asked again in place)
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.askKill = this.selected;
		this.renderDetail();
		const yes = this.find('.btn-exec-kill-yes');
		if (yes)
		    yes.focus();
	    }, '.btn-exec-kill');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.kill();
	    }, '.btn-exec-kill-yes');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.askKill = null;
		this.renderDetail();
	    }, '.btn-exec-kill-no');
	    //Run again (asked again in place; kept over the 2 s refresh while asked: askAgain)
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.askAgain = this.selected;
		this.renderDetail();
		const yes = this.find('.btn-exec-again-yes');
		if (yes)
		    yes.focus();
	    }, '.btn-exec-again');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.runAgain();
	    }, '.btn-exec-again-yes');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.askAgain = null;
		this.renderDetail();
	    }, '.btn-exec-again-no');
	    //CLD: 2026-12-26T14:00:00+02:00: a failed run continued from the step that failed: asked in place with which steps (urls.retry: WorkflowController::execution_retry)
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.askRetry = this.selected;
		this.renderDetail();
		this.find('.btn-exec-retry-go')?.focus();
	    }, '.btn-exec-retry');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.retry(e.currentTarget.dataset.steps);
	    }, '.btn-exec-retry-go');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.askRetry = null;
		this.renderDetail();
	    }, '.btn-exec-retry-no');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.explain();
	    }, '.btn-exec-explain');
	    //Save as test case
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.saveCase();
	    }, '.btn-exec-save-case');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.select(e.currentTarget.dataset.id);
	    }, '.exec-rerun-of');
	    //a trace, a round, a tool call opened or closed (the click comes before the element toggles)
	    this.on($panel, 'click', (e) => {
		const d = e.currentTarget.parentElement;
		const open = !d.open;
		if (d.dataset.trace) {
		    this.traceOpen.set(d.dataset.trace, open);
		    if (open && this.detail)
			this.loadTraces(this.detail);
		} else if (open) {
		    this.traceKeys.add(d.dataset.key);
		    //a variable's entries: loaded now
		    if (d.dataset.key.startsWith('v:') && this.selected)
			this.loadDetail(this.selected);
		} else {
		    this.traceKeys.delete(d.dataset.key);
		}
	    }, 'details[data-key] > summary');
	    this.on($panel, 'click', (e) => {
		e.preventDefault();
		this.varMore.set(e.currentTarget.dataset.key, Number(e.currentTarget.dataset.n));
		if (this.selected)
		    this.loadDetail(this.selected);
	    }, '.btn-var-more');
	}

	//a listener removed by destroy() (selector: delegated)
	on($el, type, fn, selector) {
	    if (selector)
		$el.on(type + NS, selector, fn);
	    else
		$el.on(type + NS, fn);
	    this.bound.push($el);
	}

	destroy() {
	    clearInterval(this.timer);
	    this.timer = null;
	    clearTimeout(this.liveTimer);
	    this.liveTimer = null;
	    this.bound.splice(0).forEach(($el) => $el.off(NS));
	    //the chip goes with it
	    if (this.chipEl)
		this.chipEl.remove();
	    this.chipEl = null;
	    if (current === this)
		current = null;
	}

	/* ---------------- the steps (told by the page) ---------------- */
	onDataChange(workflow, serialized) {
	    if (this.baseline === null)
		this.baseline = serialized;
	    this.current = serialized;
	    this.dirty = serialized !== this.baseline;
	    //a trigger with a pinned result starts with it, whatever its type
	    this.hasTrigger = workflow.some((n) => n.isNode && (this.o.runTriggers.includes(n.fqname) || (n.pinned && n.fqname.startsWith('trigger::'))));
	    let tip = app.utils.t('Run (from the trigger; an Email trigger checks the mailbox now)');
	    if (!this.o.canRun)
		tip = app.utils.t('You may not run this workflow');
	    else if (!this.hasTrigger)
		tip = app.utils.t('This trigger cannot be run from here (it starts when its event happens)');
	    else if (this.dirty)
		tip = app.utils.t('Run (after the changes are saved)');
	    $('.btn-run-wf').attr('title', tip).toggleClass('opacity-50', !this.o.canRun || !this.hasTrigger);
	}

	//the state `serialized` is saved
	markSaved(serialized) {
	    this.baseline = serialized;
	    this.dirty = this.current !== null && this.current !== this.baseline;
	}

	/* ---------------- Run ---------------- */
	//started once the changes are saved (options.whenSaved)
	run() {
	    if (!this.o.canRun || !this.hasTrigger)
		return;
	    this.o.whenSaved(() => this.start());
	}

	start() {
	    app.utils.post(this.o.urls.run)
		.then((resp) => {
		    //nothing started (e.g. no new mail) -> the reason; several executions (one per message) -> the first is shown
		    if (!resp.execution) {
			app.utils.toastText('info', app.utils.t('Nothing started'), resp.message || app.utils.t('Nothing was started'));
			return;
		    }
		    const n = (resp.executions || []).length;
		    app.utils.toastText('success', app.utils.t('Started'), n > 1 ? app.utils.tn('{:n} execution started (one per message)', '{:n} executions started (one per message)', n) : app.utils.t('Execution started'));
		    this.open();
		    this.select(resp.execution);
		})
		.catch((err) => app.utils.toastText('error', app.utils.t('Not started'), err.data?.error || app.utils.t('The workflow could not be started')));
	}

	/* ---------------- the panel ---------------- */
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
	    //one bottom panel at a time (they share the same place), remembered
	    this.o.onOpen();
	    if (this.el.classList.contains('d-none')) {
		this.el.classList.remove('d-none');
		if (this.el.offsetHeight < 120)
		    this.el.style.height = '300px';
	    }
	    this.refresh();
	    if (!this.timer)
		this.timer = setInterval(() => this.tick(), 2000);
	}

	//the execution on the canvas stays (its timer too, while it runs: tick)
	close() {
	    if (this.el)
		this.el.classList.add('d-none');
	    this.o.onClose();
	}
	//the execution on the canvas while it runs, the panel open or not
	tick() {
	    //the page was left (pjax)
	    const here = !this.el || document.body.contains(this.el);
	    const open = !!this.el && here && this.isOpen();
	    const shownLive = here && !!this.shownDetail && active(this.shownDetail.state);
	    if (!open && !shownLive) {
		clearInterval(this.timer);
		this.timer = null;
		return;
	    }
	    //the live events load it (liveLoad)
	    if (app.live.connected() && Date.now() - this.loadedAt < SAFETY)
		return;
	    if (open && (this.list.some((e) => active(e.state)) || (this.detail && active(this.detail.state))))
		this.refresh();
	    //refresh() loads it when it is the one selected
	    if (shownLive && !(open && this.shown === this.selected))
		this.loadDetail(this.shown);
	}

	ensureTimer() {
	    if (!this.timer)
		this.timer = setInterval(() => this.tick(), 2000);
	}

	//an execution changed (app.live): what the panel and the canvas show, loaded again; at most once a LIVE_MIN ms, a change meanwhile loaded after it
	liveLoad() {
	    if (this.liveTimer) {
		this.livePending = true;
		return;
	    }
	    if (this.el && document.body.contains(this.el)) {
		const open = this.isOpen();
		if (open)
		    this.refresh();
		if (this.shown && !(open && this.shown === this.selected))
		    this.loadDetail(this.shown);
	    }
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
	    $.getJSON(this.o.urls.list).done((resp) => {
		this.list = resp.executions || [];
		this.renderList();
		//none selected: the one on the canvas, else the latest one running / waiting
		const live = this.list.find((e) => active(e.state) || e.state === 'sleep');
		const pick = this.selected ? null : (this.shown || (live && live.id));
		if (pick && this.isOpen())
		    this.select(pick);
	    });
	    if (this.selected)
		this.loadDetail(this.selected);
	}
	select(id) {
	    this.selected = id;
	    this.shown = id;
	    this.renderList();
	    this.loadDetail(id);
	}

	//the details of the one selected (the panel) and / or of the one on the canvas (its marks, the chip)
	loadDetail(id) {
	    this.loadedAt = Date.now();
	    $.getJSON(this.o.urls.detail, Object.assign({ execution: id }, this.varsQuery(id))).done((resp) => {
		const e = resp.execution;
		if (this.selected === id) {
		    this.detail = e;
		    this.renderDetail();
		}
		if (this.shown === id) {
		    this.shownDetail = e;
		    this.o.onShow(e.run || null);
		    this.renderChip();
		    if (active(e.state))
			this.ensureTimer();
		}
	    });
	}

	/* ---------------- the execution on the canvas ---------------- */
	//show execution `id` on the canvas (the panel not opened)
	show(id) {
	    this.shown = id;
	    this.loadDetail(id);
	}

	//the marks taken off the canvas (the chip's x; the execution deleted); selecting one in the panel shows it again
	hide() {
	    this.shown = null;
	    this.shownDetail = null;
	    this.o.onShow(null);
	    this.renderChip();
	}

	//the latest execution running / waiting, if any, on the canvas (the designer opened with the panel closed)
	showLive() {
	    $.getJSON(this.o.urls.list).done((resp) => {
		if (this.shown || this.isOpen() || current !== this)
		    return;
		const live = (resp.executions || []).find((e) => active(e.state) || e.state === 'sleep');
		if (live)
		    this.show(live.id);
	    });
	}

	//the chip at the top of the canvas: the state and start of the execution shown, x to hide it; none when none is shown
	renderChip() {
	    const e = this.shown ? this.shownDetail : null;
	    if (!e) {
		if (this.chipEl)
		    this.chipEl.remove();
		this.chipEl = null;
		return;
	    }
	    if (!this.chipEl || !document.body.contains(this.chipEl)) {
		const wrap = this.o.chip();
		if (!wrap)
		    return;
		const el = this.chipEl = document.createElement('div');
		el.className = 'wf-run-chip position-absolute top-0 start-50 translate-middle-x mt-3 d-flex align-items-center gap-2 px-2 py-1 small bg-body border rounded-pill shadow-sm text-nowrap';
		el.style.zIndex = 20;
		//not a pan of the canvas
		el.addEventListener('pointerdown', (ev) => ev.stopPropagation());
		el.addEventListener('click', (ev) => {
		    ev.preventDefault();
		    ev.stopPropagation();
		    if (ev.target.closest('.btn-run-chip-hide')) {
			this.hide();
			return;
		    }
		    const id = this.shown;
		    this.open();
		    if (id)
			this.select(id);
		});
		wrap.appendChild(el);
	    }
	    this.chipEl.innerHTML = `${badge(e.state)}<span role='button' title='${app.utils.t('Show it in the Executions panel')}'>${app.utils.t('Run of {:time}', { time: app.utils.escapeHtml(e.started || e.created || '-') })} <span class='text-body-secondary'>${app.utils.escapeHtml(versionLabel(e))}</span></span>`
		+ `<button type='button' class='btn btn-sm btn-link text-body-secondary p-0 lh-1 btn-run-chip-hide' title='${app.utils.t('Hide the marks of this run')}' aria-label='${app.utils.t('Hide')}'><i class='bi bi-x-lg'></i></button>`;
	}

	find(selector) {
	    return this.el ? this.el.querySelector(selector) : null;
	}

	renderList() {
	    const box = this.find('.exec-list');
	    if (!box)
		return;
	    if (!this.list.length) {
		box.innerHTML = `<div style='color: var(--qflows-debug-muted)'>${this.hasTrigger ? app.utils.t('No executions yet: use Run') : app.utils.t('No executions yet')}</div>`;
		return;
	    }
	    box.innerHTML = this.list.map((e) => `
		<div class='exec-row d-flex align-items-center gap-2 px-1 rounded${e.id === this.selected ? ' exec-selected' : ''}' data-id='${app.utils.escapeHtml(e.id)}' title='${app.utils.escapeHtml(e.error || '')}' style='cursor: pointer'>
		    ${badge(e.state)}${e.rerun_of ? ` <i class='bi bi-arrow-repeat' title='${app.utils.t('Run again with the inputs of another execution')}'></i>` : ''}${e.retry_of ? ` <i class='bi bi-skip-forward' title='${app.utils.t('Continues a failed execution')}'></i>` : ''}${e.only_step ? ` <i class='bi bi-1-circle' title='${app.utils.t('Only one step')}'></i>` : ''}
		    <span class='exec-time'>${app.utils.escapeHtml(e.started || e.created)}</span>
		    <span class='exec-what' style='color: var(--qflows-debug-muted)' title='${app.utils.escapeHtml(e.trigger + ' ' + versionLabel(e))}'>${app.utils.escapeHtml(e.trigger)} ${app.utils.escapeHtml(versionLabel(e))}</span>
		    <span class='exec-duration ms-auto' style='color: var(--qflows-debug-muted)'>${app.formatter.duration(e.duration)}</span>
		</div>`).join('');
	}

	renderDetail() {
	    const box = this.find('.exec-detail');
	    const e = this.detail;
	    if (!box || !e)
		return;
	    //CLD: 2026-12-12T12:00:00Z: the last lines only, those before counted (log_total: all of them)
	    const earlier = (e.log_total || 0) - (e.log || []).length;
	    //CLD: 2026-12-13T10:00:00Z: Download: the whole log as a text file (urls.log: WorkflowController::execution_log)
	    const download = this.o.urls.log && e.log_total ? `<a class='debug-icon-btn ms-auto' href='${app.utils.escapeHtml(this.o.urls.log + (this.o.urls.log.includes('?') ? '&' : '?') + 'execution=' + encodeURIComponent(e.id))}' download title='${app.utils.tn('Download the whole log ({:n} line)', 'Download the whole log ({:n} lines)', e.log_total)}'><i class='bi bi-download'></i></a>` : '';
	    const log = (earlier > 0 ? `<div class='small' style='color: var(--qflows-debug-muted)'>${app.utils.tn('{:n} earlier line not shown', '{:n} earlier lines not shown', earlier)}</div>` : '') + (e.log || []).map((l) => `<div class='debug-log-line' data-node='${app.utils.escapeHtml(l.node ?? '')}'><span style='color: var(--qflows-debug-muted)'>${app.utils.escapeHtml((l.time || '').slice(11))}</span> ${l.title ? `<span class='tag'>[${app.utils.escapeHtml(l.title)}]</span>` : ''}${app.utils.escapeHtml(l.message)}</div>`).join('');
	    //Delete: an execution of the draft that has finished (asked again in place: Yes / No)
	    const del = this.deletable(e) ? `<span class='exec-delete ms-auto flex-shrink-0'><button type='button' class='debug-icon-btn btn-exec-delete' title='${app.utils.t('Delete this execution')}'><i class='bi bi-trash'></i></button></span>` : '';
	    //Kill: one that is new / running / waiting (Kill? Yes / No; kept over the 2 s refresh while asked: askKill)
	    const kill = !this.killable(e) ? '' : `<span class='exec-kill ms-auto flex-shrink-0'>` + (this.askKill === e.id
		? `<span class='me-1'>${app.utils.t('Kill?')}</span><button type='button' class='debug-icon-btn btn-exec-kill-yes text-danger' title='${app.utils.t('Yes, stop it')}'><i class='bi bi-check-lg'></i></button><button type='button' class='debug-icon-btn btn-exec-kill-no' title='${app.utils.t('No')}'><i class='bi bi-x-lg'></i></button>`
		: `<button type='button' class='debug-icon-btn btn-exec-kill text-danger' title='${app.utils.t('Kill this execution')}'><i class='bi bi-stop-circle'></i></button>`) + `</span>`;
	    //Run again: one that has finished, by a user who may run the workflow; the one it ran again; its position kept over a refresh
	    const again = !this.againable(e) ? '' : `<span class='exec-again d-inline-flex align-items-center'>` + (this.askAgain === e.id
		? `<span class='me-1'>${app.utils.t('Run again on the current draft? Its tools run again too.')}</span><button type='button' class='debug-icon-btn btn-exec-again-yes' title='${app.utils.t('Yes, run it again')}'><i class='bi bi-check-lg'></i></button><button type='button' class='debug-icon-btn btn-exec-again-no' title='${app.utils.t('No')}'><i class='bi bi-x-lg'></i></button>`
		: `<button type='button' class='debug-icon-btn btn-exec-again' title='${app.utils.t('Run again with the same inputs, on the current draft')}'><i class='bi bi-arrow-repeat'></i></button>`) + `</span>`;
	    const retry = this.retryHtml(e) + this.explainHtml(e);
	    //Save as test case; a test's execution says so
	    const saveCase = this.againable(e) && !e.retry_of && this.o.urls.saveCase ? `<button type='button' class='debug-icon-btn btn-exec-save-case' title='${app.utils.t('Save as test case: its inputs and tool results')}'><i class='bi bi-clipboard-plus'></i></button>` : '';
	    const from = e.test_run ? ', ' + app.utils.t('a test') : e.rerun_of ? `, <a href='#' class='exec-rerun-of' data-id='${app.utils.escapeHtml(e.rerun_of)}'>${app.utils.t('run again of another execution')}</a>`
		: e.retry_of ? `, <a href='#' class='exec-rerun-of' data-id='${app.utils.escapeHtml(e.retry_of)}'>${app.utils.t('continues a failed execution')}</a>` : e.only_step ? ', ' + app.utils.t('only one step') : '';
	    const later = e.retried_by ? `, <a href='#' class='exec-rerun-of' data-id='${app.utils.escapeHtml(e.retried_by)}'>${app.utils.t('continued in another execution')}</a>` : '';
	    const top = box.scrollTop;
	    box.innerHTML = `
		<div class='mb-1 d-flex flex-wrap align-items-center gap-1'><span>${badge(e.state)} <span style='color: var(--qflows-debug-muted)'>${app.utils.escapeHtml(e.trigger)} ${app.utils.escapeHtml(versionLabel(e))}, ${app.utils.t('started {:time}', { time: app.utils.escapeHtml(e.started || e.created || '-') })}${e.duration !== null ? ', ' + app.formatter.duration(e.duration) : ''}${e.wake_at ? ', ' + app.utils.t('wakes at {:time}', { time: app.utils.escapeHtml(e.wake_at) }) : ''}${from}${later}</span></span><span class='ms-auto d-inline-flex align-items-center gap-1'>${saveCase}${retry}${again}${del}${kill}</span></div>
		${e.error ? `<div class='text-danger mb-1'>${app.utils.escapeHtml(e.error)}</div>` : ''}
		${this.tracesHtml(e)}
		<div class='debug-panel-title mt-2 mb-1 d-flex align-items-center'>${app.utils.t('Log')}${download}</div>
		${log || `<div style='color: var(--qflows-debug-muted)'>(${app.utils.t('empty')})</div>`}
		<div class='debug-panel-title mt-2 mb-1'>${app.utils.t('Variables')}</div>
		${this.varsHtml(e)}`;
	    box.scrollTop = top;
	    this.markStep();
	    this.loadTraces(e);
	    if (this.traceToShow) {
		const el = box.querySelector(`details[data-trace='${CSS.escape(this.traceToShow)}']`);
		if (el) {
		    el.scrollIntoView({ block: 'nearest' });
		    this.traceToShow = null;
		}
	    }
	}

	//step `id` selected on the canvas (null: none): its lines in the log marked, the first one shown
	showStep(id) {
	    this.step = id;
	    this.stepToShow = id !== null;
	    if (this.isOpen() && this.detail)
		this.markStep();
	}

	//the scroll is once per selection: the details are drawn again while the execution runs
	markStep() {
	    const lines = [ ...this.el.querySelectorAll('.exec-detail .debug-log-line') ].filter((l) => {
		const mark = this.step !== null && l.dataset.node === this.step;
		l.classList.toggle('exec-step-line', mark);
		return mark;
	    });
	    if (this.stepToShow && lines.length)
		lines[0].scrollIntoView({ block: 'nearest' });
	    this.stepToShow = false;
	}

	/* ---------------- the variables ---------------- */
	//the variables of execution `e` (a view: [ [ name, view ], ... ]), each one a line; an object or a list a <details> (its keys / items inside)
	varsHtml(e) {
	    const vars = Array.isArray(e.variables) ? e.variables : [];
	    if (!vars.length)
		return muted('(' + app.utils.t('none') + ')');
	    return `<div class='small' style='font-family: var(--bs-font-monospace)'>${vars.map(([ name, v ]) => this.valueHtml(`v:${e.id}:${encodeURIComponent(name)}`, name, v)).join('')}</div>`;
	}

	//what the server is to send of execution `id`'s variables: the paths open, the counts shown ({ open, more }, JSON)
	varsQuery(id) {
	    const pre = `v:${id}:`;
	    const path = (key) => key.slice(pre.length).split('/').map(decodeURIComponent);
	    const open = [ ...this.traceKeys ].filter((k) => k.startsWith(pre)).map(path);
	    const more = [ ...this.varMore ].filter(([ k ]) => k.startsWith(pre)).map(([ k, n ]) => [ path(k), n ]);
	    return { open: JSON.stringify(open), more: JSON.stringify(more) };
	}

	//view `v` (variablesView) of the value named `name` (a key, an index); `key`: where it is in the variables (traceKeys)
	valueHtml(key, name, v) {
	    const label = `<span class='tag'>${app.utils.escapeHtml(name)}</span>`;
	    const ekey = app.utils.escapeHtml(key);
	    if (!('n' in v)) {
		const cut = v.cut ? ` ${muted('... ' + app.utils.tn('{:n} character', '{:n} characters', v.cut))}` + (v.more ? ` <a href='#' class='btn-var-more' data-key='${ekey}' data-n='1'>${app.utils.t('Show all')}</a>` : '') : '';
		return `<div style='white-space: pre-wrap; word-break: break-word'>${label}: ${app.utils.escapeHtml(JSON.stringify(v.v))}${cut}</div>`;
	    }
	    if (!v.n)
		return `<div>${label}: ${muted(v.list ? '[]' : '{}')}</div>`;
	    const open = this.traceKeys.has(key);
	    const entries = v.e || [];
	    const more = entries.length < v.n && v.e ? `<a href='#' class='btn-var-more' data-key='${ekey}' data-n='${entries.length + 100}'>${app.utils.t('Show more ({:shown} of {:n})', { shown: app.utils.escapeHtml(entries.length), n: app.utils.escapeHtml(v.n) })}</a>` : '';
	    return `<details data-key='${ekey}'${open ? ' open' : ''}>
		<summary style='cursor: pointer'>${label} ${muted(v.list ? '[ ' + app.utils.tn('{:n} item', '{:n} items', v.n) + ' ]' : '{ ' + app.utils.tn('{:n} key', '{:n} keys', v.n) + ' }')}</summary>
		<div class='ps-3'>${v.e ? entries.map(([k, x]) => this.valueHtml(`${key}/${encodeURIComponent(k)}`, k, x)).join('') + more : (open ? muted(app.utils.t('Loading…')) : '')}</div>
	    </details>`;
	}

	/* ---------------- an AI step's trace ---------------- */
	//whether trace `t` of execution `e` is open
	traceIsOpen(t, e) {
	    return this.traceOpen.has(t.id) ? this.traceOpen.get(t.id) : (e.traces || []).length === 1;
	}

	//the open traces not loaded, or changed since (one that runs: at each refresh); shown again when they arrive
	loadTraces(e) {
	    (e.traces || []).filter((t) => this.traceIsOpen(t, e)).forEach((t) => {
		const have = this.traces[t.id];
		if ((have && have.updated === t.updated) || this.traceLoading.has(t.id) || !this.o.urls.trace)
		    return;
		this.traceLoading.add(t.id);
		$.getJSON(this.o.urls.trace, { execution: e.id, trace: t.id })
		    .done((resp) => {
			this.traces[t.id] = resp.trace;
		    })
		    .fail(() => {
			this.traces[t.id] = Object.assign({}, t, { rounds: [], missing: true });
		    })
		    .always(() => {
			this.traceLoading.delete(t.id);
			if (this.detail && this.detail.id === e.id)
			    this.renderDetail();
		    });
	    });
	}

	//the visits of the AI steps; none: nothing
	tracesHtml(e) {
	    if (!(e.traces || []).length)
		return '';
	    const more = e.traces_total > e.traces.length ? `<div class='small' style='color: var(--qflows-debug-muted)'>${app.utils.t('The first {:shown} of {:n} visits', { shown: app.utils.escapeHtml(e.traces.length), n: app.utils.escapeHtml(e.traces_total) })}</div>` : '';
	    return `<div class='debug-panel-title mt-2 mb-1'>${app.utils.t('Agent trace')}</div>${e.traces.map((t) => this.traceHtml(t, e)).join('')}${more}`;
	}

	traceHtml(t, e) {
	    const totals = t.totals || {};
	    const money = app.formatter.cost(totals.cost, true);
	    const parts = [ app.utils.escapeHtml(t.provider + (t.model ? ' ' + t.model : '')), app.utils.tn('{:n} round', '{:n} rounds', totals.rounds, { n: app.formatter.number(totals.rounds) }), app.utils.tn('{:n} tool call', '{:n} tool calls', totals.tool_calls, { n: app.formatter.number(totals.tool_calls) }) + (totals.write_calls ? ', ' + app.utils.tn('{:n} write', '{:n} writes', totals.write_calls, { n: app.formatter.number(totals.write_calls) }) : ''),
		app.utils.t('{:input} + {:output} tokens', { input: app.formatter.number(totals.input_tokens), output: app.formatter.number(totals.output_tokens) }) ];
	    //Continue the conversation: what the step was given (a summary made now: its tokens are in the run's usage, not in these rounds)
	    if (t.conversation)
		parts.push((t.conversation.summary ? app.utils.tn('{:n} earlier turn and a summary', '{:n} earlier turns and a summary', t.conversation.turns, { n: app.formatter.number(t.conversation.turns) }) : app.utils.tn('{:n} earlier turn', '{:n} earlier turns', t.conversation.turns, { n: app.formatter.number(t.conversation.turns) }))
		    + (t.conversation.summarized ? ', ' + app.utils.tn('{:n} summarized now ({:input} + {:output} tokens)', '{:n} summarized now ({:input} + {:output} tokens)', t.conversation.summarized.turns, { n: app.formatter.number(t.conversation.summarized.turns), input: app.formatter.number(t.conversation.summarized.tokens.input), output: app.formatter.number(t.conversation.summarized.tokens.output) }) : ''));
	    parts.push(money ? app.utils.escapeHtml(money) + (t.system ? '' : ' (' + app.utils.t('estimated') + ')') : `<span title='${app.utils.t('Set the prices of this model: on the step, or in AI policy')}'>${app.utils.t('cost not known')}</span>`);
	    if (t.duration !== null)
		parts.push(app.utils.escapeHtml(app.formatter.duration(t.duration)));
	    const open = this.traceIsOpen(t, e);
	    const data = this.traces[t.id];
	    let body = '';
	    if (open && data)
		body = data.missing ? muted(app.utils.t('This trace could not be loaded')) : (data.rounds || []).map((r) => this.roundHtml(t, r)).join('') || muted(app.utils.t('No call to the model yet'));
	    else if (open)
		body = muted(app.utils.t('Loading…'));
	    return `<details class='mb-1' data-key='${app.utils.escapeHtml(t.id)}' data-trace='${app.utils.escapeHtml(t.id)}'${open ? ' open' : ''}>
		<summary style='cursor: pointer'>${traceBadge(t.state)} <span class='tag'>[${app.utils.escapeHtml(t.step)}${t.visit > 1 ? ' #' + app.utils.escapeHtml(t.visit) : ''}]</span> ${muted(parts.join(', '))}</summary>
		<div class='ps-3 pt-1'>${t.error ? `<div class='text-danger mb-1'>${app.utils.escapeHtml(t.error)}</div>` : ''}${body}</div>
	    </details>`;
	}

	roundHtml(t, r) {
	    const key = `${t.id}:r${r.n}`;
	    const tokens = r.tokens || {};
	    const calls = r.calls || [];
	    const money = app.formatter.cost(r.cost, true);
	    const parts = [ app.utils.escapeHtml(r.model), app.utils.t('{:n} tokens', { n: app.formatter.tokens(tokens) }) ];
	    if (money)
		parts.push(app.utils.escapeHtml(money));
	    parts.push(app.utils.escapeHtml(app.formatter.duration(r.duration_ms)));
	    if (calls.length)
		parts.push(app.utils.tn('{:n} tool call', '{:n} tool calls', calls.length));
	    const asked = calls.filter((c) => c.approval).length;
	    if (asked)
		parts.push(app.utils.t('{:n} asked for approval', { n: asked }));
	    return `<details class='mb-1' data-key='${app.utils.escapeHtml(key)}'${this.traceKeys.has(key) ? ' open' : ''}>
		<summary style='cursor: pointer'>${app.utils.t('Round {:n}', { n: app.utils.escapeHtml(r.n) })} ${muted(parts.join(', '))}${calls.some((c) => c.access === 'write') ? ' ' + app.utils.badge('warning', app.utils.t('write')) : ''}</summary>
		<div class='ps-3 pt-1'>
		    ${r.text ? block(r.text) + cutNote(r.text, r.text_length) : ''}
		    ${calls.map((c, i) => this.callHtml(t, key, c, i)).join('')}
		</div>
	    </details>`;
	}

	callHtml(t, roundKey, c, i) {
	    const key = `${roundKey}:c${i}`;
	    const waiting = t.state === 'waiting';
	    const a = c.approval;
	    const decided = a && (a.by || a.at || a.comment) ? `<div class='small mb-1'>${muted(app.utils.t('Decision:'))} ${app.utils.escapeHtml(a.state)}${a.by ? ' ' + app.utils.t('by {:name}', { name: app.utils.escapeHtml(a.by) }) : ''}${a.at ? ', ' + app.utils.escapeHtml(a.at) : ''}${a.comment ? ': ' + app.utils.escapeHtml(a.comment) : ''}</div>` : '';
	    const result = c.result !== undefined ? block(c.result || '(' + app.utils.t('empty') + ')') + cutNote(c.result, c.result_length) : muted(a && a.state === 'asked' && waiting ? app.utils.t('Not run: waiting for approval') : app.utils.t('Not run'));
	    return `<details class='mb-1' data-key='${app.utils.escapeHtml(key)}'${this.traceKeys.has(key) ? ' open' : ''}>
		<summary style='cursor: pointer'><i class='bi bi-wrench'></i> <code>${app.utils.escapeHtml(c.tool)}</code> ${c.access === 'write' ? app.utils.badge('warning', app.utils.t('write')) : muted(app.utils.escapeHtml(c.access))}
		    ${approvalBadge(a, waiting)}${c.refused ? ' ' + app.utils.badge('danger', app.utils.t('stopped by a limit')) : ''}${c.error && !c.refused ? ` <span class='text-danger'>${app.utils.t('error')}</span>` : ''}
		    ${c.duration_ms !== undefined && c.result !== undefined && !(a && a.state !== 'approved') ? muted(app.utils.escapeHtml(app.formatter.duration(c.duration_ms))) : ''}${c.images ? ' ' + muted(app.utils.tn('{:n} image', '{:n} images', c.images, { n: app.utils.escapeHtml(c.images) })) : ''}</summary>
		<div class='ps-3 pt-1'>
		    ${decided}
		    <div class='small' style='color: var(--qflows-debug-muted)'>${app.utils.t('Arguments')}</div>
		    ${block(c.arguments || '{}')}${cutNote(c.arguments, c.arguments_length)}
		    <div class='small' style='color: var(--qflows-debug-muted)'>${app.utils.t('Result')}</div>
		    ${result}
		</div>
	    </details>`;
	}

	//the panel on execution `id`, its trace `trace` open (a link to a trace: WorkflowController::trace)
	openTrace(id, trace) {
	    if (trace) {
		this.traceOpen.set(trace, true);
		this.traceToShow = trace;
	    }
	    this.open();
	    this.select(id);
	}

	/* ---------------- run again ---------------- */
	//a finished execution, by a user who may run the workflow
	againable(e) {
	    //not one of a test run, nor of one step
	    return this.o.canRun && !!this.o.urls.again && !e.test_run && !e.only_step && ![ 'new', 'run', 'sleep' ].includes(e.state);
	}

	//CLD: 2026-12-26T14:00:00+02:00: how failed execution `e` can be continued (e.retry: WorkflowController::retryOptions): a button, asked again in place with which steps
	retryHtml(e) {
	    if (!e.retry || !this.o.canRun || !this.o.urls.retry || e.test_run)
		return '';
	    if (e.retry.problem)
		return `<span class='d-inline-flex opacity-50' title='${app.utils.escapeHtml(app.utils.t('It cannot be continued: {:reason}', { reason: e.retry.problem }))}'><i class='bi bi-skip-forward'></i></span>`;
	    if (this.askRetry !== e.id)
		return `<button type='button' class='debug-icon-btn btn-exec-retry' title='${app.utils.t('Continue from the step that failed, in a new run')}'><i class='bi bi-skip-forward'></i></button>`;
	    const now = e.retry.now || {};
	    const label = now.version === null ? app.utils.t('the current draft') : 'v' + now.version;
	    const go = (steps, text, title, off) => `<button type='button' class='btn btn-sm btn-outline-secondary py-0 px-2 btn-exec-retry-go' style='font-size: inherit' data-steps='${steps}' title='${app.utils.escapeHtml(title)}'${off ? ' disabled' : ''}>${app.utils.escapeHtml(text)}</button>`;
	    return `<span class='d-inline-flex align-items-center gap-1'><span>${app.utils.t('Continue from the failed step with:')}</span>`
		+ go('same', app.utils.t('the same steps'), app.utils.t('The steps as they were in this run'))
		+ `<span${now.problem ? ` title='${app.utils.escapeHtml(now.problem)}'` : ''}>${go('now', label, app.utils.t('The workflow as it is now, e.g. with the step corrected'), !!now.problem)}</span>`
		+ `<button type='button' class='debug-icon-btn btn-exec-retry-no' title='${app.utils.t('No')}'><i class='bi bi-x-lg'></i></button></span>`;
	}

	//CLD: 2026-12-27T19:00:00+02:00: why failed execution `e` failed: asked in the Assistant's panel, the execution pointed at (app.assistant.ask; options.canExplain: the Assistant is set
	//up, may read data, and the person may change the workflow)
	explainHtml(e) {
	    if (e.state !== 'error' || !this.o.canExplain || e.test_run)
		return '';
	    return `<button type='button' class='btn btn-sm btn-outline-secondary py-0 px-2 btn-exec-explain' style='font-size: inherit' title='${app.utils.t('Ask the Assistant why it failed and what to change')}'><i class='bi bi-stars me-1'></i>${app.utils.t('Explain')}</button>`;
	}

	explain() {
	    const e = this.detail;
	    if (!e || e.id !== this.selected)
		return;
	    app.assistant.ask(app.utils.t('Why did this run fail, and what should I change?'),
		[ { kind: 'execution', id: e.id, label: app.utils.t('Failed run, {:time}', { time: e.started || e.created || '' }) } ]);
	}

	retry(steps) {
	    const id = this.selected;
	    this.askRetry = null;
	    this.renderDetail();
	    if (!id)
		return;
	    const url = this.o.urls.retry + (this.o.urls.retry.includes('?') ? '&' : '?') + new URLSearchParams({ execution: id, steps: steps }).toString();
	    this.o.whenSaved(() => {
		app.utils.post(url)
		    .then((resp) => {
			app.utils.toastText('success', app.utils.t('Started'), app.utils.t('Continuing from the step that failed'));
			this.started(resp.execution);
		    })
		    .catch((err) => app.utils.toastText('error', app.utils.t('Not started'), err.data?.error || app.utils.t('The execution could not be continued')));
	    });
	}

	//execution `id` was just started: shown
	started(id) {
	    this.open();
	    this.select(id);
	    this.refresh();
	    this.ensureTimer();
	}

	//Save as test case: a finished execution that is not itself a test (the Tests panel: app.WfTests)
	saveCase() {
	    const id = this.selected;
	    if (!id || !this.o.urls.saveCase)
		return;
	    const url = this.o.urls.saveCase + (this.o.urls.saveCase.includes('?') ? '&' : '?') + 'execution=' + encodeURIComponent(id);
	    app.utils.post(url)
		.then((resp) => this.o.onCaseSaved(resp.case))
		.catch((err) => app.utils.toastText('error', app.utils.t('Not saved'), err.data?.error || app.utils.t('The test case could not be saved')));
	}

	//the selected execution's inputs, as a new execution, once the changes are saved (the change to compare); it is shown
	runAgain() {
	    const id = this.selected;
	    this.askAgain = null;
	    this.renderDetail();
	    if (!id)
		return;
	    const url = this.o.urls.again + (this.o.urls.again.includes('?') ? '&' : '?') + 'execution=' + encodeURIComponent(id);
	    this.o.whenSaved(() => {
		app.utils.post(url)
		    .then((resp) => {
			app.utils.toastText('success', app.utils.t('Started'), app.utils.t('Running again with the same inputs'));
			this.select(resp.execution);
			this.refresh();
			this.ensureTimer();
		    })
		    .catch((err) => app.utils.toastText('error', app.utils.t('Not started'), err.data?.error || app.utils.t('The execution could not be run again')));
	    });
	}

	//the canvas: hide()
	clearDetail() {
	    this.selected = null;
	    this.detail = null;
	    const box = this.find('.exec-detail');
	    if (box)
		box.innerHTML = `<span style='color: var(--qflows-debug-muted)'>${app.utils.t('Select an execution')}</span>`;
	}

	/* ---------------- kill ---------------- */
	//an execution that is new / running / waiting, by a user who may run the workflow
	killable(e) {
	    return this.o.canRun && !!this.o.urls.kill && [ 'new', 'run', 'sleep' ].includes(e.state);
	}

	//kills the selected execution; the list and the details are reloaded
	kill() {
	    const id = this.selected;
	    this.askKill = null;
	    if (!id)
		return;
	    const url = this.o.urls.kill + (this.o.urls.kill.includes('?') ? '&' : '?') + 'execution=' + encodeURIComponent(id);
	    app.utils.post(url)
		.then(() => app.utils.toastText('success', app.utils.t('Killed'), app.utils.t('The execution was stopped')))
		.catch((err) => app.utils.toastText('error', app.utils.t('Not killed'), err.data?.error || app.utils.t('The execution could not be killed')))
		.finally(() => this.refresh());
	}

	/* ---------------- delete ---------------- */
	//an execution of the draft (no version) that is not running or sleeping, by a user who may run the workflow
	deletable(e) {
	    return this.o.canRun && (e.version === null || e.version === undefined) && ![ 'new', 'run', 'sleep' ].includes(e.state);
	}

	//the trash button becomes `Delete? Yes / No`
	confirmDelete() {
	    const box = this.find('.exec-detail .exec-delete');
	    if (!box)
		return;
	    box.innerHTML = `<span class='me-1'>${app.utils.t('Delete?')}</span><button type='button' class='debug-icon-btn btn-exec-delete-yes text-danger' title='${app.utils.t('Yes, delete it')}'><i class='bi bi-check-lg'></i></button><button type='button' class='debug-icon-btn btn-exec-delete-no' title='${app.utils.t('No')}'><i class='bi bi-x-lg'></i></button>`;
	    box.querySelector('.btn-exec-delete-yes').focus();
	}

	//deletes the selected execution; the list and the details are updated
	remove() {
	    const id = this.selected;
	    if (!id)
		return;
	    const url = this.o.urls.del + (this.o.urls.del.includes('?') ? '&' : '?') + 'execution=' + encodeURIComponent(id);
	    app.utils.post(url)
		.then(() => {
		    this.list = this.list.filter((e) => e.id !== id);
		    //off the canvas
		    if (this.shown === id)
			this.hide();
		    if (this.selected === id)
			this.clearDetail();
		    this.renderList();
		    app.utils.toastText('success', app.utils.t('Deleted'), app.utils.t('Execution deleted'));
		})
		.catch((err) => {
		    app.utils.toastText('error', app.utils.t('Not deleted'), err.data?.error || app.utils.t('The execution could not be deleted'));
		    this.renderDetail();
		});
	}

	//the header's trash button becomes `Delete all? Yes / No`; restoreDeleteAll() puts it back
	confirmDeleteAll() {
	    const box = this.find('.exec-delete-all');
	    if (!box)
		return;
	    box.innerHTML = `<span class='me-1'>${app.utils.t('Delete all?')}</span><button type='button' class='debug-icon-btn btn-exec-delete-all-yes text-danger' title='${app.utils.t('Yes, delete all executions of the draft')}'><i class='bi bi-check-lg'></i></button><button type='button' class='debug-icon-btn btn-exec-delete-all-no' title='${app.utils.t('No')}'><i class='bi bi-x-lg'></i></button>`;
	    box.querySelector('.btn-exec-delete-all-yes').focus();
	}

	restoreDeleteAll() {
	    const box = this.find('.exec-delete-all');
	    if (box)
		box.innerHTML = `<button type='button' class='debug-icon-btn btn-exec-delete-all' title='${app.utils.t('Delete all executions of the draft (running / sleeping ones and those of published versions are kept)')}'><i class='bi bi-trash'></i></button>`;
	}

	//deletes all finished executions of the draft; the list is reloaded, the details cleared when the selected one is gone
	removeAll() {
	    app.utils.post(this.o.urls.delAll)
		.then((resp) => {
		    this.restoreDeleteAll();
		    if (this.detail && this.deletable(this.detail))
			this.clearDetail();
		    //off the canvas
		    if (this.shownDetail && this.deletable(this.shownDetail))
			this.hide();
		    this.refresh();
		    const n = resp.deleted || 0;
		    app.utils.toastText('success', app.utils.t('Deleted'), app.utils.tn('{:n} execution deleted', '{:n} executions deleted', n) + (resp.kept ? ', ' + app.utils.t('{:n} kept (running / sleeping or of a published version)', { n: resp.kept }) : ''));
		})
		.catch((err) => {
		    this.restoreDeleteAll();
		    app.utils.toastText('error', app.utils.t('Not deleted'), err.data?.error || app.utils.t('The executions could not be deleted'));
		});
	}
    }

    return WfExecutions;
})();
