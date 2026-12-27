<?php

$this->pageTitle = \V::t('Workflow: {:name}', [ 'name' => (string)$wf ]);

//we need to build a list of available nodes for the builder
//only their version here (WfNode::designerDefs, which builds them): the designer asks them when this tab does not have that version (nodeDefs below,
//WorkflowController::node_defs)
$nodeDefsVersion = \models\wf\WfNode::designerDefs(\V::app()->config('rt.account'))['version'];
$nodeDefsUrl = \V::app()->createUrl('/workflow/node_defs');
//the canvas of this page (mount: not one of a page loaded since, while the definitions were asked); hex only, safe in the script
$pageToken = bin2hex(random_bytes(6));

//canvas state comes from the query string; accept only numbers, as it is injected in JS
[ $__canvas_pan_x, $__canvas_pan_y, $__canvas_zoom ] = array_map(fn($key) => is_numeric(\V::app()->request->query[$key] ?? '') ? (string)(float)\V::app()->request->query[$key] : '',
    [ '__canvas_pan_x', '__canvas_pan_y', '__canvas_zoom' ]);

$nodeInitUrl = \V::app()->createUrl('/workflow/node_init', [ 'id' => $wf->_id ]);
//the form of a step, asked when its dialog opens
$nodeSchemaUrl = \V::app()->createUrl('/workflow/node_schema', [ 'id' => $wf->_id ]);
//CLD: 2026-12-26T23:00:00+02:00: a cURL command as the HTTP Request step's settings
$curlUrl = \V::app()->createUrl('/workflow/curl', [ 'id' => $wf->_id ]);
$exprUrl = \V::app()->createUrl('/workflow/expression', [ 'id' => $wf->_id ]);
//CLD: 2026-11-22T12:00:00+02:00: the PDF designer's preview (the PDF document step)
$pdfPreviewUrl = \V::app()->createUrl('/workflow/pdf_preview', [ 'id' => $wf->_id ]);
$runUrl = \V::app()->createUrl('/workflow/start', [ 'id' => $wf->_id ]);
$runTriggers = \util\JSON::encode(array_keys(array_filter(\models\wf\WfNode::getAll(), fn($d) => $d['type'] === 'trigger' && !empty($d['canRun']))));
$executionsUrl = \V::app()->createUrl('/workflow/executions', [ 'id' => $wf->_id ]);
$saveUrl = \V::app()->createUrl('/workflow/save', [ 'id' => $wf->_id ]);
//CLD: 2026-11-28T10:00:00Z: the draft's revision this page starts from (autosave sends it: WorkflowController::save), its last save asked when another one saved it (draft_state)
$draftRev = (int)$wf->draft_rev;
$draftStateUrl = \V::app()->createUrl('/workflow/draft_state', [ 'id' => $wf->_id ]);
$wfIdJs = (string)$wf->_id;
$executionUrl = \V::app()->createUrl('/workflow/execution', [ 'id' => $wf->_id ]);
$executionDeleteUrl = \V::app()->createUrl('/workflow/execution_delete', [ 'id' => $wf->_id ]);
$executionsDeleteUrl = \V::app()->createUrl('/workflow/executions_delete', [ 'id' => $wf->_id ]);
//Kill in the Executions panel
$executionKillUrl = \V::app()->createUrl('/workflow/execution_kill', [ 'id' => $wf->_id ]);
//an AI step's trace (app.WfExecutions), Run again; ?execution=&trace= (WorkflowController::trace): the panel opened on them
$executionTraceUrl = \V::app()->createUrl('/workflow/execution_trace', [ 'id' => $wf->_id ]);
$executionLogUrl = \V::app()->createUrl('/workflow/execution_log', [ 'id' => $wf->_id ]);
$executionAgainUrl = \V::app()->createUrl('/workflow/execution_again', [ 'id' => $wf->_id ]);
//CLD: 2026-12-26T14:00:00+02:00: a failed execution continued; one step run alone, its last result (app.wfStepTools)
$executionRetryUrl = \V::app()->createUrl('/workflow/execution_retry', [ 'id' => $wf->_id ]);
$stepRunUrl = \V::app()->createUrl('/workflow/step_run', [ 'id' => $wf->_id ]);
$stepResultUrl = \V::app()->createUrl('/workflow/step_result', [ 'id' => $wf->_id ]);
$openExecution = \util\Validator::rule('oid', (string)(\V::app()->request->query['execution'] ?? '')) ? (string)\V::app()->request->query['execution'] : '';
$openTrace = $openExecution !== '' && \util\Validator::rule('oid', (string)(\V::app()->request->query['trace'] ?? '')) ? (string)\V::app()->request->query['trace'] : '';
$canRun = \V::app()->user->can('Workflow::update', [ 'object' => $wf ]) ? 'true' : 'false';
//CLD: 2026-12-27T19:00:00+02:00: a failed execution explained by the Assistant, in its panel (as views/assistant/_designer_panel.php shows its conversation); it must be allowed to read data
$canExplain = !$viewVersion && $canRun === 'true' && \models\assistant\AssistantSettings::readsData($wf->aid)
    && \util\ai\ChatLoop::isReady(\V::app()->om->findOne('AssistantSettings', [ 'aid' => $wf->aid ])) ? 'true' : 'false';
//the version being viewed (?version, read-only: its steps on the canvas)
$activeVersion = $wf->publishedVersion();
$isPublished = $wf->status === \models\Workflow::PUBLISHED && $activeVersion !== null;
$draftChanged = $activeVersion !== null && !$wf->draftMatches($activeVersion);
$shown = $viewVersion ? $wf->forVersion($viewVersion) : $wf;
$readonly = $viewVersion ? 'true' : 'false';
//the step picker lists the advanced steps (User prefs hide_advanced_steps)
$showAdvancedSteps = empty(\V::app()->var('rt.prefs')['hide_advanced_steps']) ? 'true' : 'false';
$canUpdate = \V::app()->user->can('Workflow::update', [ 'object' => $wf ]);
$canPublish = \V::app()->user->can('Workflow::publish', [ 'object' => $wf ]);
$canDelete = \V::app()->user->can('Workflow::delete', [ 'object' => $wf ]);
$canDuplicate = \V::app()->user->can('Workflow::create', [ 'object' => \V::app()->om->create('Workflow', [ 'aid' => $wf->aid, 'project' => $wf->project ]) ]);

//the connection problems of the version shown (Workflow::validateFlow): marked on the nodes, counted in the header. The errors in the
//steps' settings (a draft is saved with them) are asked once the designer is shown (WorkflowController::step_issues, stepCheck below: validateSteps was the slowest
//part of this page) and marked until the step is changed (options.stepIssues)
$issues = $shown->validateFlow();
$issuesJs = \util\JSON::encode($issues);

//the Tests panel (app.WfTests; EvalController): its URLs, by action
$testsUrls = [];
foreach([ 'case_delete', 'case_from_execution', 'case_save', 'data', 'required', 'run_detail', 'run_stop', 'start' ] as $action)
    $testsUrls[$action] = \V::app()->createUrl('/eval/' . $action, [ 'id' => $wf->_id ]);

$stepIssuesUrl = \V::app()->createUrl('/workflow/step_issues', array_filter([ 'id' => $wf->_id, 'version' => $viewVersion ? $viewVersion->_id : null ]));


\V::app()->cs->addPageScript("
+function() {
    //CLD: 2026-12-23T01:30:00+02:00: null until the steps' definitions are here (nodeDefs): the page's buttons, links and autosave may ask for it before
    let designer = null;

    //Run + Executions panel: Run starts the saved workflow at its trigger step (runs in the daemon); the panel lists the latest executions and shows one (summary, log,
    //variables), refreshed every 2 s while one is new / running. The bottom panel last open (exec | debug; none when closed) is kept in localStorage (this browser) and
    //opened again when a designer opens
    const bottomPanel = {
	KEY: 'qflows.wf.bottom.panel',
	get() {
	    try {
		return localStorage.getItem(this.KEY) || '';
	    } catch (e) {
		return '';
	    }
	},
	set(name) {
	    try {
		if (name)
		    localStorage.setItem(this.KEY, name);
		else
		    localStorage.removeItem(this.KEY);
	    } catch (e) {}
	},
	//a panel closed: forgotten only when it is the one kept (the other one's open() closes this one first)
	closed(name) {
	    if (this.get() === name)
		this.set('');
	},
    };

    //a toast with plain texts
    const toast = (type, title, body) => app.utils.toast({ type: type, title: app.utils.escapeHtml(title), body: app.utils.escapeHtml(body), delay: 5000 });
    const csrf = () => $('meta[name=csrf-token]').attr('content');

    //Run and the Executions panel: app.WfExecutions (app.wfexecutions.js), the Debug panel: app.WfDebug (app.wfdebug.js;
    //was `debug`); one bottom panel at a time, the one last open remembered (bottomPanel)
    const exec = new app.WfExecutions(document.querySelector('.exec-panel'), {
	urls: { run: '{$runUrl}', list: '{$executionsUrl}', detail: '{$executionUrl}', del: '{$executionDeleteUrl}', delAll: '{$executionsDeleteUrl}', kill: '{$executionKillUrl}', trace: '{$executionTraceUrl}', retry: '{$executionRetryUrl}', log: '{$executionLogUrl}', again: '{$executionAgainUrl}', saveCase: '{$testsUrls['case_from_execution']}' },
	canRun: {$canRun},
	canExplain: {$canExplain},
	//CLD: 2026-11-28T10:00:00Z: its executions' live events (app.live: execution::changed)
	wf: '{$wfIdJs}',
	//the triggers Run can start
	runTriggers: {$runTriggers},
	//started once the changes are saved (autosave)
	whenSaved: (fn) => autosave.whenSaved(fn),
	onOpen: () => {
	    debug.close();
	    //the Tests panel
	    tests.close();
	    bottomPanel.set('exec');
	},
	//Save as test case: it opens in the Tests panel
	onCaseSaved: (saved) => {
	    toast('success', app.utils.t('Saved'), app.utils.t('Test case saved: choose what it must check'));
	    tests.open();
	    tests.refresh().done(() => tests.editCase(saved));
	},
	onClose: () => bottomPanel.closed('exec'),
	//the selected execution's steps and connections on the canvas (done, running, waiting, failed; null: none)
	onShow: (run) => designer && designer.setRun(run),
	//the chip of the execution shown, at the top of the canvas
	chip: () => document.getElementById('canvas-wrap'),
    });
    const debug = new app.WfDebug(document.querySelector('.wf-debug-panel'), {
	//step titles from the current steps (the designer keeps [name=nodes] up to date)
	steps: () => {
	    try {
		return Object.values(JSON.parse($('[name=nodes]').val() || '{}'));
	    } catch (err) {
		return [];
	    }
	},
	onShowNode: (id) => designer && designer.showNode(id),
	onOpen: () => {
	    exec.close();
	    //the Tests panel
	    tests.close();
	    bottomPanel.set('debug');
	},
	onClose: () => bottomPanel.closed('debug'),
    });
    //the Tests panel
    const tests = new app.WfTests(document.querySelector('.tests-panel'), {
	//CLD: 2026-11-28T10:00:00Z: its test runs' live events (app.live: testrun::changed)
	wf: '{$wfIdJs}',
	urls: { data: '{$testsUrls['data']}', detail: '{$testsUrls['run_detail']}', save: '{$testsUrls['case_save']}', del: '{$testsUrls['case_delete']}', start: '{$testsUrls['start']}', stop: '{$testsUrls['run_stop']}', required: '{$testsUrls['required']}' },
	whenSaved: (fn) => autosave.whenSaved(fn),
	onOpen: () => {
	    exec.close();
	    debug.close();
	    bottomPanel.set('tests');
	},
	onClose: () => bottomPanel.closed('tests'),
	onShowExecution: (execution, trace) => exec.openTrace(execution, trace),
    });

    //Publish and Duplicate act on the saved draft: with changes not saved yet, done once they are saved (autosave);
    //stopImmediatePropagation: the data-confirm handler is on the document too
    $('.btn-duplicate-wf, .btn-publish-draft').on('click', (e) => {
	if (exec.dirty || (designer && designer.hasPendingChange())) {
	    e.preventDefault();
	    e.stopImmediatePropagation();
	    e.stopPropagation();
	    const el = e.currentTarget;
	    autosave.whenSaved(() => el.click());
	}
    });

    //the Run and Executions handlers: in app.WfExecutions

    //autosave: each new state of the canvas (app.workflow.js onCommit: every change, undo / redo too) is saved (WorkflowController::save), one request at a
    //time, the latest state waiting; the server's configs come back on the canvas (applySaved), its problems in the badges; a failed save is tried again (RETRY ms, or a
    //click on the status). whenSaved(fn): fn once nothing is waiting (Run, Publish, Duplicate use the saved draft)
    //CLD: 2026-11-28T10:00:00Z: each save sends the draft's revision it started from (rev); refused because another one saved since (409 conflict): autosave pauses, the banner
    //asks Reload theirs / Keep mine (force). Another one's save told by the live events (workflow::saved: remote()): the banner offers Reload; checked after a save of
    //this page's that was on its way (it may be this one's own)
    const autosave = {
	url: '{$saveUrl}',
	RETRY: 10000,
	rev: {$draftRev},
	remoteRev: {$draftRev},
	conflict: null,
	force: false,
	sending: null,
	queued: null,
	error: null,
	retryTimer: null,
	waiting: [],
	//saves sent since the page was shown
	sent: 0,

	nodesOf: (snapshot) => {
	    const nodes = {};
	    JSON.parse(snapshot).forEach((n) => nodes[n.wfid] = n);
	    return nodes;
	},
	busy() {
	    return this.sending !== null || this.queued !== null || (designer !== null && designer.hasPendingChange());
	},

	onCommit(snapshot) {
	    this.queued = snapshot;
	    this.send();
	},

	send() {
	    clearTimeout(this.retryTimer);
	    this.retryTimer = null;
	    if (this.sending !== null || this.queued === null || this.conflict !== null) {
		this.status();
		return;
	    }
	    const snapshot = this.sending = this.queued;
	    this.queued = null;
	    //a save was sent: its answer has the step errors (stepCheck's are not used then)
	    this.sent++;
	    this.status();
	    $.ajax({ url: this.url, method: 'POST', dataType: 'json', data: { nodes: JSON.stringify(this.nodesOf(snapshot)), rev: this.rev, force: this.force ? 1 : 0 }, headers: { 'X-Csrf-Token': csrf() } })
		.done((resp) => {
		    this.sending = null;
		    this.error = null;
		    this.force = false;
		    if (typeof resp.rev === 'number')
			this.rev = resp.rev;
		    this.checkRemote();
		    //the server's configs on the canvas (when nothing changed since), then its errors in the steps' settings
		    const applied = designer.applySaved(snapshot, resp.nodes || []);
		    designer.setStepIssues(resp.stepIssues || []);
		    exec.markSaved(JSON.stringify(applied ? this.nodesOf(JSON.stringify(designer.getNodes())) : this.nodesOf(snapshot)));
		    versions.update(!!resp.draftChanged);
		    this.send();
		    this.done();
		})
		.fail((xhr) => {
		    this.sending = null;
		    //another one saved since: nothing more is saved until the person chooses (the banner)
		    if (xhr.status === 409 && xhr.responseJSON && xhr.responseJSON.conflict) {
			this.conflict = xhr.responseJSON;
			this.remoteRev = Math.max(this.remoteRev, this.conflict.rev || 0);
			if (this.queued === null)
			    this.queued = snapshot;
			this.status();
			draftBanner.show(this.conflict, true);
			return;
		    }
		    const first = this.error === null;
		    this.error = (xhr.responseJSON && xhr.responseJSON.error) || app.utils.t('The changes could not be saved ({:status})', { status: xhr.status || app.utils.t('no connection') });
		    if (first)
			toast('error', app.utils.t('Not saved'), app.utils.t('{:error}. Trying again.', { error: this.error }));
		    //the latest state is saved next
		    if (this.queued === null)
			this.queued = snapshot;
		    this.status();
		    this.retryTimer = setTimeout(() => this.send(), this.RETRY);
		});
	},

	//another one saved revision rev (the live events); while a save of this page is on its way, checked after it
	remote(rev) {
	    this.remoteRev = Math.max(this.remoteRev, rev);
	    if (this.sending === null)
		this.checkRemote();
	},
	checkRemote() {
	    if (this.remoteRev <= this.rev || this.conflict !== null)
		return;
	    $.getJSON('{$draftStateUrl}').done((state) => {
		if (state.rev > this.rev && this.conflict === null)
		    draftBanner.show(state, false);
	    });
	},
	//Keep mine: saved over theirs
	keepMine() {
	    this.conflict = null;
	    this.force = true;
	    draftBanner.hide();
	    this.send();
	},
	//Reload (theirs): the page loaded again, what was not saved dropped
	reload() {
	    this.queued = null;
	    this.conflict = null;
	    this.waiting = [];
	    app.pjax.fetch(window.location.pathname + window.location.search, { push: false });
	},

	whenSaved(fn) {
	    designer && designer.commitNow();
	    if (!this.busy() && !exec.dirty) {
		fn();
		return;
	    }
	    this.waiting = [ fn ];
	    this.status();
	},
	done() {
	    if (this.busy() || this.error !== null || !this.waiting.length)
		return;
	    const list = this.waiting;
	    this.waiting = [];
	    list.forEach((fn) => fn());
	},

	status() {
	    const el = document.querySelector('.wf-save-status');
	    if (!el)
		return;
	    //the texts in .btn-label (only the icon on phones; the title says it)
	    let html = '<i class=\"bi bi-cloud-check me-1\"></i><span class=\"btn-label\">' + app.utils.t('Saved') + '</span>', cls = 'text-muted', tip = app.utils.t('All changes are saved');
	    if (this.conflict !== null) {
		[ html, cls, tip ] = [ '<i class=\"bi bi-exclamation-triangle me-1\"></i><span class=\"btn-label\">' + app.utils.t('Not saved') + '</span>', 'text-warning-emphasis', app.utils.t('Someone else saved this workflow: choose Reload or Keep mine') ];
	    } else if (this.error !== null && this.sending === null) {
		[ html, cls, tip ] = [ '<i class=\"bi bi-cloud-slash me-1\"></i><span class=\"btn-label\">' + app.utils.t('Not saved') + '</span>', 'text-danger', this.error + ' (' + app.utils.t('click to try again now') + ')' ];
	    } else if (this.sending !== null || this.queued !== null) {
		[ html, cls, tip ] = [ '<span class=\"spinner-border spinner-border-sm me-1\" style=\"width: .7rem; height: .7rem\"></span><span class=\"btn-label\">' + app.utils.t('Saving…') + '</span>', 'text-muted', app.utils.t('Saving the changes') ];
	    }
	    el.innerHTML = html;
	    el.className = 'wf-save-status small px-1 text-nowrap ' + cls;
	    el.title = tip;
	},
    };
    //CLD: 2026-11-28T10:00:00Z: the banner at the top of the canvas when another one saved the draft: Reload; when this page's save was refused for it (conflict): Reload theirs /
    //Keep mine. Closed (x) it comes back at the next save of theirs
    const draftBanner = {
	el: null,
	show(state, conflict) {
	    const wrap = document.getElementById('canvas-wrap');
	    if (!wrap)
		return;
	    this.hide();
	    const who = state.by ? app.utils.escapeHtml(state.by) : app.utils.t('Someone');
	    const when = state.at ? ' ' + app.formatter.timeAgoHtml(state.at, false) : '';
	    const el = this.el = app.utils.el('div', 'wf-draft-banner alert ' + (conflict ? 'alert-warning' : 'alert-info') + ' position-absolute start-50 translate-middle-x d-flex align-items-center gap-2 py-1 px-2 small shadow-sm mb-0', { role: 'alert' });
	    el.style.top = '3.25rem';
	    el.style.zIndex = 25;
	    el.style.maxWidth = 'calc(100% - 2rem)';
	    el.innerHTML = conflict
		? '<i class=\'bi bi-exclamation-triangle\'></i><span>' + app.utils.t('{:who} saved this workflow{:when}, after you opened it: your last change is not saved.', { who, when }) + '</span>'
		    + '<button type=\'button\' class=\'btn btn-sm btn-outline-secondary py-0 text-nowrap wf-draft-reload\' title=\'' + app.utils.t('Your change is lost') + '\'>' + app.utils.t('Reload theirs') + '</button>'
		    + '<button type=\'button\' class=\'btn btn-sm btn-warning py-0 text-nowrap wf-draft-keep\' title=\'' + app.utils.t('Their change is overwritten') + '\'>' + app.utils.t('Keep mine') + '</button>'
		: '<i class=\'bi bi-people\'></i><span>' + app.utils.t('{:who} changed this workflow{:when}.', { who, when }) + '</span>'
		    + '<button type=\'button\' class=\'btn btn-sm btn-primary py-0 text-nowrap wf-draft-reload\'>' + app.utils.t('Reload') + '</button>'
		    + '<button type=\'button\' class=\'btn-close ms-1 wf-draft-close\' aria-label=\'' + app.utils.t('Close') + '\'></button>';
	    //not a pan of the canvas
	    el.addEventListener('pointerdown', (ev) => ev.stopPropagation());
	    el.addEventListener('click', (ev) => {
		if (ev.target.closest('.wf-draft-reload'))
		    autosave.reload();
		else if (ev.target.closest('.wf-draft-keep'))
		    autosave.keepMine();
		else if (ev.target.closest('.wf-draft-close'))
		    this.hide();
	    });
	    wrap.append(el);
	},
	hide() {
	    if (this.el)
		this.el.remove();
	    this.el = null;
	},
    };
    //another one's save of this workflow (app.live); after the live events were away: its revision asked
    const liveWrap = document.getElementById('canvas-wrap');
    if (liveWrap) {
	app.live.on(liveWrap, 'workflow::saved live::resync', (data, type) => {
	    if (type === 'workflow::saved') {
		if (data.wf === '{$wfIdJs}')
		    autosave.remote(data.rev);
	    } else {
		$.getJSON('{$draftStateUrl}').done((state) => autosave.remote(state.rev || 0));
	    }
	});
    }

    $('.wf-save-status').on('click', (e) => {
	e.preventDefault();
	if (autosave.error !== null)
	    autosave.send();
    });
    //Undo / Redo
    $('.btn-undo-wf').on('click', (e) => {
	e.preventDefault();
	designer && designer.undo();
    });
    $('.btn-redo-wf').on('click', (e) => {
	e.preventDefault();
	designer && designer.redo();
    });

    //CLD: 2026-11-20T13:30:00+02:00: the breadcrumb's icon and name after the icon and name dialog saves (WorkflowController::update_name sends them)
    app.events.on('object::updated', (e) => {
	if (e && e.object === 'Workflow' && e.oid === '{$wfIdJs}' && e.label !== undefined)
	    document.querySelectorAll('.main-header .wf-name').forEach((el) => el.innerHTML = e.label);
    });

    //the version menu follows the saved draft: `draft changed` and which Publish item (wf-if-changed / wf-if-same) is shown
    const versions = {
	update(changed) {
	    const btn = document.querySelector('.wf-versions-btn');
	    if (!btn)
		return;
	    const hasVersion = btn.dataset.hasVersion === '1';
	    btn.querySelector('.wf-draft-changed')?.classList.toggle('d-none', !changed);
	    btn.title = btn.dataset.tip + (changed ? '; the draft has changes that are not published' : '');
	    const differs = changed || !hasVersion;
	    document.querySelectorAll('.wf-if-changed').forEach((el) => el.classList.toggle('d-none', !differs));
	    document.querySelectorAll('.wf-if-same').forEach((el) => el.classList.toggle('d-none', differs));
	},
    };

    //leaving with changes not saved: a change still waiting is committed when a link is clicked (in-app pages load without leaving: its save goes on);
    //the browser asks before closing / reloading while something is not saved. Once per page load (the designer page is loaded again by app.pjax): app.wfAutosave is the current one
    app.wfAutosave = autosave;
    if (!window.__wfAutosaveGuard) {
	window.__wfAutosaveGuard = true;
	document.addEventListener('click', (e) => {
	    if (app.wfAutosave && document.getElementById('canvas-wrap') && e.target.closest && e.target.closest('a[href]'))
		app.Workflow.current?.commitNow();
	}, true);
	window.addEventListener('beforeunload', (e) => {
	    if (!app.wfAutosave || !document.getElementById('canvas-wrap'))
		return;
	    app.Workflow.current?.commitNow();
	    if (app.wfAutosave.busy() || app.wfAutosave.error !== null) {
		e.preventDefault();
		e.returnValue = '';
	    }
	});
    }

    //the canvas pan / zoom per workflow, kept in localStorage (this browser): { <workflow id>: { x, y, zoom, t } } in one key, the MAX most recent
    //workflows; written PAUSE ms after the view stops moving (panning / zooming call onCanvasChange on every move)
    const canvasView = {
	KEY: 'qflows.wf.canvas',
	MAX: 50,
	PAUSE: 300,
	wfid: '{$wfIdJs}',
	timer: null,
	read() {
	    try {
		const all = JSON.parse(localStorage.getItem(this.KEY) || '{}');
		return all && typeof all === 'object' && !Array.isArray(all) ? all : {};
	    } catch (e) {
		return {};
	    }
	},
	stored() {
	    const v = this.read()[this.wfid];
	    if (!v || ![ v.x, v.y, v.zoom ].every((n) => typeof n === 'number' && Number.isFinite(n)) || v.zoom <= 0)
		return null;
	    return v;
	},
	store(pan, zoom) {
	    clearTimeout(this.timer);
	    this.timer = setTimeout(() => {
		const x = Number(pan.x), y = Number(pan.y), z = Number(zoom);
		if (![ x, y, z ].every(Number.isFinite) || z <= 0)
		    return;
		const all = this.read();
		all[this.wfid] = { x: x, y: y, zoom: z, t: Date.now() };
		const ids = Object.keys(all).sort((a, b) => (all[b].t || 0) - (all[a].t || 0));
		ids.slice(this.MAX).forEach((id) => delete all[id]);
		try {
		    localStorage.setItem(this.KEY, JSON.stringify(all));
		} catch (e) {}
	    }, this.PAUSE);
	},
    };

    const canvas_pan_x = '{$__canvas_pan_x}';
    const canvas_pan_y = '{$__canvas_pan_y}';
    const canvas_zoom = '{$__canvas_zoom}';

    const options = {
	readonly: {$readonly},
	showAdvancedSteps: {$showAdvancedSteps},
	workflow: JSON.parse($('[name=nodes]').val()),
	nodeDefs: null,
	stepIssues: [],
	canvas: {},
	onIssuesChange: (issues) => {
	    const box = document.getElementById('wf-issues');
	    if (!box)
		return;
	    let html = '';
	    [ [ 'error', 'danger' ], [ 'warning', 'warning' ] ].forEach(([ level, color ]) => {
		const list = issues.filter((i) => i.level === level);
		if (!list.length)
		    return;
		//escapeHtml escapes single quotes too; title stays double-quoted
		const tip = app.utils.escapeHtml(list.map((i) => '- ' + i.message).join('\\n'));
		//btn-debug-open: a click opens the debug panel (the list)
		html += `<span class='badge text-bg-\${color} me-1 btn-debug-open' role='button' title=\"\${tip}\"><i class='bi bi-exclamation-triangle me-1'></i>\${list.length} \${level}\${list.length > 1 ? 's' : ''}</span>`;
	    });
	    box.innerHTML = html;
	    //the debug panel lists them too
	    debug.setIssues(issues);
	},
	//the step selected on the canvas (null: none): its lines in the log of the Executions panel
	onSelect: (id) => exec.showStep(id),
	onDataChange: (workflow) => {
	    //console.log('index.php: data changed:', workflow);
	    const nodes = {};
	    workflow.forEach((n) => nodes[n.wfid] = n);
	    $('[name=nodes]').text(JSON.stringify(nodes));
	    //unsaved changes (the first call is the saved state) and whether there is a Manual trigger: what Run can do
	    exec.onDataChange(workflow, JSON.stringify(nodes));
	    //console.log('onDataChange: nodes=', JSON.stringify(nodes, null, 2));
	},
	onCommit: (snapshot) => autosave.onCommit(snapshot),
	onHistoryChange: (h) => {
	    $('.btn-undo-wf').toggleClass('disabled opacity-50', !h.canUndo).attr('aria-disabled', h.canUndo ? 'false' : 'true');
	    $('.btn-redo-wf').toggleClass('disabled opacity-50', !h.canRedo).attr('aria-disabled', h.canRedo ? 'false' : 'true');
	},
	onCanvasChange: (pan, zoom) => canvasView.store(pan, zoom),
	nodeInitUrl: '{$nodeInitUrl}',
	nodeSchemaUrl: '{$nodeSchemaUrl}',
	exprUrl: '{$exprUrl}',
	curlUrl: '{$curlUrl}',
	pdfPreviewUrl: '{$pdfPreviewUrl}',
    };

    if (canvas_zoom.length)
	options.canvas.zoom = canvas_zoom;
    if (canvas_pan_x.length && canvas_pan_y.length)
	options.canvas.pan = { x: canvas_pan_x, y: canvas_pan_y };
    //else the pan / zoom this workflow had last time (none: the view is fitted, as before)
    if (!options.canvas.zoom && !options.canvas.pan) {
	const view = canvasView.stored();
	if (view) {
	    options.canvas.zoom = view.zoom;
	    options.canvas.pan = { x: view.x, y: view.y };
	}
    }

    //the step definitions of version {$nodeDefsVersion}: kept in this tab (app.wfNodeDefs: pages loaded by app.pjax share it), asked when missing or
    //of another version (a deploy, the account's plan changed); the designer is made once they are here
    const nodeDefs = {
	url: '{$nodeDefsUrl}',
	version: '{$nodeDefsVersion}',
	get(fn) {
	    const kept = app.wfNodeDefs;
	    if (kept && kept.version === this.version) {
		fn(kept.nodeDefs);
		return;
	    }
	    //the designer of the previous page (still current until this one is made) goes now: its listeners would act on a canvas no longer shown
	    app.Workflow.current?.destroy();
	    $.ajax({ url: this.url, method: 'GET', dataType: 'json' })
		.done((resp) => {
		    app.wfNodeDefs = { version: resp.version, nodeDefs: resp.nodeDefs || {} };
		    fn(app.wfNodeDefs.nodeDefs);
		})
		.fail((xhr) => toast('error', 'Designer', 'The step types could not be loaded (' + (xhr.status || 'no connection') + '): reload the page'));
	},
    };

    const mount = (defs) => {
	//the page was left while they were asked
	const wrap = document.getElementById('canvas-wrap');
	if (!wrap || wrap.dataset.page !== '{$pageToken}')
	    return;
	options.nodeDefs = defs;

	//CLD: 2026-12-26T14:00:00+02:00: the step toolbar's Run only this step and Pin its result, on the saved draft
	if ({$canRun}) {
	    options.onRunStep = (step) => autosave.whenSaved(() => app.wfStepTools.run({ step, listUrl: '{$executionsUrl}', runUrl: '{$stepRunUrl}', onStarted: (id) => exec.started(id) }));
	    options.onPinStep = (step) => autosave.whenSaved(() => app.wfStepTools.pin({ step, resultUrl: '{$stepResultUrl}', onPin: (pinned) => designer.setPinned(step.wfid, pinned) }));
	}

	designer = new app.Workflow('canvas-wrap', options);

	//the errors in the steps' settings, asked once the designer is shown; not used when
	//the page was left (another designer is the current one) or the steps were changed since (a save answers with its own; a change not committed yet would
	//take them as about its new config)
	const stepCheck = {
	    url: '{$stepIssuesUrl}',
	    load() {
		const shown = designer;
		$.ajax({ url: this.url, method: 'GET', dataType: 'json' })
		    .done((resp) => {
			if (app.Workflow.current !== shown || autosave.sent || shown.hasPendingChange())
			    return;
			shown.setStepIssues(resp.stepIssues || []);
		    });
	    },
	};
	stepCheck.load();

	//CLD: 2026-12-27T19:00:00+02:00: a link to an execution (a notice of a failed run) or to a trace of it: opened, whichever panel was open last time
	if ('{$openExecution}' && document.querySelector('.btn-exec-toggle'))
	    exec.openTrace('{$openExecution}', '{$openTrace}');
	//the bottom panel open last time (after mount: the problems are known); Executions only where its button is (the draft)
	else if (bottomPanel.get() === 'exec' && document.querySelector('.btn-exec-toggle'))
	    exec.open();
	else if (bottomPanel.get() === 'debug')
	    debug.open();
	//the Tests panel
	else if (bottomPanel.get() === 'tests' && document.querySelector('.btn-tests-toggle'))
	    tests.open();
	//the Executions panel closed: a run still running / waiting is shown on the canvas all the same (the draft, where the panel is)
	if (!exec.isOpen() && document.querySelector('.btn-exec-toggle'))
	    exec.showLive();
    };
    nodeDefs.get(mount);

    $('.btn-zoom-fit').on('click', (e) => {
	e.preventDefault();
	designer && designer.fitView();
    });
    $('.btn-zoom-in, .btn-zoom-out').on('click', function(e) {
	e.preventDefault();
	designer && designer.zoomBy(this.classList.contains('btn-zoom-in') ? 1.2 : 1 / 1.2);
    });

    const NOTE_KEY = 'qflows.wf.smallScreenNote';
    const note = document.querySelector('.wf-small-screen-note');
    if (note) {
	try {
	    if (localStorage.getItem(NOTE_KEY))
		note.remove();
	} catch (e) {}
	note.addEventListener('closed.bs.alert', () => {
	    try {
		localStorage.setItem(NOTE_KEY, '1');
	    } catch (e) {}
	});
    }

}();
");

$formOptions = [
    'id' => 'canvas-form',
    'style' => 'height:100%',
    'class' => 'd-flex',
    'action' => \V::app()->createUrl('', [ 'id' => $wf->_id ]),
];

//problem counts, the messages as tooltip: [ color, label, tip ]
$issueBadges = [];
foreach([ 'error' => 'danger', 'warning' => 'warning' ] as $level => $color) {
    $list = array_values(array_filter($issues, fn($i) => $i['level'] == $level));
    if ($list)
	$issueBadges[] = [ $color, count($list) . ' ' . $level . (count($list) > 1 ? 's' : ''), implode("\n", array_map(fn($i) => '- ' . $i['message'], $list)) ];
}

//versions: viewing a version shows what it is and its actions; else a menu with the
//published version (if any), whether the draft differs, Publish, Unpublish and the Versions dialog
$id = (string)$wf->_id;
$versionsUrl = \V::app()->createUrl('/workflow/versions', [ 'id' => $id ]);
if ($viewVersion) {
    $isActive = $isPublished && (string)$activeVersion->_id === (string)$viewVersion->_id;
    $q = [ 'id' => $id, 'version' => (string)$viewVersion->_id ];
} else {
    if ($isPublished)
	[ $btnClass, $btnIcon, $btnText, $versionTip ] = [ 'btn-success', 'bi-broadcast', $activeVersion . ' published', 'Its trigger starts runs of ' . $activeVersion ];
    elseif ($activeVersion)
	[ $btnClass, $btnIcon, $btnText, $versionTip ] = [ 'btn-outline-secondary', 'bi-pause-circle', $activeVersion . ' unpublished', 'Its trigger does not start runs' ];
    else
	[ $btnClass, $btnIcon, $btnText, $versionTip ] = [ 'btn-outline-secondary', 'bi-pencil-square', 'Draft', 'Never published: its trigger does not start runs (Run does)' ];
    //CLD: 2026-11-25T12:00:00+02:00: Draft's and "vN unpublished"'s label in the body color: the theme's secondary (#dee2e6) is barely visible on white; hover / open keep the button's own colors
    $btnStyle = $isPublished ? '' : '--bs-btn-color: var(--bs-body-color)';
    $versionBaseTip = $versionTip;
    if ($draftChanged)
	$versionTip .= '; the draft has changes that are not published';
    $publishUrl = \V::app()->createUrl('/workflow/publish', [ 'id' => $id ]);
    $differs = !$activeVersion || $draftChanged;
    //Share (ShareController), not in a personal project
    $canShare = \V::app()->user->can('Workflow::share', [ 'object' => $wf ]) && !(\V::app()->om->findOne('Project', [ '_id' => $wf->project, 'aid' => $wf->aid ])->personal ?? true);
}
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	//CLD: 2026-11-20T14:00:00+02:00: the workflow's icon and name (escaped by display()); who can update it, on the draft: a link with a pencil (on hover, theme _app.scss) to the icon and name
	//dialog (update_name, as the sidebar's Edit), kept current after a save (object::updated, below)
	[ 'label' => \util\VString::insert($canUpdate && !$viewVersion
	    ? '<a href="{:href}" class="crumb-edit text-reset text-decoration-none" title="' . \V::app()->html->escape(\V::t('Edit the name and icon')) . '"><span class="wf-name">{:name}</span><i class="bi bi-pencil crumb-edit-pencil ms-2"></i></a>'
	    : '<span class="wf-name">{:name}</span>', [
	    'href' => \V::app()->createUrl('/workflow/update_name', [ 'id' => $wf->_id ]),
	    'name' => $wf->schema['icon']->display() . ' ' . $wf->schema['name']->display(),
	]) ],
    ]]))->render() ?>

    <div class="spacer"></div>
    <?php //container updated live by the designer (onIssuesChange); the server-side badges are the first state ?>
    <span id="wf-issues"><?php foreach($issueBadges as [ $color, $issueLabel, $issueTip ]): ?><span class="badge text-bg-<?= $color ?> me-1" title="<?= \V::app()->html->escape($issueTip) ?>"><i class="bi bi-exclamation-triangle me-1"></i><?= $issueLabel ?></span><?php endforeach; ?></span>
    <div>
	<?php if ($viewVersion): ?>
	<span class="badge text-bg-warning me-2"><i class="bi bi-eye me-1"></i><?= \V::t($isActive ? \V::t('Viewing {:version} (published), read-only') : \V::t('Viewing {:version}, read-only'), [ 'version' => \V::app()->html->escape($viewVersion) ]) ?></span>
	<a href="<?= \V::app()->createUrl('/workflow/index', [ 'id' => $id ]) ?>" class="btn btn-sm btn-outline-secondary py-0 me-1"><?= \V::t('Back to the draft') ?></a>
	<?php //Publish again: $canPublish, Copy into the draft: $canUpdate ?>
	<?php if ($canPublish && !$isActive): ?>
	<a href="<?= \V::app()->createUrl('/workflow/publish', $q) ?>" class="btn btn-sm btn-outline-success py-0 me-1"><?= \V::t('Publish again') ?></a>
	<?php endif; ?>
	<?php if ($canUpdate): ?>
	<a href="<?= \V::app()->createUrl('/workflow/restore', $q) ?>" class="btn btn-sm btn-outline-primary py-0 me-1" data-method="post" data-confirm="<?= \V::app()->html->escape(\V::t('Replace the draft with the steps of {:version}?', [ 'version' => $viewVersion ])) ?>"><?= \V::t('Copy into the draft') ?></a>
	<?php endif; ?>
	<?php if ($canDuplicate): ?>
	<a href="<?= \V::app()->createUrl('/workflow/duplicate', $q) ?>" class="btn btn-sm btn-outline-secondary py-0 me-1" data-method="post" data-confirm="<?= \V::app()->html->escape(\V::t('Create a new workflow from {:version}?', [ 'version' => $viewVersion ])) ?>"><?= \V::t('Duplicate') ?></a>
	<?php endif; ?>
	<a href="<?= $versionsUrl ?>" class="btn btn-sm btn-outline-secondary py-0 me-1"><?= \V::t('Versions') ?></a>
	<?php else: ?>
	<div class="dropdown d-inline-block me-1">
	    <button type="button" class="btn btn-sm py-0 px-2 dropdown-toggle wf-versions-btn <?= $btnClass ?>" style="<?= $btnStyle ?>" data-bs-toggle="dropdown" aria-expanded="false" title="<?= \V::app()->html->escape($versionTip) ?>" data-tip="<?= \V::app()->html->escape($versionBaseTip) ?>" data-has-version="<?= $activeVersion ? '1' : '0' ?>"><i class="bi <?= $btnIcon ?> me-1"></i><?= \V::app()->html->escape($btnText) ?><?php if ($activeVersion): ?> <span class="wf-draft-changed<?= $draftChanged ? '' : ' d-none' ?>"><i class="bi bi-dot"></i><span class="btn-label"><?= \V::t('draft changed') ?></span></span><?php endif; ?></button>
	    <ul class="dropdown-menu dropdown-menu-end">
		<?php //CLD: 2026-11-20T13:30:00+02:00: Edit (the icon and name dialog) first, as in the sidebar's menu ?>
		<?php if ($canUpdate): ?>
		<li><a class="dropdown-item" href="<?= \V::app()->createUrl('/workflow/update_name', [ 'id' => $id ]) ?>"><i class="bi bi-pencil me-2"></i><?= \V::t('Edit…') ?></a></li>
		<li><hr class="dropdown-divider"></li>
		<?php endif; ?>
		<?php if ($canPublish): ?>
		<?php //both items: the draft differs from the version (wf-if-changed) or not (wf-if-same); the one not shown is hidden, the autosave switches them (versions.update) ?>
		<li class="wf-if-changed<?= $differs ? '' : ' d-none' ?>"><a class="dropdown-item btn-publish-draft" href="<?= $publishUrl ?>"><i class="bi bi-broadcast me-2"></i><?= \V::t('Publish the draft as v{:n}…', [ 'n' => (int)$wf->version_count + 1 ]) ?></a></li>
		<?php if ($activeVersion && $isPublished): ?>
		<li class="wf-if-same<?= $differs ? ' d-none' : '' ?>"><span class="dropdown-item-text text-muted small"><?= \V::t('The draft is published') ?></span></li>
		<?php elseif ($activeVersion): ?>
		<li class="wf-if-same<?= $differs ? ' d-none' : '' ?>"><a class="dropdown-item btn-publish-draft" href="<?= $publishUrl ?>"><i class="bi bi-broadcast me-2"></i><?= \V::t('Publish {:version} again', [ 'version' => \V::app()->html->escape($activeVersion) ]) ?></a></li>
		<?php endif; ?>
		<?php if ($isPublished): ?>
		<li><a class="dropdown-item" href="<?= \V::app()->createUrl('/workflow/unpublish', [ 'id' => $id ]) ?>" data-method="post" data-confirm="<?= \V::app()->html->escape(\V::t('Unpublish: its trigger stops starting runs?')) ?>"><i class="bi bi-pause-circle me-2"></i><?= \V::t('Unpublish') ?></a></li>
		<?php endif; ?>
		<li><hr class="dropdown-divider"></li>
		<?php endif; ?>
		<li><a class="dropdown-item" href="<?= $versionsUrl ?>"><i class="bi bi-clock me-2"></i><?= \V::t('Versions') ?></a></li>
		<?php if ($canShare): ?>
		<li><a class="dropdown-item" href="<?= \V::app()->createUrl('/share/manage', [ 'object' => 'Workflow', 'id' => $id ]) ?>"><i class="bi bi-share me-2"></i><?= \V::t('Share…') ?></a></li>
		<?php endif; ?>
		<?php //Move (ShareController::move), as Delete: it leaves this project ?>
		<?php if ($canDelete): ?>
		<li><a class="dropdown-item" href="<?= \V::app()->createUrl('/share/move', [ 'object' => 'Workflow', 'id' => $id ]) ?>"><i class="bi bi-folder-symlink me-2"></i><?= \V::t('Move to project…') ?></a></li>
		<?php endif; ?>
		<?php if ($canDuplicate): ?>
		<li><a class="dropdown-item btn-duplicate-wf" href="<?= \V::app()->createUrl('/workflow/duplicate', [ 'id' => $id ]) ?>" data-method="post" data-confirm="<?= \V::app()->html->escape(\V::t('Create a new workflow from the saved draft?')) ?>"><i class="bi bi-copy me-2"></i><?= \V::t('Duplicate') ?></a></li>
		<?php endif; ?>
		<?php if ($canDelete): ?>
		<li><hr class="dropdown-divider"></li>
		<li><a class="dropdown-item text-danger" href="<?= \V::app()->createUrl('/workflow/delete', [ 'id' => $id ]) ?>" data-method="post" data-confirm="<?= \V::app()->html->escape(\V::t('Delete this workflow with all its versions and executions? This cannot be undone.')) ?>"><i class="bi bi-trash me-2"></i><?= \V::t('Delete') ?></a></li>
		<?php endif; ?>
	    </ul>
	</div>
	<?php endif; ?>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-zoom-out d-inline" title="<?= \V::app()->html->escape(\V::t('Zoom out')) ?>"><i class="bi bi-zoom-out"></i></a>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-zoom-fit d-inline" title="<?= \V::app()->html->escape(\V::t('Fit the workflow to the view')) ?>"><i class="bi bi-aspect-ratio"></i></a>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-zoom-in d-inline" title="<?= \V::app()->html->escape(\V::t('Zoom in')) ?>"><i class="bi bi-zoom-in"></i></a>
	<?php if (!$viewVersion):  ?>
	<?php //CLD: 2026-11-20T13:00:00+02:00: Run stands out: a larger icon (fs-5, lh-1 keeps the toolbar's height), in the success green ?>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-run-wf text-success d-inline" title="<?= \V::app()->html->escape(\V::t('Run')) ?>"><i class="bi bi-play-fill fs-5 lh-1 text-success"></i></a>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-exec-toggle d-inline" title="<?= \V::app()->html->escape(\V::t('Executions')) ?>"><i class="bi bi-clock-history"></i></a>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-debug-toggle d-inline" title="<?= \V::app()->html->escape(\V::t('Debug: errors and warnings')) ?>"><i class="bi bi-bug"></i></a>
	<?php //the Tests panel ?>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-tests-toggle d-inline" title="<?= \V::app()->html->escape(\V::t('Tests: check the AI steps before publishing')) ?>"><i class="bi bi-clipboard-check"></i></a>
	<?php /* <a href="<?= \V::app()->createUrl('/workflow/variables', [ 'id' => $wf->_id ]) ?>" class="px-1 btn btn-sm btn-icon d-inline"><i class="bi bi-code-slash"></i></a> */ ?>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-undo-wf d-inline disabled opacity-50" title="<?= \V::app()->html->escape(\V::t('Undo (Ctrl+Z)')) ?>" aria-disabled="true"><i class="bi bi-arrow-counterclockwise"></i></a>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-redo-wf d-inline disabled opacity-50" title="<?= \V::app()->html->escape(\V::t('Redo (Ctrl+Shift+Z)')) ?>" aria-disabled="true"><i class="bi bi-arrow-clockwise"></i></a>
	<a href="#" class="wf-save-status small px-1 text-nowrap text-muted text-decoration-none" title="<?= \V::app()->html->escape(\V::t('All changes are saved')) ?>"><i class="bi bi-cloud-check me-1"></i><span class="btn-label"><?= \V::t('Saved') ?></span></a>
	<?php endif; ?>
	<?php //the Assistant's button: opens / closes its panel (app.assistant.panel) ?>
	<a href="#" class="px-1 btn btn-sm btn-icon btn-assistant-toggle d-inline" title="<?= \V::app()->html->escape(\V::t('Assistant: describe the workflow or a change')) ?>" aria-pressed="false"><i class="bi bi-stars"></i></a>
	<?php \V::app()->hooks->applyHook('workflow:designer-toolbar', [ $wf, $viewVersion ]); ?>
    </div>
</div>
<?php //on phones (below md), a note that the designer is made for larger screens; once closed, not shown again in this browser ?>
<div class="alert alert-info alert-dismissible small d-md-none m-2 mb-0 py-2 wf-small-screen-note">
    <i class="bi bi-display me-1"></i><?= \V::t('The designer works best on a larger screen. You can still view and run this workflow here.') ?>
    <button type="button" class="btn-close py-2" data-bs-dismiss="alert" aria-label="<?= \V::app()->html->escape(\V::t('Close')) ?>"></button>
</div>
<div class="main-body">
    <!-- ---------- Canvas ---------- -->
    <?= \V::app()->form->create($wf, $formOptions); ?>
	<textarea name="nodes" class="d-none"><?= \V::app()->html->escape(\util\JSON::encode(array_values(is_array($shown->nodes) ? $shown->nodes : []))) ?></textarea>

	<?php //data-page: the page token (mount() in the script) ?>
	<div id="canvas-wrap" class="position-relative overflow-hidden flex-grow-1" data-page="<?= $pageToken ?>">
	    <div class="position-absolute top-0 start-0 canvas-main">
		<svg class="position-absolute top-0 start-0 canvas-edges"></svg>
	    </div>
	</div>

	<?php //the Assistant's panel ?>
	<?= $this->renderFile('/views/assistant/_designer_panel', [ 'wf' => $wf, 'viewVersion' => $viewVersion ]) ?>
	<?php \V::app()->hooks->applyHook('workflow:designer-panels', [ $wf, $viewVersion ]); ?>
    <?= \V::app()->form->end(); ?>

</div>
<!-- DEBUG PANEL: drag the handle above it to resize vertically -->
<div class="debug-panel wf-debug-panel d-none" style="background: var(--qflows-debug-bg)">
    <div class="debug-resize-handle"></div>
    <div class="debug-panel-header">
	<div class="debug-panel-title"><i class="bi bi-bug"></i> <?= \V::t('Debug') ?></div>
	<div class="debug-panel-actions">
	    <button class="debug-icon-btn btn-debug-close" title="<?= \V::app()->html->escape(\V::t('Close panel')) ?>"><i class="bi bi-x-lg"></i></button>
	</div>
    </div>
    <div class="debug-panel-body overflow-auto py-2 px-3">
	<div class="debug-panel-title mb-1"><?= \V::t('Errors and warnings') ?></div>
	<div class="debug-issues"></div>
    </div>
</div>
<?php //the Tests panel (app.WfTests) ?>
<div class="debug-panel tests-panel d-none" style="background: var(--qflows-debug-bg)">
    <div class="debug-resize-handle"></div>
    <div class="debug-panel-header">
	<div class="debug-panel-title"><i class="bi bi-clipboard-check"></i> <?= \V::t('Tests') ?></div>
	<div class="debug-panel-actions d-flex align-items-center gap-1">
	    <span class="tests-actions d-inline-flex align-items-center gap-1"></span>
	    <button class="debug-icon-btn btn-tests-refresh" title="<?= \V::app()->html->escape(\V::t('Refresh')) ?>"><i class="bi bi-arrow-clockwise"></i></button>
	    <button class="debug-icon-btn btn-tests-close" title="<?= \V::app()->html->escape(\V::t('Close panel')) ?>"><i class="bi bi-x-lg"></i></button>
	</div>
    </div>
    <div class="debug-panel-body d-flex flex-column flex-md-row gap-3 p-0">
	<div class="tests-cases overflow-auto py-2 ps-3 pe-2 border-end border-secondary flex-shrink-0" style="width: 320px; max-width: 100%"></div>
	<div class="tests-detail overflow-auto flex-grow-1 py-2 pe-3 ps-3 ps-md-0" style="min-width: 0"></div>
    </div>
</div>
<div class="debug-panel exec-panel d-none" style="background: var(--qflows-debug-bg)">
    <div class="debug-resize-handle"></div>
    <div class="debug-panel-header">
	<div class="debug-panel-title"><i class="bi bi-clock-history"></i> <?= \V::t('Executions') ?></div>
	<div class="debug-panel-actions">
	    <?php if (!$viewVersion && \V::app()->user->can('Workflow::update', [ 'object' => $wf ])): ?>
	    <span class="exec-delete-all d-inline-flex align-items-center"><button type="button" class="debug-icon-btn btn-exec-delete-all" title="<?= \V::app()->html->escape(\V::t('Delete all executions of the draft (running / sleeping ones and those of published versions are kept)')) ?>"><i class="bi bi-trash"></i></button></span>
	    <?php endif; ?>
	    <button class="debug-icon-btn btn-exec-refresh" title="<?= \V::app()->html->escape(\V::t('Refresh')) ?>"><i class="bi bi-arrow-clockwise"></i></button>
	    <button class="debug-icon-btn btn-exec-close" title="<?= \V::app()->html->escape(\V::t('Close panel')) ?>"><i class="bi bi-x-lg"></i></button>
	</div>
    </div>
    <?php //the list's width is in the theme (local/_workflow.scss: .exec-panel .exec-list): the list goes above the details on phones ?>
    <div class="debug-panel-body d-flex gap-3 p-0">
	<div class="exec-list overflow-auto py-2 ps-3 pe-2 border-end border-secondary"></div>
	<div class="exec-detail overflow-auto flex-grow-1 py-2 pe-3"><span style="color: var(--qflows-debug-muted)"><?= \V::t('Select an execution') ?></span></div>
    </div>
</div>
