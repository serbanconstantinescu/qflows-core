/*
 * the project Overview dashboard (views/site/index.php), over the JSON of SiteController::overview.
 *
 *   new app.Overview(container, { url: '/site/overview' });
 *
 * One row of controls (period 24h / 7d / 30d / 90d, Refresh) scopes everything below it: figure tiles (each vs the previous period), executions over time
 * (stacked columns: completed, error), executions by trigger, run time by workflow (median to 95th percentile), the workflows table (sortable, runs per
 * bucket as a sparkline), problems (failing steps, stuck work) and the recent executions. Charts: Chart.js (window.Chart, layouts/_webpage.php). Colors are
 * the CSS custom properties --ov-* of the container (light / dark steps in views/site/index.php). While reloading, the previous render stays at reduced
 * opacity. The chosen period is remembered in this browser (localStorage). Moments (at, since) come as ISO 8601 text (app.formatter.timeAgo takes them).
 */
window.app.Overview = (function() {

    const PERIODS = { '24h': app.utils.t('24 hours'), '7d': app.utils.t('7 days'), '30d': app.utils.t('30 days'), '90d': app.utils.t('90 days') };
    //the triggers of the runs (`email`: the Email inbound trigger, `file`: the File upload trigger)
    const TRIGGERS = { manual: app.utils.t('Manual'), schedule: app.utils.t('Schedule'), webhook: app.utils.t('Webhook'), imap: app.utils.t('Email (IMAP)'), email: app.utils.t('Email (inbound)'), form: app.utils.t('Form'), file: app.utils.t('File upload') };
    //state -> [ label, icon, text class ]: never color alone
    const STATES = {
	end: [ app.utils.t('Completed'), 'bi-check-circle', 'text-success' ],
	error: [ app.utils.t('Error'), 'bi-x-circle', 'text-danger' ],
	run: [ app.utils.t('Running'), 'bi-play-circle', 'text-primary' ],
	sleep: [ app.utils.t('Waiting'), 'bi-hourglass-split', 'text-warning-emphasis' ],
	cancel: [ app.utils.t('Cancelled'), 'bi-slash-circle', 'text-secondary' ],
	new: [ app.utils.t('New'), 'bi-circle', 'text-secondary' ],
    };
    const STORE = 'qflows.overview.period';
    //CLD: 2026-11-28T10:00:00Z: the live events (app.live): loaded again, quietly, at most once a LIVE_MIN ms, when a task of the project changes (tasks::changed), a run of it starts
    //or changes state (execution::changed; not a test's, not a save of a run in the same state: `seen`) and after the events were away (live::resync); not while Kill? is asked
    const LIVE_MIN = 5000;

    const percent = (r) => r === null || r === undefined ? '–' : (Math.round(r * 1000) / 10) + '%';

    function stateBadge(state) {
	const [ label, icon, cls ] = STATES[state] || [ state, 'bi-question-circle', 'text-secondary' ];
	return `<span class="${cls} text-nowrap"><i class="bi ${icon} me-1"></i>${app.utils.escapeHtml(label)}</span>`;
    }

    //runs per bucket as a small line (de-emphasis ink, the last point in the accent)
    function sparkline(values) {
	const w = 80, h = 20, max = Math.max(1, ...values);
	const pts = values.map((v, i) => [ values.length > 1 ? i * (w - 4) / (values.length - 1) + 2 : w / 2, h - 2 - v * (h - 4) / max ]);
	const last = pts[pts.length - 1];
	return `<svg width="${w}" height="${h}" viewBox="0 0 ${w} ${h}" class="ov-spark" aria-hidden="true">`
	    + `<polyline points="${pts.map((p) => p.join(',')).join(' ')}" fill="none" stroke="var(--ov-muted)" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round"/>`
	    + `<circle cx="${last[0]}" cy="${last[1]}" r="2.5" fill="var(--ov-completed)"/></svg>`;
    }

    class Overview {
	constructor(container, options) {
	    this.root = container;
	    this.o = Object.assign({ url: '/site/overview' }, options || {});
	    this.charts = [];
	    this.sort = { key: 'runs', dir: -1 };
	    try {
		this.period = PERIODS[localStorage.getItem(STORE)] ? localStorage.getItem(STORE) : '7d';
	    } catch (e) {
		this.period = '7d';
	    }
	    this.build();
	    this.load();
	    //the live events: the runs' states last seen, the throttle
	    this.seen = new Map();
	    this.liveTimer = null;
	    this.livePending = false;
	    app.live.on(this.root, 'tasks::changed execution::changed live::resync', (data, type) => this.onLive(data, type));
	}

	onLive(data, type) {
	    if (type === 'execution::changed') {
		if (data.test || this.seen.get(data.execution) === data.state)
		    return;
		this.seen.set(data.execution, data.state);
	    }
	    this.liveLoad();
	}

	liveLoad() {
	    if (this.liveTimer) {
		this.livePending = true;
		return;
	    }
	    //Kill? asked: after it
	    if (this.root.querySelector('.ov-kill-yes'))
		this.livePending = true;
	    else
		this.load(true);
	    this.liveTimer = setTimeout(() => {
		this.liveTimer = null;
		if (this.livePending) {
		    this.livePending = false;
		    this.liveLoad();
		}
	    }, LIVE_MIN);
	}

	build() {
	    this.root.innerHTML = `
		<div class="d-flex flex-wrap align-items-center gap-2 mb-3 ov-toolbar">
		    <div class="btn-group btn-group-sm ov-periods" role="group" aria-label="${app.utils.t('Period')}">
			${Object.keys(PERIODS).map((p) => `<button type="button" class="btn btn-outline-secondary" data-period="${p}">${app.utils.escapeHtml(p)}</button>`).join('')}
		    </div>
		    <button type="button" class="btn btn-sm btn-outline-secondary ov-refresh" title="${app.utils.t('Refresh')}"><i class="bi bi-arrow-clockwise"></i></button>
		    <span class="small text-muted ov-status"></span>
		</div>
		<div class="ov-elsewhere"></div>
		<div class="ov-body"></div>`;
	    this.root.querySelectorAll('[data-period]').forEach((b) => b.addEventListener('click', () => {
		this.period = b.dataset.period;
		try { localStorage.setItem(STORE, this.period); } catch (e) { /* not kept */ }
		this.load();
	    }));
	    this.root.querySelector('.ov-refresh').addEventListener('click', () => this.load());
	    //the charts take the theme's colors when it changes (app.theme); the listener goes away with the page (pjax: the overview no longer in it)
	    const onTheme = () => {
		if (!this.root.isConnected)
		    document.removeEventListener('app:themechange', onTheme);
		else if (this.data)
		    this.render();
	    };
	    document.addEventListener('app:themechange', onTheme);
	}

	//quiet: no reduced opacity meanwhile (the live events)
	async load(quiet) {
	    this.root.querySelectorAll('[data-period]').forEach((b) => b.classList.toggle('active', b.dataset.period === this.period));
	    const body = this.root.querySelector('.ov-body');
	    if (!quiet)
		body.style.opacity = '0.5';
	    try {
		const res = await fetch(this.o.url + '?period=' + encodeURIComponent(this.period), { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } });
		if (!res.ok)
		    throw new Error(app.utils.t('the server answered {:status}', { status: res.status }));
		this.data = await res.json();
		(this.data.recent || []).forEach((r) => this.seen.set(r.id, r.state));
		this.render();
		this.root.querySelector('.ov-status').textContent = app.utils.t('Updated {:time}', { time: app.formatter.shortTime(new Date()) });
	    } catch (err) {
		this.root.querySelector('.ov-status').textContent = app.utils.t('Could not load the figures ({:error})', { error: err.message });
	    }
	    body.style.opacity = '';
	}

	color(name) {
	    return getComputedStyle(this.root).getPropertyValue('--ov-' + name).trim();
	}

	render() {
	    const d = this.data;
	    this.charts.forEach((c) => c.destroy());
	    this.charts = [];
	    const body = this.root.querySelector('.ov-body');
	    const span = PERIODS[d.period];
	    this.root.querySelector('.ov-elsewhere').innerHTML = d.tasksElsewhere ? `<div class="alert alert-info d-flex flex-wrap align-items-center gap-2 py-2"><i class="bi bi-person-check"></i>
		<span>${app.utils.tn('{:n} task in another project is waiting for you.', '{:n} tasks in other projects are waiting for you.', d.tasksElsewhere)}</span>
		<a class="alert-link" href="/task/list">${app.utils.t('My tasks')}</a></div>` : '';
	    //no workflow yet: how to start; no figures (nor their period), but the open tasks when there are some
	    this.root.querySelector('.ov-toolbar').classList.toggle('d-none', !!d.start);
	    if (!d.workflowsVisible) {
		body.innerHTML = (d.start ? this.start(d.start) : '') + (d.start && !d.tiles.tasks.open ? '' : `<div class="row g-3">${this.tile(app.utils.t('Open tasks'), app.formatter.compact(d.tiles.tasks.open),
		    d.tiles.tasks.overdue ? `<span class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i>${app.utils.t('{:n} overdue', { n: d.tiles.tasks.overdue })}</span>` : app.utils.t('none overdue'), '/task/list')}</div>`);
		return;
	    }
	    const t = d.tiles;
	    const delta = (now, prev) => {
		if (!prev)
		    return `<span class="text-muted">${app.utils.t('no runs the {:span} before', { span: app.utils.escapeHtml(span) })}</span>`;
		const ch = Math.round((now - prev) / prev * 100);
		return `<span class="text-muted"><i class="bi ${ch >= 0 ? 'bi-arrow-up-right' : 'bi-arrow-down-right'} me-1"></i>${app.utils.t('{:change}% vs previous {:span}', { change: (ch >= 0 ? '+' : '') + ch, span: app.utils.escapeHtml(span) })}</span>`;
	    };
	    const rateDelta = () => {
		if (t.success.rate === null || t.success.previous === null)
		    return `<span class="text-muted">${app.utils.tn('{:n} error', '{:n} errors', t.success.errors)}${t.success.cancelled ? ', ' + app.utils.t('{:n} cancelled', { n: t.success.cancelled }) : ''}</span>`;
		const pp = Math.round((t.success.rate - t.success.previous) * 1000) / 10;
		const cls = pp > 0 ? 'text-success' : (pp < 0 ? 'text-danger' : 'text-muted');
		return `<span class="${cls}"><i class="bi ${pp >= 0 ? 'bi-arrow-up-right' : 'bi-arrow-down-right'} me-1"></i>${app.utils.t('{:change} pts', { change: (pp >= 0 ? '+' : '') + pp })}</span>`
		    + `<span class="text-muted"> · ${app.utils.tn('{:n} error', '{:n} errors', t.success.errors)}</span>`;
	    };
	    body.innerHTML = `
		<div class="row g-3 mb-3">
		    ${this.tile(app.utils.t('Executions'), app.formatter.compact(t.executions.value), delta(t.executions.value, t.executions.previous))}
		    ${this.tile(app.utils.t('Success rate'), percent(t.success.rate), rateDelta())}
		    ${this.tile(app.utils.t('Median run time'), app.formatter.duration(t.duration.p50, '–'), `<span class="text-muted">${app.utils.t('95% within {:time}', { time: app.formatter.duration(t.duration.p95, '–') })}</span>`)}
		    ${this.tile(app.utils.t('Running now'), app.formatter.compact(t.running.value), `<span class="text-muted">${app.utils.t('{:n} waiting for a person', { n: t.running.waiting })}</span>`)}
		    ${this.tile(app.utils.t('Open tasks'), app.formatter.compact(t.tasks.open), t.tasks.overdue ? `<span class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i>${app.utils.t('{:n} overdue', { n: t.tasks.overdue })}</span>` : `<span class="text-muted">${app.utils.t('none overdue')}</span>`, '/task/list')}
		</div>
		<div class="card bg-body mb-3"><div class="card-body">
		    <h6 class="mb-0">${app.utils.t('Executions over time')}</h6>
		    <div class="small text-muted mb-2">${d.step === 3600 ? app.utils.t('Per hour, last {:span}', { span: app.utils.escapeHtml(span) }) : app.utils.t('Per day, last {:span}', { span: app.utils.escapeHtml(span) })}</div>
		    <div class="ov-chart" style="height: 240px"><canvas class="ov-timeline" role="img" aria-label="${app.utils.t('Executions over time, completed and error')}"></canvas></div>
		</div></div>
		<div class="row g-3 mb-3">
		    <div class="col-12 col-lg-5"><div class="card bg-body h-100"><div class="card-body">
			<h6 class="mb-0">${app.utils.t('By trigger')}</h6>
			<div class="small text-muted mb-2">${app.utils.t('What started the executions')}</div>
			<div class="ov-chart" style="height: ${Math.max(120, d.triggers.length * 36 + 40)}px"><canvas class="ov-triggers" role="img" aria-label="${app.utils.t('Executions by trigger')}"></canvas></div>
		    </div></div></div>
		    <div class="col-12 col-lg-7"><div class="card bg-body h-100"><div class="card-body">
			<h6 class="mb-0">${app.utils.t('Run time by workflow')}</h6>
			<div class="small text-muted mb-2">${app.utils.t('Each bar spans the median to the 95th percentile of the completed runs')}</div>
			<div class="ov-chart" style="height: ${Math.max(120, d.workflows.filter((w) => w.p50 !== null).length * 36 + 40)}px"><canvas class="ov-runtime" role="img" aria-label="${app.utils.t('Run time by workflow')}"></canvas></div>
		    </div></div></div>
		</div>
		<div class="card bg-body mb-3"><div class="card-body">
		    <h6 class="mb-2">${app.utils.t('Workflows')}</h6>
		    <div class="table-responsive ov-workflows"></div>
		</div></div>
		<div class="ov-problems"></div>
		<div class="card bg-body mb-3"><div class="card-body">
		    <h6 class="mb-2">${app.utils.t('Recent executions')}</h6>
		    <div class="table-responsive ov-recent"></div>
		</div></div>`;
	    this.timeline();
	    this.triggers();
	    this.runtime();
	    this.workflows();
	    this.problems();
	    this.recent();
	}

	//CLD: 2026-12-23T00:00:00Z: the starting points of a project without workflows (`start`: SiteController::overview)
	start(s) {
	    const cards = [
		[ 'bi-diagram-3', app.utils.t('Create a workflow'), app.utils.t('Start with a trigger, such as a form, a schedule or a webhook, then add the steps that follow.'), app.utils.t('New workflow'), '/workflow/create', true ],
		s.assistant === 'ready' ? [ 'bi-stars', app.utils.t('Ask the Assistant'), app.utils.t('Say in your own words what should happen. The Assistant builds the draft, and you check and publish it.'), app.utils.t('New chat'), '/conversation/index' ] : null,
		s.assistant === 'setup' ? [ 'bi-stars', app.utils.t('Set up the Assistant'), app.utils.t('It builds workflows from a description. It needs an AI provider and a model first.'), app.utils.t('Assistant settings'), '/assistant/settings' ] : null,
		[ 'bi-book', app.utils.t('Follow the guide'), app.utils.t('Build, run and publish a first workflow in about ten minutes.'), app.utils.t('Open the guide'), '/docs/index?s=getting-started&p=quick-start' ],
	    ].filter(Boolean);
	    return `<h6 class="mb-3">${app.utils.t('This project has no workflows yet. Here is how to start:')}</h6><div class="row g-3 mb-3">`
		+ cards.map(([ icon, title, text, label, href, post ], i) => `<div class="col-12 col-md-6 col-xl-4"><div class="card bg-body h-100"><div class="card-body d-flex flex-column align-items-start">
		    <i class="bi ${icon} fs-3 text-primary"></i><h6 class="mt-2 mb-1">${title}</h6><div class="small text-muted mb-3">${text}</div>
		    <a href="${app.utils.escapeHtml(href)}"${post ? ' data-method="post"' : ''} class="btn btn-sm mt-auto ${i ? 'btn-outline-secondary' : 'btn-primary'}">${label}</a></div></div></div>`).join('') + '</div>';
	}

	tile(label, value, sub, href) {
	    const inner = `<div class="small text-muted">${app.utils.escapeHtml(label)}</div><div class="fs-4 fw-semibold lh-sm my-1">${app.utils.escapeHtml(value)}</div><div class="small">${sub}</div>`;
	    return `<div class="col-12 col-sm-6 col-lg-4 col-xxl"><div class="card bg-body h-100"><div class="card-body py-3">`
		+ (href ? `<a href="${app.utils.escapeHtml(href)}" class="text-decoration-none text-reset d-block">${inner}</a>` : inner) + `</div></div></div>`;
	}

	//common chart options: recessive grid and axes, text in text tokens
	base() {
	    const grid = this.color('grid'), muted = this.color('muted');
	    return {
		responsive: true,
		maintainAspectRatio: false,
		animation: false,
		plugins: { legend: { display: false }, tooltip: { padding: 8, displayColors: true, boxPadding: 4 } },
		scales: {
		    x: { grid: { display: false }, border: { color: grid }, ticks: { color: muted, maxRotation: 0, autoSkipPadding: 12 } },
		    y: { grid: { color: grid, lineWidth: 1 }, border: { display: false }, ticks: { color: muted } },
		},
	    };
	}

	empty(canvas, text) {
	    canvas.parentElement.innerHTML = `<div class="h-100 d-flex align-items-center justify-content-center text-muted small">${app.utils.escapeHtml(text)}</div>`;
	}

	timeline() {
	    const d = this.data;
	    const canvas = this.root.querySelector('.ov-timeline');
	    const total = d.series.completed.reduce((a, b) => a + b, 0) + d.series.error.reduce((a, b) => a + b, 0);
	    if (!total)
		return this.empty(canvas, app.utils.t('No executions in this period'));
	    const labels = d.buckets.map((ms) => d.step === 3600
		? app.formatter.shortTime(ms)
		: app.formatter.shortDate(ms));
	    const surface = this.color('surface');
	    const opts = this.base();
	    opts.plugins.legend = { display: true, position: 'top', align: 'start', labels: { color: this.color('text'), usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 10, boxHeight: 10 } };
	    opts.plugins.tooltip.mode = 'index';
	    opts.plugins.tooltip.callbacks = {
		footer: (items) => {
		    const i = items[0].dataIndex;
		    const cancelled = d.series.cancelled[i];
		    return app.utils.t('Total {:n}', { n: d.series.completed[i] + d.series.error[i] + cancelled }) + (cancelled ? ' (' + app.utils.t('{:n} cancelled', { n: cancelled }) + ')' : '');
		},
	    };
	    opts.scales.x.stacked = true;
	    opts.scales.y.stacked = true;
	    opts.scales.y.beginAtZero = true;
	    opts.scales.y.ticks.precision = 0;
	    //the rounded end on the top segment of each column; a 2px surface gap between the segments
	    const top = (ds) => (ctx) => {
		const i = ctx.dataIndex;
		const above = ds === 'completed' ? d.series.error[i] : 0;
		return above ? 0 : { topLeft: 4, topRight: 4, bottomLeft: 0, bottomRight: 0 };
	    };
	    this.charts.push(new window.Chart(canvas, {
		type: 'bar',
		data: {
		    labels: labels,
		    datasets: [
			{ label: app.utils.t('Completed'), data: d.series.completed, backgroundColor: this.color('completed'), maxBarThickness: 24, borderSkipped: false, borderRadius: top('completed') },
			{ label: app.utils.t('Error'), data: d.series.error, backgroundColor: this.color('error'), maxBarThickness: 24, borderSkipped: false, borderRadius: top('error'),
			    borderColor: surface, borderWidth: (ctx) => ({ bottom: d.series.completed[ctx.dataIndex] ? 2 : 0, top: 0, left: 0, right: 0 }) },
		    ],
		},
		options: opts,
	    }));
	}

	triggers() {
	    const d = this.data;
	    const canvas = this.root.querySelector('.ov-triggers');
	    if (!d.triggers.length)
		return this.empty(canvas, app.utils.t('No executions in this period'));
	    const opts = this.base();
	    opts.indexAxis = 'y';
	    opts.scales.x = { grid: { color: this.color('grid'), lineWidth: 1 }, border: { display: false }, beginAtZero: true, ticks: { color: this.color('muted'), precision: 0 } };
	    opts.scales.y = { grid: { display: false }, border: { color: this.color('grid') }, ticks: { color: this.color('text') } };
	    opts.plugins.tooltip.displayColors = false;
	    opts.plugins.tooltip.callbacks = { label: (item) => app.utils.tn('{:n} execution', '{:n} executions', item.raw) };
	    this.charts.push(new window.Chart(canvas, {
		type: 'bar',
		data: {
		    labels: d.triggers.map((x) => TRIGGERS[x.trigger] || x.trigger),
		    datasets: [ { label: app.utils.t('Executions'), data: d.triggers.map((x) => x.count), backgroundColor: this.color('completed'), maxBarThickness: 24, borderRadius: 4, borderSkipped: 'start' } ],
		},
		options: opts,
	    }));
	}

	runtime() {
	    const rows = this.data.workflows.filter((w) => w.p50 !== null);
	    const canvas = this.root.querySelector('.ov-runtime');
	    if (!rows.length)
		return this.empty(canvas, app.utils.t('No completed runs in this period'));
	    const opts = this.base();
	    opts.indexAxis = 'y';
	    opts.scales.x = { grid: { color: this.color('grid'), lineWidth: 1 }, border: { display: false }, beginAtZero: true, ticks: { color: this.color('muted'), callback: (v) => app.formatter.duration(v, '–') } };
	    opts.scales.y = { grid: { display: false }, border: { color: this.color('grid') }, ticks: { color: this.color('text') } };
	    opts.plugins.tooltip.displayColors = false;
	    opts.plugins.tooltip.callbacks = { label: (item) => app.utils.t('median {:time}', { time: app.formatter.duration(rows[item.dataIndex].p50, '–') }) + ' · ' + app.utils.t('95% within {:time}', { time: app.formatter.duration(rows[item.dataIndex].p95, '–') }) };
	    this.charts.push(new window.Chart(canvas, {
		type: 'bar',
		data: {
		    labels: rows.map((w) => w.name),
		    datasets: [ { label: app.utils.t('Run time'), data: rows.map((w) => [ w.p50, w.p95 ]), backgroundColor: this.color('completed'), maxBarThickness: 16, borderRadius: 4, borderSkipped: false, minBarLength: 6 } ],
		},
		options: opts,
	    }));
	}

	workflows() {
	    const el = this.root.querySelector('.ov-workflows');
	    const cols = [ [ 'name', app.utils.t('Workflow') ], [ 'runs', app.utils.t('Runs') ], [ 'success', app.utils.t('Success') ], [ 'p50', app.utils.t('Median time') ], [ 'last', app.utils.t('Last run') ] ];
	    const value = (w, k) => k === 'last' ? (w.last ? w.last.at : '') : (k === 'name' ? w.name.toLowerCase() : (w[k] ?? -1));
	    const rows = this.data.workflows.slice().sort((a, b) => (value(a, this.sort.key) > value(b, this.sort.key) ? 1 : (value(a, this.sort.key) < value(b, this.sort.key) ? -1 : 0)) * this.sort.dir);
	    if (!rows.length) {
		el.innerHTML = `<div class="text-muted small">${app.utils.t('No workflows')}</div>`;
		return;
	    }
	    el.innerHTML = `<table class="table table-sm table-hover align-middle mb-0">
		<thead><tr>${cols.map(([ k, l ]) => `<th scope="col" class="${k === 'name' ? '' : 'text-end'} text-nowrap" role="button" data-sort="${k}">${app.utils.escapeHtml(l)}`
		    + (this.sort.key === k ? ` <i class="bi ${this.sort.dir > 0 ? 'bi-caret-up-fill' : 'bi-caret-down-fill'} small"></i>` : '') + '</th>').join('')}</tr></thead>
		<tbody>${rows.map((w) => `<tr role="button" data-href="/workflow/index?id=${app.utils.escapeHtml(w.id)}">
		    <td>${app.utils.escapeHtml(w.name)} <span class="badge ${w.status === 'draft' ? 'text-bg-light border' : 'text-bg-success'} ms-1">${app.utils.escapeHtml(w.status === 'draft' ? 'draft' : w.status + ' published')}</span></td>
		    <td class="text-end text-nowrap ov-num">${sparkline(w.spark)} <span class="ms-1">${w.runs}</span></td>
		    <td class="text-end ov-num">${w.success !== null && w.success < 0.9 ? `<span class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i>${percent(w.success)}</span>` : percent(w.success)}</td>
		    <td class="text-end ov-num">${app.formatter.duration(w.p50, '–')}</td>
		    <td class="text-end text-nowrap">${w.last ? window.app.formatter.timeAgoHtml(w.last.at, false) + ' · ' + stateBadge(w.last.state) : `<span class="text-muted">${app.utils.t('never')}</span>`}</td>
		</tr>`).join('')}</tbody></table>`;
	    el.querySelectorAll('[data-sort]').forEach((th) => th.addEventListener('click', () => {
		const k = th.dataset.sort;
		this.sort = { key: k, dir: this.sort.key === k ? -this.sort.dir : (k === 'name' ? 1 : -1) };
		this.workflows();
	    }));
	    el.querySelectorAll('[data-href]').forEach((tr) => tr.addEventListener('click', () => { window.location.href = tr.dataset.href; }));
	}

	problems() {
	    const d = this.data;
	    const el = this.root.querySelector('.ov-problems');
	    if (!d.failing.length && !d.stuck.length) {
		el.innerHTML = '';
		return;
	    }
	    //app.formatter.timeAgoHtml: the date and time in the account's format as a tooltip
	    const stuck = (s) => {
		const since = s.since ? window.app.formatter.timeAgoHtml(s.since, false) : '';
		if (s.kind === 'task')
		    return `<a href="/task/${app.utils.escapeHtml(s.task)}" class="text-reset"><i class="bi bi-person-check me-1 text-warning"></i>${app.utils.t('Task "{:title}" overdue', { title: app.utils.escapeHtml(s.title) })}</a> <span class="text-muted">· ${app.utils.escapeHtml(s.workflow)} · ${app.utils.t('due {:date}', { date: since })}</span>`;
		//Kill (when the user may change the workflow; asks Yes / No first, see kill())
		if (s.kind === 'running')
		    return `<div class="d-flex align-items-center gap-2"><span><i class="bi bi-play-circle me-1 text-warning"></i>${app.utils.t('Still running, started {:since}', { since })} <span class="text-muted">· ${app.utils.escapeHtml(s.workflow)}</span></span>`
			+ (s.canKill ? `<span class="ms-auto text-nowrap ov-kill" data-wf="${app.utils.escapeHtml(s.wf)}" data-id="${app.utils.escapeHtml(s.id)}"><button type="button" class="btn btn-sm btn-outline-danger py-0 ov-kill-ask" title="${app.utils.t('Stop this execution')}"><i class="bi bi-stop-circle me-1"></i>${app.utils.t('Kill')}</button></span>` : '')
			+ `</div>`;
		return `<i class="bi bi-alarm me-1 text-warning"></i>${app.utils.t('Should have resumed {:since}', { since })} <span class="text-muted">· ${app.utils.escapeHtml(s.workflow)}</span>`;
	    };
	    el.innerHTML = `<div class="row g-3 mb-3">
		${d.failing.length ? `<div class="col-12 col-lg-7"><div class="card bg-body h-100"><div class="card-body">
		    <h6 class="mb-0"><i class="bi bi-x-octagon text-danger me-1"></i>${app.utils.t('Failing steps')}</h6>
		    <div class="small text-muted mb-2">${app.utils.t('The steps where executions failed, most often first')}</div>
		    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>${app.utils.t('Step')}</th><th class="text-end">${app.utils.t('Failures')}</th><th>${app.utils.t('Last error')}</th></tr></thead><tbody>
		    ${d.failing.map((f) => `<tr><td><a href="/workflow/index?id=${app.utils.escapeHtml(f.wf)}" class="text-reset">${app.utils.escapeHtml(f.step)}</a><div class="small text-muted">${app.utils.escapeHtml(f.workflow)}</div></td>
			<td class="text-end ov-num">${f.count}</td><td class="small"><span class="text-danger">${app.utils.escapeHtml(f.error)}</span><div class="text-muted">${window.app.formatter.timeAgoHtml(f.at, false)}</div></td></tr>`).join('')}
		    </tbody></table></div></div></div></div>` : ''}
		${d.stuck.length ? `<div class="col-12 col-lg-${d.failing.length ? 5 : 12}"><div class="card bg-body h-100"><div class="card-body">
		    <h6 class="mb-0"><i class="bi bi-exclamation-triangle text-warning me-1"></i>${app.utils.t('Needs attention')}</h6>
		    <div class="small text-muted mb-2">${app.utils.t('Long runs, late wake-ups and overdue tasks')}</div>
		    <ul class="list-unstyled mb-0 small">${d.stuck.map((s) => `<li class="py-1 border-bottom">${stuck(s)}</li>`).join('')}</ul>
		</div></div></div>` : ''}
	    </div>`;
	    el.querySelectorAll('.ov-kill').forEach((box) => this.killButton(box));
	}

	//Kill becomes `Kill? Yes / No`; Yes kills the execution (WorkflowController::execution_kill) and reloads the figures
	killButton(box) {
	    const ask = () => {
		box.innerHTML = `<span class="me-1">${app.utils.t('Kill it?')}</span><button type="button" class="btn btn-sm btn-danger py-0 ov-kill-yes">${app.utils.t('Yes')}</button> <button type="button" class="btn btn-sm btn-outline-secondary py-0 ov-kill-no">${app.utils.t('No')}</button>`;
		box.querySelector('.ov-kill-yes').addEventListener('click', () => this.kill(box));
		box.querySelector('.ov-kill-no').addEventListener('click', () => this.problems());
		box.querySelector('.ov-kill-yes').focus();
	    };
	    box.querySelector('.ov-kill-ask').addEventListener('click', ask);
	}

	async kill(box) {
	    box.querySelectorAll('button').forEach((b) => { b.disabled = true; });
	    try {
		const url = '/workflow/execution_kill?id=' + encodeURIComponent(box.dataset.wf) + '&execution=' + encodeURIComponent(box.dataset.id);
		await app.utils.post(url);
		app.utils.toastText('success', app.utils.t('Killed'), app.utils.t('The execution was stopped'));
	    } catch (err) {
		app.utils.toastText('error', app.utils.t('Not killed'), err.message);
	    }
	    this.load();
	}

	recent() {
	    const el = this.root.querySelector('.ov-recent');
	    const rows = this.data.recent;
	    if (!rows.length) {
		el.innerHTML = `<div class="text-muted small">${app.utils.t('No executions yet')}</div>`;
		return;
	    }
	    el.innerHTML = `<table class="table table-sm table-hover align-middle mb-0">
		<thead><tr><th>${app.utils.t('Workflow')}</th><th>${app.utils.t('Trigger')}</th><th>${app.utils.t('State')}</th><th class="text-end">${app.utils.t('Run time')}</th><th class="text-end">${app.utils.t('Started')}</th></tr></thead>
		<tbody>${rows.map((r) => `<tr role="button" data-href="/workflow/index?id=${app.utils.escapeHtml(r.wf)}">
		    <td>${app.utils.escapeHtml(r.workflow)}</td><td>${app.utils.escapeHtml(TRIGGERS[r.trigger] || r.trigger)}</td><td>${stateBadge(r.state)}</td>
		    <td class="text-end ov-num">${app.formatter.duration(r.duration, '–')}</td><td class="text-end text-nowrap">${window.app.formatter.timeAgoHtml(r.at, false)}</td>
		</tr>`).join('')}</tbody></table>`;
	    el.querySelectorAll('[data-href]').forEach((tr) => tr.addEventListener('click', () => { window.location.href = tr.dataset.href; }));
	}
    }

    return Overview;
})();
