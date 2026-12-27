if (!window.app)
    window.app = {};

/*!
 * the Assistant (models\assistant\AssistantConversation, ConversationController; the answers are built by util\assistant\Agent, a daemon job), in two places:
 *   the Assistant page of a project (views/conversation/index.php): its conversations, shared by the people who may change its workflows; a person who may not: their own
 *   the designer's panel (views/assistant/_designer_panel.php: app.assistant.panel): the workflow's conversation, shared by the people who may change it, the canvas in focus:
 *     the canvas goes with each request (unsaved changes included); an answer's `canvas` part (set_workflow) goes on the canvas of the person who asked (asked first when they
 *     changed it meanwhile), then the server is told (canvas: applied / declined); anyone else, or later, can apply it with Apply. Undo puts the steps back (and Ctrl+Z).
 * What changed is announced by assistant::changed (app.live): the conversation is read again (view); without live events it is polled while the Assistant works. Each answer:
 * its text (the server's safe HTML: util\Markdown), a card per tool call (arguments, result, its rows as a table: CSV, Save as data table; Run / Skip when it waits for the person
 * who asked), charts (Chart.js), the workflow changes (added / removed / changed steps; Open in designer, Revert), the canvas changes. The input: the message, @-mentions (mentions); each change waits for
 * Run / Skip.
 *
 * app.assistant.start(o): o = { root (element id), base (/conversation), pageUrl (the page: a new conversation), conversation (as
 *   ConversationController::shown, or null), load (read it at once), readsData, shared (the page: its conversations are), project (its name), uid (the viewer), wf (the designer: the workflow's id), designer (fn: its
 *   app.Workflow), compact, crumb (the page: the id of the header's title crumb), remove (the id of the header's button: the page's Delete, the panel's New conversation) }
 * app.assistant.panel(panel, o): the designer's panel: open / closed as last time (localStorage), the top-bar buttons (.btn-assistant-toggle) toggle it, .wfa-close closes it;
 *   the conversation started in its .wf-assistant-chat (when the panel has one: the draft, who may change it, set up)
 * CLD: 2026-12-27T19:00:00+02:00: app.assistant.ask(text, context): the designer's panel opened and `text` sent in it, pointing at `context` ([ { kind, id, label } ]); what the person was writing
 *   stays (e.g. Explain: app.WfExecutions)
 */
window.app.assistant = (function() {
    const POLL = 2000;
    const SAFETY = 15000;
    const MENTION_DELAY = 200;
    const OPEN_KEY = 'qflows.wf.assistant.open';
    const KIND_ICONS = { table: 'bi-table', workflow: 'bi-diagram-3', kb: 'bi-journal-bookmark', file: 'bi-file-earmark', execution: 'bi-play-circle', integration: 'bi-plug' };
    const STATUS = {
	running: '<span class="spinner-border spinner-border-sm text-secondary"></span>',
	ok: '<i class="bi bi-check-circle text-success"></i>',
	error: '<i class="bi bi-x-circle text-danger"></i>',
	asked: '<i class="bi bi-question-circle text-warning"></i>',
	skipped: '<i class="bi bi-slash-circle text-muted"></i>',
    };
    const EXAMPLES = [
	app.utils.t('When an invoice email arrives, extract the amount with Claude and, above 10000, send it to finance'),
	app.utils.t('Every morning at 8, download the exchange rates and store them in a data table'),
	app.utils.t('Add error handling to the HTTP request: on error, send me an email'),
    ];
    //the steps before each canvas change: { '<wf>:<message id>': nodes } (kept while the page lives: shared by the designer pages app.pjax loads)
    const undo = {};
    //the designer's panel of the page: { root, show(), send(text, context) }; null: none, or no conversation in it
    let inDesigner = null;
    const esc = (s) => app.utils.escapeHtml(s);

    function start(o) {
	const root = document.getElementById(o.root);
	if (!root)
	    return;
	const designer = () => (o.designer ? o.designer() : null);
	const state = {
	    conv: o.conversation || null,
	    context: [],
	    decisions: {},
	    open: new Set(),
	    charts: [],
	    timer: null,
	    busy: false,
	    error: '',
	    //the designer: the canvas as last sent or applied (to tell whether the person changed it meanwhile), the canvas parts being applied
	    sent: null,
	    applying: new Set(),
	};

	//CLD: 2026-12-12T14:00:00+02:00: no header of its own: the page's title and Delete are in the page's header (o.crumb, o.remove), the designer panel's New conversation
	//in the panel's header (o.remove); the page: the messages full width, the input below them without a border
	const crumb = o.crumb ? document.getElementById(o.crumb) : null;
	const removeBtn = o.remove ? document.getElementById(o.remove) : null;
	root.innerHTML = `
	    <div class="as-list wf-assistant flex-fill overflow-y-auto ${o.compact ? 'px-3 py-2' : 'px-4 pt-4 pb-2'}" style="min-height: 0" aria-live="polite"></div>
	    <div class="${o.wf ? 'border-top p-2' : 'px-4 pb-4 pt-2'} wf-assistant position-relative">
		<div class="small text-danger as-error px-1"></div>
		<div class="d-flex flex-wrap gap-1 mb-1 as-chips"></div>
		<div class="list-group position-absolute shadow-sm as-mentions d-none" style="bottom: 100%; left: .5rem; width: ${o.compact ? 'calc(100% - 1rem)' : '24rem'}; max-height: 18rem; overflow-y: auto; z-index: 1050"></div>
		${o.compact ? `<textarea class="form-control form-control-sm mb-2 wfa-input as-input" rows="3" maxlength="8000" aria-label="${app.utils.t('Your message')}"></textarea>` : ''}
		<div class="d-flex gap-2 align-items-end">
		    ${o.compact ? '<span class="flex-fill"></span>' : `<textarea class="form-control wfa-input as-input" rows="2" maxlength="8000" aria-label="${app.utils.t('Your message')}"></textarea>`}
		    <button type="button" class="btn ${o.compact ? 'btn-sm ' : ''}btn-primary as-send" title="${app.utils.t('Send')}"><i class="bi bi-send"></i></button>
		    <button type="button" class="btn ${o.compact ? 'btn-sm ' : ''}btn-outline-danger as-stop d-none" title="${app.utils.t('Stop')}"><i class="bi bi-stop-fill"></i></button>
		</div>
	    </div>`;
	const q = (sel) => root.querySelector(sel);
	const list = q('.as-list');
	const input = q('.as-input');
	const chips = q('.as-chips');
	const menu = q('.as-mentions');
	input.placeholder = o.wf ? app.utils.t('Describe the workflow or the change… @ to point at a table, file… (Enter sends)')
	    : app.utils.t('Ask about {:project}, or what to build. @ to point at a table, workflow, file…', { project: o.project });

	const working = () => state.conv && state.conv.state === 'working';
	const waiting = () => state.conv && state.conv.state === 'waiting';

	async function call(action, body, method) {
	    const r = await fetch(`${o.base}/${action}`, {
		method: method || 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json', 'X-Csrf-Token': app.utils.csrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
		body: method === 'GET' ? undefined : JSON.stringify(body || {}),
	    });
	    const data = await r.json().catch(() => ({ ok: false, error: app.utils.t('The server did not answer.') }));
	    if (!r.ok || !data.ok)
		throw new Error(data.error || app.utils.t('The request failed.'));
	    return data;
	}

	// ---------------------------------------------------------------------------------
	//rendering

	function render() {
	    const c = state.conv;
	    const nearBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 80;
	    removeBtn?.classList.toggle('d-none', !c || (o.wf ? !c.messages.length : !c.canRemove));
	    for (const ch of state.charts)
		ch.destroy();
	    state.charts = [];
	    let html = '';
	    if (!c || !c.messages.length)
		html += emptyHtml();
	    for (const m of (c ? c.messages : []))
		html += m.role === 'user' ? userHtml(m) : answerHtml(m);
	    if (working())
		html += `<div class="mb-2 small text-muted"><span class="spinner-border spinner-border-sm me-2"></span>${c.mine ? app.utils.t('Working on it…') : app.utils.t('Working on {:name}\'s request…', { name: esc(askerName()) })}</div>`;
	    else if (waiting())
		html += c.mine ? `<div class="mb-2 small text-warning-emphasis"><i class="bi bi-hand-index me-1"></i>${askedCount() > 1 ? app.utils.t('Run or skip the changes above to go on.') : app.utils.t('Run or skip the change above to go on.')}</div>`
		    : `<div class="mb-2 small text-muted"><i class="bi bi-hourglass-split me-1"></i>${app.utils.t('Waiting for {:name} to run or skip the changes.', { name: esc(askerName()) })}</div>`;
	    list.innerHTML = html;
	    for (const d of list.querySelectorAll('details[data-key]'))
		d.open = state.open.has(d.dataset.key) || !!d.dataset.asked;
	    drawCharts();
	    if (nearBottom || state.scroll) {
		list.scrollTop = list.scrollHeight;
		state.scroll = false;
	    }
	    q('.as-error').textContent = state.error;
	    q('.as-send').disabled = state.busy || working() || waiting();
	    q('.as-send').classList.toggle('d-none', !!working());
	    q('.as-stop').classList.toggle('d-none', !working());
	    input.disabled = !!waiting();
	    renderChips();
	}

	function emptyHtml() {
	    if (o.wf)
		return `<div class="text-muted small">
		    <p class="mb-2">${app.utils.t('Describe the workflow you need in your own words, and the Assistant builds its steps and connections on the canvas. You can also ask for changes, or about the project\'s data.')}</p>
		    <p class="mb-2">${app.utils.t('For example:')}</p>
		    <ul class="ps-3 mb-2">${EXAMPLES.map((x) => `<li><a href="#" class="as-example">${esc(x)}</a></li>`).join('')}</ul>
		    <p class="mb-0"><i class="bi bi-people me-1"></i>${app.utils.t('Everyone who may change this workflow sees this conversation. Canvas changes are saved automatically: Undo (Ctrl+Z) puts them back.')}</p>
		    ${o.readsData ? '' : `<p class="mb-0 mt-2">${app.utils.t('This account lets the Assistant see the project\'s structure only (Assistant settings): no rows, files or integrations.')}</p>`}</div>`;
	    return `<div class="text-muted small text-center mt-4"><i class="bi bi-stars fs-3 d-block mb-2"></i>${app.utils.t('Ask about the project\'s data, or describe a workflow to build or change.')}
		${o.shared ? `<br><i class="bi bi-people me-1"></i>${app.utils.t('Everyone who may change this project\'s workflows sees this conversation, with what the Assistant reads for you.')}` : ''}
		${o.readsData ? '' : '<br>' + app.utils.t('This account lets the Assistant see the project\'s structure only (Assistant settings): no rows, files or integrations.')}</div>`;
	}

	//who asked the request being answered: the last message of a person
	function askerName() {
	    const msgs = state.conv ? state.conv.messages : [];
	    for (let i = msgs.length - 1; i >= 0; i--)
		if (msgs[i].role === 'user')
		    return msgs[i].by || app.utils.t('someone');
	    return app.utils.t('someone');
	}

	function askedCount() {
	    const last = state.conv.messages[state.conv.messages.length - 1];
	    return last && last.parts ? last.parts.filter((p) => p.type === 'tool' && p.status === 'asked').length : 0;
	}

	function userHtml(m) {
	    const ctx = (m.context || []).map((x) => `<span class="badge text-bg-light border me-1"><i class="bi ${KIND_ICONS[x.kind] || 'bi-at'} me-1"></i>${esc(x.label)}</span>`).join('');
	    //someone else's (a shared conversation): their name
	    const by = m.uid && m.uid !== o.uid && m.by ? `<span class="text-muted me-1" style="font-size: .75rem">${esc(m.by)}</span>` : '';
	    return `<div class="d-flex flex-column align-items-end mb-3">
		${ctx || by ? `<div class="mb-1">${by}${ctx}</div>` : ''}
		<div class="wfa-msg wfa-user rounded-3 px-2 py-1 small" style="white-space: pre-wrap">${esc(m.text)}</div>
		<div class="text-muted" style="font-size: .7rem">${esc(m.at)}</div></div>`;
	}

	function answerHtml(m) {
	    let html = '';
	    (m.parts || []).forEach((p, i) => {
		if (p.type === 'text')
		    html += `<div class="wfa-msg wfa-bot rounded-3 px-2 py-1 small mb-1 as-text">${p.html}</div>`;
		else if (p.type === 'tool')
		    html += toolHtml(m, p, i);
		else if (p.type === 'chart')
		    html += `<div class="card mb-1" style="max-width: 46rem"><div class="card-body p-2"><canvas data-msg="${esc(m.id)}" data-part="${i}" style="max-height: 20rem"></canvas></div></div>`;
		else if (p.type === 'diff')
		    html += diffHtml(p);
		else if (p.type === 'canvas')
		    html += canvasHtml(m, p);
	    });
	    if (m.error)
		html += `<div class="wfa-msg rounded-3 px-2 py-1 small text-danger-emphasis bg-danger-subtle d-inline-block mb-1"><i class="bi bi-exclamation-triangle me-1"></i>${esc(m.error)}</div>`;
	    const spent = [];
	    if (m.usage && (m.usage.input || m.usage.output))
		spent.push(app.utils.t('{:input} + {:output} tokens', { input: m.usage.input, output: m.usage.output }));
	    if (m.credits)
		spent.push(app.utils.tn('{:n} credit', '{:n} credits', m.credits));
	    else if (m.cost)
		spent.push(`$${Number(m.cost).toFixed(4)}`);
	    return `<div class="mb-3">${html}<div class="text-muted" style="font-size: .7rem">${esc(m.at)}${spent.length ? ' · ' + esc(spent.join(' · ')) : ''}</div></div>`;
	}

	function toolHtml(m, p, i) {
	    const key = `${m.id}:${i}`;
	    const asked = p.status === 'asked';
	    const decided = state.decisions[p.id];
	    let body = '';
	    if (p.args)
		body += `<div class="text-muted mb-1">${app.utils.t('Arguments')}</div><pre class="small bg-body-tertiary p-2 rounded mb-2" style="max-height: 14rem; white-space: pre-wrap">${esc(p.args)}</pre>`;
	    if (p.table && p.table.rows.length) {
		body += `<div class="d-flex align-items-center mb-1 flex-wrap"><span class="text-muted flex-fill">${p.table.total > p.table.rows.length ? app.utils.t('{:n} of {:total} rows', { n: p.table.rows.length, total: p.table.total }) : app.utils.tn('{:n} row', '{:n} rows', p.table.rows.length)}</span>
		    <button type="button" class="btn btn-sm btn-link as-csv" data-msg="${esc(m.id)}" data-part="${i}"><i class="bi bi-download me-1"></i>CSV</button>
		    <button type="button" class="btn btn-sm btn-link as-save-table" data-msg="${esc(m.id)}" data-part="${i}"><i class="bi bi-table me-1"></i>${app.utils.t('Save as data table')}</button></div>
		    <div class="table-responsive mb-2" style="max-height: 20rem"><table class="table table-sm table-striped small mb-0"><thead><tr>${p.table.columns.map((c) => `<th>${esc(c)}</th>`).join('')}</tr></thead>
		    <tbody>${p.table.rows.map((r) => `<tr>${r.map((v) => `<td>${esc(v)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
	    } else if (p.result) {
		body += `<div class="text-muted mb-1">${app.utils.t('Result')}</div><pre class="small bg-body-tertiary p-2 rounded mb-2" style="max-height: 14rem; white-space: pre-wrap">${esc(p.result)}</pre>`;
	    }
	    if (p.log && p.log.length)
		body += `<div class="text-muted mb-1">${app.utils.t('Log')}</div><pre class="small bg-body-tertiary p-2 rounded mb-0" style="max-height: 10rem; white-space: pre-wrap">${esc(p.log.join('\n'))}</pre>`;
	    //only the person who asked runs or skips: the change runs as them
	    const buttons = asked && waiting() && state.conv.mine ? `<div class="d-flex gap-2 px-2 pb-2">
		<button type="button" class="btn btn-sm ${decided === 'run' ? 'btn-primary' : 'btn-outline-primary'} as-decide" data-id="${esc(p.id)}" data-decision="run"><i class="bi bi-play-fill me-1"></i>${app.utils.t('Run')}</button>
		<button type="button" class="btn btn-sm ${decided === 'skip' ? 'btn-dark' : 'btn-outline-dark'} as-decide" data-id="${esc(p.id)}" data-decision="skip">${app.utils.t('Skip')}</button></div>` : '';
	    return `<div class="card mb-1 small ${asked ? 'border-warning' : ''}" style="max-width: 46rem">
		<details data-key="${esc(key)}"${asked ? ' data-asked="1"' : ''}>
		    <summary class="px-2 py-1 d-flex align-items-center gap-2" style="list-style: none; cursor: pointer">
			${STATUS[p.status] || ''}<span class="flex-fill text-truncate">${esc(p.title)}${p.writes ? ` <span class="badge text-bg-warning">${app.utils.t('changes')}</span>` : ''}</span>
			<code class="text-muted small text-truncate">${esc(p.tool)}</code>
		    </summary>
		    <div class="px-2 pb-2">${body || `<span class="text-muted">${app.utils.t('No details.')}</span>`}</div>
		</details>${buttons}</div>`;
	}

	function diffHtml(p) {
	    const items = (label, cls, sign, names) => names && names.length ? `<div class="${cls}">${sign} ${esc(label)}: ${names.map(esc).join(', ')}</div>` : '';
	    const changes = items(app.utils.t('added'), 'text-success', '+', p.added) + items(app.utils.t('removed'), 'text-danger', '−', p.removed) + items(app.utils.t('changed'), 'text-primary', '~', p.changed)
		+ (p.connections ? `<div class="text-muted">${app.utils.tn('{:n} connection change', '{:n} connection changes', p.connections)}</div>` : '');
	    return `<div class="card mb-1 small border-primary-subtle" style="max-width: 46rem"><div class="card-body p-2">
		<div class="d-flex align-items-center gap-2 mb-1"><i class="bi bi-diagram-3"></i><strong class="flex-fill">${p.created ? app.utils.t('Workflow {:name} created (draft)', { name: esc(p.name) }) : app.utils.t('Workflow {:name} changed (draft)', { name: esc(p.name) })}</strong>
		    ${p.reverted ? `<span class="badge text-bg-secondary">${app.utils.t('reverted')}</span>` : ''}${p.problems ? `<span class="badge text-bg-danger">${app.utils.tn('{:n} problem', '{:n} problems', p.problems)}</span>` : ''}</div>
		${changes || `<div class="text-muted">${app.utils.t('No step changed.')}</div>`}
		<div class="d-flex gap-2 mt-2"><a class="btn btn-sm btn-outline-primary" href="${esc(p.url)}"><i class="bi bi-box-arrow-up-right me-1"></i>${app.utils.t('Open in designer')}</a>
		    ${p.checkpoint && !p.reverted ? `<button type="button" class="btn btn-sm btn-outline-secondary as-revert" data-checkpoint="${esc(p.checkpoint)}"><i class="bi bi-arrow-counterclockwise me-1"></i>${app.utils.t('Revert')}</button>` : ''}</div>
	    </div></div>`;
	}

	//the canvas an answer built (set_workflow): applied, declined, or still to apply (Apply)
	function canvasHtml(m, p) {
	    const issues = [];
	    if (p.errors)
		issues.push(`<span class="text-danger">${app.utils.tn('{:n} error', '{:n} errors', p.errors)}</span>`);
	    if (p.warnings)
		issues.push(`<span class="text-warning-emphasis">${app.utils.tn('{:n} warning', '{:n} warnings', p.warnings)}</span>`);
	    const canUndo = o.wf && p.status === 'applied' && !!undo[o.wf + ':' + m.id];
	    let line;
	    if (p.status === 'applied')
		line = `<span class="text-success"><i class="bi bi-diagram-3 me-1"></i>${app.utils.tn('Canvas updated: {:n} step', 'Canvas updated: {:n} steps', p.steps)}</span>`;
	    else if (p.status === 'declined')
		line = `<span class="text-muted"><i class="bi bi-dash-circle me-1"></i>${app.utils.t('Not applied: the canvas was kept')}</span>`;
	    else
		line = `<span class="text-primary"><i class="bi bi-diagram-3 me-1"></i>${app.utils.tn('A new canvas: {:n} step', 'A new canvas: {:n} steps', p.steps)}</span>`;
	    let html = `<div class="d-flex align-items-center gap-2 flex-wrap">${line}${issues.length ? `<span>(${issues.join(', ')})</span>` : ''}
		${p.status === 'new' && o.wf && p.nodes ? `<button type="button" class="btn btn-link btn-sm p-0 ms-auto as-apply" data-msg="${esc(m.id)}" title="${app.utils.t('Put these steps on the canvas')}"><i class="bi bi-box-arrow-in-down me-1"></i>${app.utils.t('Apply')}</button>` : ''}
		${canUndo ? `<button type="button" class="btn btn-link btn-sm p-0 ms-auto as-undo" data-msg="${esc(m.id)}" title="${app.utils.t('Put back the steps as they were before this change')}"><i class="bi bi-arrow-counterclockwise me-1"></i>${app.utils.t('Undo')}</button>` : ''}</div>`;
	    //the settings still to fill in (the steps are applied anyway; saving needs them)
	    if (p.to_fix && p.to_fix.length)
		html += `<div class="mt-1 text-warning-emphasis"><div><i class="bi bi-pencil-square me-1"></i>${app.utils.t('To fill in before saving (double-click the step):')}</div>
		    <ul class="ps-3 mb-0">${p.to_fix.map((t) => `<li>${esc(t)}</li>`).join('')}</ul></div>`;
	    return `<div class="card mb-1 small border-success-subtle" style="max-width: 46rem"><div class="card-body p-2">${html}</div></div>`;
	}

	function drawCharts() {
	    if (!window.Chart)
		return;
	    for (const canvas of list.querySelectorAll('canvas[data-msg]')) {
		const p = partOf(canvas.dataset.msg, canvas.dataset.part);
		if (!p)
		    continue;
		const ch = p.chart;
		const axes = ch.type === 'bar' || ch.type === 'line';
		state.charts.push(new Chart(canvas, {
		    type: ch.type,
		    data: { labels: ch.labels, datasets: ch.datasets.map((d) => ({ label: d.label, data: d.data })) },
		    options: {
			responsive: true,
			plugins: { title: { display: !!ch.title, text: ch.title }, legend: { display: ch.datasets.length > 1 || !axes } },
			scales: axes ? { x: { title: { display: !!ch.x_label, text: ch.x_label } }, y: { beginAtZero: true, title: { display: !!ch.y_label, text: ch.y_label } } } : {},
		    },
		}));
	    }
	}

	function partOf(msgId, i) {
	    const m = messageOf(msgId);
	    return m && m.parts ? m.parts[Number(i)] : null;
	}

	function messageOf(msgId) {
	    return state.conv && state.conv.messages.find((x) => x.id === msgId);
	}

	function renderChips() {
	    chips.innerHTML = state.context.map((x, i) => `<span class="badge text-bg-light border"><i class="bi ${KIND_ICONS[x.kind] || 'bi-at'} me-1"></i>${esc(x.label)}
		<button type="button" class="btn-close ms-1 as-chip-x" style="font-size: .5rem" data-i="${i}" aria-label="${app.utils.t('Remove')}"></button></span>`).join('');
	}

	// ---------------------------------------------------------------------------------
	//the canvas (the designer)

	//the canvas parts still to apply, of the requests the person made: on their canvas (asked first when they changed it since they sent it), then the server told
	function applyCanvas() {
	    const d = designer();
	    if (!o.wf || !d || !state.conv || !state.conv.mine)
		return;
	    for (const m of state.conv.messages)
		for (const p of (m.parts || []))
		    if (p.type === 'canvas' && p.status === 'new' && p.nodes) {
			const key = m.id + ':' + JSON.stringify(p.nodes).length + ':' + p.steps;
			if (state.applying.has(key))
			    continue;
			state.applying.add(key);
			//a request of an earlier visit (nothing sent from here): the person applies it themselves
			if (state.sent === null)
			    continue;
			const changed = JSON.stringify(d.getNodes()) !== state.sent;
			const ok = !changed || confirm(app.utils.t('You changed the canvas while the Assistant was working. Replace it with the Assistant\'s version?'));
			putCanvas(m, p, ok);
		    }
	}

	//canvas part p of answer m put on the canvas ($ok), or declined; the server told
	function putCanvas(m, p, ok) {
	    const d = designer();
	    if (ok && d) {
		undo[o.wf + ':' + m.id] = d.getNodes();
		d.setNodes(p.nodes);
		state.sent = JSON.stringify(d.getNodes());
	    }
	    p.status = ok ? 'applied' : 'declined';
	    render();
	    act('canvas', { message: m.id, status: p.status });
	}

	// ---------------------------------------------------------------------------------
	//the conversation

	//CLD: 2026-12-22T22:45:00Z: the workflows (id and name) the conversation made or changed; a new or renamed one: the sidebar rendered again (also without live events)
	const workflowsOf = (conv) => new Set((conv.messages || []).flatMap((m) => m.parts || []).filter((p) => p.type === 'diff').map((p) => p.wf + ' ' + p.name));

	function setConversation(conv) {
	    const known = state.conv && state.conv.messages && state.conv.id === conv.id ? workflowsOf(state.conv) : null;
	    state.conv = conv;
	    if (known && [ ...workflowsOf(conv) ].some((w) => !known.has(w)))
		app.sidebar?.reload(false);
	}

	async function refresh() {
	    if (!state.conv || !root.isConnected)
		return;
	    try {
		const data = await call(`view?conversation=${encodeURIComponent(state.conv.id)}`, null, 'GET');
		const renamed = data.conversation.title !== state.conv.title;
		setConversation(data.conversation);
		//by someone else (a shared conversation)
		if (renamed)
		    showTitle();
		state.error = '';
		if (!waiting())
		    state.decisions = {};
	    } catch (e) {
		state.error = e.message;
	    }
	    render();
	    applyCanvas();
	    schedule();
	}

	function schedule() {
	    clearTimeout(state.timer);
	    if (!state.conv || (!working() && !waiting()) || !root.isConnected)
		return;
	    const live = window.app && app.live && app.live.connected();
	    state.timer = setTimeout(refresh, live ? SAFETY : POLL);
	}

	if (window.app && app.live)
	    app.live.on(root, 'assistant::changed live::resync', (data, type) => {
		if (state.conv && (type === 'live::resync' || (data && data.conversation === state.conv.id)))
		    refresh();
	    });

	async function act(action, body) {
	    state.busy = true;
	    state.error = '';
	    render();
	    try {
		const data = await call(action, Object.assign({ conversation: state.conv && state.conv.id }, body));
		if (data.conversation)
		    setConversation(data.conversation);
		state.busy = false;
		render();
		schedule();
		return data;
	    } catch (e) {
		state.busy = false;
		state.error = e.message;
		render();
		return null;
	    }
	}

	async function send() {
	    const text = input.value.trim();
	    if (!text || state.busy || working() || waiting() || !await request(text, state.context))
		return;
	    input.value = '';
	    state.context = [];
	    render();
	}

	//`text` sent, pointing at `context`; false: it was not (state.error says why)
	async function request(text, context) {
	    const isNew = !state.conv;
	    state.scroll = true;
	    const body = { message: text, context: context };
	    //the designer: the workflow's conversation, with the canvas as it is now
	    if (o.wf) {
		body.wf = o.wf;
		const d = designer();
		if (d) {
		    state.sent = JSON.stringify(d.getNodes());
		    body.nodes = state.sent;
		}
	    }
	    const data = await act('send', body);
	    if (!data)
		return false;
	    //CLD: 2026-12-09T14:00:00Z: a project's conversation: its address (a new one), and the sidebar's list (layouts/main_aside.php: the latest first) rendered again
	    if (state.conv && !o.wf && o.pageUrl) {
		if (isNew) {
		    history.replaceState(history.state, '', `${o.pageUrl}?conversation=${encodeURIComponent(state.conv.id)}`);
		    showTitle();
		}
		app.sidebar?.reload(false);
	    }
	    return true;
	}

	//CLD: 2026-12-12T13:00:00+02:00: the page: the conversation's title in the header's crumb, a link to the Rename dialog (ConversationController::rename, through app.pjax),
	//and in the tab; a rename (object::updated, sent when the dialog saves: here or from the sidebar's menu) shows the new one
	function showTitle() {
	    if (!crumb || !state.conv)
		return;
	    const title = state.conv.title || app.utils.t('A conversation');
	    crumb.innerHTML = `<a href="${esc(`${o.base}/rename?conversation=${encodeURIComponent(state.conv.id)}`)}" class="crumb-edit text-reset text-decoration-none" title="${app.utils.t('Rename')}"><span class="as-crumb-title">${esc(title)}</span><i class="bi bi-pencil crumb-edit-pencil ms-2"></i></a>`;
	    document.title = title;
	}
	if (crumb)
	    app.events.on('object::updated', (e) => {
		if (root.isConnected && state.conv && e && e.object === 'AssistantConversation' && e.oid === state.conv.id) {
		    state.conv.title = e.title;
		    showTitle();
		}
	    });

	//a decision on a call waiting: sent once every waiting call has one
	function decide(id, decision) {
	    state.decisions[id] = decision;
	    const last = state.conv.messages[state.conv.messages.length - 1];
	    const asked = (last.parts || []).filter((p) => p.type === 'tool' && p.status === 'asked').map((p) => p.id);
	    if (asked.every((x) => state.decisions[x])) {
		const decisions = Object.assign({}, state.decisions);
		state.decisions = {};
		act('decide', { decisions });
	    } else {
		render();
	    }
	}

	function csv(table) {
	    const cell = (v) => /[",\n\r;]/.test(v) ? `"${String(v).replace(/"/g, '""')}"` : String(v);
	    const lines = [ table.columns.map(cell).join(',') ].concat(table.rows.map((r) => r.map(cell).join(',')));
	    const a = document.createElement('a');
	    a.href = URL.createObjectURL(new Blob([ '﻿' + lines.join('\r\n') ], { type: 'text/csv;charset=utf-8' }));
	    a.download = 'result.csv';
	    a.click();
	    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
	}

	// ---------------------------------------------------------------------------------
	//@-mentions

	let mentionTimer = null;
	let mentionAt = -1;
	let mentionItems = [];

	function mentionQuery() {
	    const upto = input.value.slice(0, input.selectionStart);
	    const m = upto.match(/(^|\s)@([^\s@]{0,40})$/);
	    if (!m)
		return null;
	    mentionAt = upto.length - m[2].length - 1;
	    return m[2];
	}

	function hideMentions() {
	    menu.classList.add('d-none');
	    mentionItems = [];
	}

	async function showMentions(qtext) {
	    try {
		const where = o.wf ? `&wf=${encodeURIComponent(o.wf)}` : (state.conv ? `&conversation=${encodeURIComponent(state.conv.id)}` : '');
		const data = await call(`mentions?q=${encodeURIComponent(qtext)}${where}`, null, 'GET');
		mentionItems = data.items || [];
	    } catch (e) {
		mentionItems = [];
	    }
	    if (!mentionItems.length) {
		hideMentions();
		return;
	    }
	    menu.innerHTML = mentionItems.map((x, i) => `<button type="button" class="list-group-item list-group-item-action small py-1 as-mention${i === 0 ? ' active' : ''}" data-i="${i}">
		<i class="bi ${KIND_ICONS[x.kind] || 'bi-at'} me-1"></i>${esc(x.label)} <span class="text-muted">${esc(x.sub)}</span></button>`).join('');
	    menu.classList.remove('d-none');
	}

	function pickMention(i) {
	    const x = mentionItems[i];
	    if (!x)
		return;
	    if (!state.context.some((c) => c.kind === x.kind && c.id === x.id))
		state.context.push({ kind: x.kind, id: x.id, label: x.label });
	    const end = input.selectionStart;
	    input.value = input.value.slice(0, mentionAt) + input.value.slice(end);
	    input.selectionStart = input.selectionEnd = mentionAt;
	    hideMentions();
	    renderChips();
	    input.focus();
	}

	input.addEventListener('input', () => {
	    clearTimeout(mentionTimer);
	    const qtext = mentionQuery();
	    if (qtext === null) {
		hideMentions();
		return;
	    }
	    mentionTimer = setTimeout(() => showMentions(qtext), MENTION_DELAY);
	});

	//Enter sends, Shift+Enter is a new line (the designer's panel is inside the canvas form: never submit it)
	input.addEventListener('keydown', (e) => {
	    if (!menu.classList.contains('d-none') && mentionItems.length) {
		const active = menu.querySelector('.active');
		let i = active ? Number(active.dataset.i) : 0;
		if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
		    e.preventDefault();
		    i = (i + (e.key === 'ArrowDown' ? 1 : mentionItems.length - 1)) % mentionItems.length;
		    menu.querySelectorAll('.as-mention').forEach((b) => b.classList.toggle('active', Number(b.dataset.i) === i));
		    return;
		}
		if (e.key === 'Enter' || e.key === 'Tab') {
		    e.preventDefault();
		    pickMention(i);
		    return;
		}
		if (e.key === 'Escape') {
		    hideMentions();
		    return;
		}
	    }
	    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
		e.preventDefault();
		send();
	    }
	});

	// ---------------------------------------------------------------------------------
	//the controls

	root.addEventListener('click', async (e) => {
	    const ex = e.target.closest('.as-example');
	    if (ex) {
		e.preventDefault();
		input.value = ex.textContent;
		input.focus();
		return;
	    }
	    const t = e.target.closest('button');
	    if (!t)
		return;
	    if (t.classList.contains('as-send'))
		send();
	    else if (t.classList.contains('as-stop'))
		act('stop');
	    else if (t.classList.contains('as-decide'))
		decide(t.dataset.id, t.dataset.decision);
	    else if (t.classList.contains('as-mention'))
		pickMention(Number(t.dataset.i));
	    else if (t.classList.contains('as-chip-x')) {
		state.context.splice(Number(t.dataset.i), 1);
		renderChips();
	    } else if (t.classList.contains('as-csv')) {
		const p = partOf(t.dataset.msg, t.dataset.part);
		if (p && p.table)
		    csv(p.table);
	    } else if (t.classList.contains('as-save-table')) {
		const name = prompt(app.utils.t('Name of the new data table (letters, digits, underscore):'), 'assistant_result');
		if (!name)
		    return;
		const data = await act('save_table', { message: t.dataset.msg, part: Number(t.dataset.part), name: name.trim() });
		if (data)
		    app.utils.toast({ type: 'success', title: app.utils.t('Saved'), body: app.utils.tn('Data table {:table}: {:n} row', 'Data table {:table}: {:n} rows', data.rows, { table: `<a href="${esc(data.url)}">${esc(data.name)}</a>` }), delay: 8000 });
	    } else if (t.classList.contains('as-revert')) {
		if (confirm(app.utils.t('Put the workflow\'s draft back as it was before this change?')))
		    act('revert', { checkpoint: t.dataset.checkpoint });
	    } else if (t.classList.contains('as-apply')) {
		const m = messageOf(t.dataset.msg);
		const p = m && (m.parts || []).find((x) => x.type === 'canvas' && x.status === 'new');
		if (p && confirm(app.utils.t('Replace the canvas with the steps of this answer?')))
		    putCanvas(m, p, true);
	    } else if (t.classList.contains('as-undo')) {
		const k = o.wf + ':' + t.dataset.msg;
		const d = designer();
		if (!undo[k] || !d || !confirm(app.utils.t('Put back the steps as they were before this change? Later changes are undone too.')))
		    return;
		d.setNodes(undo[k]);
		state.sent = JSON.stringify(d.getNodes());
		//this change and the later ones can no longer be undone
		const msgs = state.conv.messages;
		msgs.slice(msgs.findIndex((x) => x.id === t.dataset.msg)).forEach((x) => { delete undo[o.wf + ':' + x.id]; });
		render();
	    }
	});
	removeBtn?.addEventListener('click', remove);

	//the designer: a new conversation (this one emptied); the page: this one deleted, the page of a new one
	async function remove() {
	    if (!confirm(o.wf ? app.utils.t('Start a new conversation? Everyone who may change this workflow sees it go; the canvas is not changed.') : app.utils.t('Delete this conversation?')))
		return;
	    if (!await act('remove'))
		return;
	    if (o.wf) {
		state.conv.messages = [];
		render();
	    } else {
		window.location.href = o.pageUrl;
	    }
	}

	root.addEventListener('toggle', (e) => {
	    const d = e.target;
	    if (d.tagName === 'DETAILS' && d.dataset.key) {
		if (d.open)
		    state.open.add(d.dataset.key);
		else
		    state.open.delete(d.dataset.key);
	    }
	}, true);

	//the picker closed by a click elsewhere (the listener goes with the page)
	const outside = (e) => {
	    if (!root.isConnected)
		document.removeEventListener('click', outside);
	    else if (!root.contains(e.target))
		hideMentions();
	};
	document.addEventListener('click', outside);

	state.scroll = true;
	render();
	//o.load: the conversation read at once (the designer's panel gets only its id)
	if (o.load)
	    refresh();
	else
	    schedule();
	if (!o.compact)
	    input.focus();
	//sent from elsewhere on the page (ask); not while an answer is being written or waits for a decision
	return (text, context) => {
	    if (state.busy || working() || waiting()) {
		app.utils.toastText('warning', app.utils.t('Assistant'), waiting() ? app.utils.t('Run or skip the change it is waiting for first') : app.utils.t('It is still answering: wait for it, or stop it'));
		return;
	    }
	    request(text, context);
	};
    }

    //the designer's panel: open or closed as last time, toggled by the top-bar buttons, closed by .wfa-close; the conversation started when the panel has its place
    function panel(el, o) {
	inDesigner = null;
	if (!el)
	    return;
	const show = (open, remember) => {
	    el.classList.toggle('d-none', !open);
	    document.querySelectorAll('.btn-assistant-toggle').forEach((b) => {
		b.classList.toggle('active', open);
		b.setAttribute('aria-pressed', open ? 'true' : 'false');
	    });
	    if (!remember)
		return;
	    try {
		localStorage.setItem(OPEN_KEY, open ? '1' : '0');
	    } catch (e) {}
	    const input = el.querySelector('.as-input');
	    if (open && input && !input.disabled)
		input.focus();
	};
	let open = false;
	try {
	    open = localStorage.getItem(OPEN_KEY) === '1';
	} catch (e) {}
	show(open, false);
	document.querySelectorAll('.btn-assistant-toggle').forEach((b) => b.addEventListener('click', (e) => {
	    e.preventDefault();
	    show(el.classList.contains('d-none'), true);
	}));
	el.querySelectorAll('.wfa-close').forEach((b) => b.addEventListener('click', (e) => {
	    e.preventDefault();
	    show(false, true);
	}));
	if (o && document.getElementById(o.root))
	    inDesigner = { root: el, show: () => show(true, true), send: start(Object.assign({ compact: true, designer: () => app.Workflow.current }, o)) };
    }

    function ask(text, context) {
	if (!inDesigner || !inDesigner.root.isConnected)
	    return;
	inDesigner.show();
	inDesigner.send(text, context);
    }

    return { start, panel, ask };
})();
