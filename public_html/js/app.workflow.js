if (!window.app)
    window.app = {};

/*
    const designer = new app.Workflow('canvas-wrap', options);     (the canvas element, or its id)

    methods:
	fitView(),
	zoomBy(factor),
	showNode(id),
	getNodes(),
	setNodes(nodes),
	undo(),
	redo(),
	commitNow(),
	hasPendingChange(),
	applySaved(sent, nodes),
	setStepIssues(issues),
	destroy(),
	copySelected(), deleteSelected(), toggleSelected(): the steps selected (Shift + click, Shift + drag on the canvas, Ctrl+A), as Ctrl+C / Ctrl+X / Delete and the bar at the bottom
	setPinned(id, pinned): the pinned result of a step (null: none)
	setRun(run): an execution shown on the canvas (WorkflowController::runStatus; null: none)
//app.Workflow.current: the designer of the page (e.g. for the Assistant). A new one destroys the previous one: its listeners on the document removed, its editor / picker closed
//the designer's state and functions are the class's fields and methods;
//the steps / connections (WfNode, WfEdge) reach their designer through `d` (not enumerable: not in their JSON, the saved steps); the helpers without state
//(curves, the picker's markup and placement, the drag preview) stay functions of the module

*/

window.app.Workflow = (function() {

    /* ---------------- Node type definitions (Bootstrap Icons classes) ---------------- */
    const LOOP_HEADER = 40;   // vertical space reserved for the loop's header/label

    //undo / redo and autosave: each state of the steps and connections (data only: not the selection or the view) is kept as a snapshot; a change is
    //committed once the canvas is still for HISTORY_DELAY ms and no pointer is held (dragging, resizing, connecting): history[historyAt] is the current state, and
    //options.onCommit(snapshot) is told of each new current state (the page saves it); options.onHistoryChange({ canUndo, canRedo }) for the buttons
    const HISTORY_DELAY = 400;
    const HISTORY_MAX = 100;
    //CLD: 2026-12-26T14:00:00+02:00: the mark of steps copied to the clipboard (copyText)
    const COPIED = 'qflows-steps';

    //the designer of the page
    let current = null;

    //the badges of the steps in the execution shown (setRun), by status (WorkflowController::runStatus); not reached: none
    const RUN_STATUS = {
	done: { icon: 'bi-check-lg', title: app.utils.t('Done') },
	current: { icon: 'bi-play-fill', title: app.utils.t('Running') },
	sleep: { icon: 'bi-pause-fill', title: app.utils.t('Waiting (until its time comes)') },
	wait: { icon: 'bi-hourglass-split', title: app.utils.t('Waiting for its other inputs') },
	fail: { icon: 'bi-x-lg', title: app.utils.t('Failed') },
	skip: { icon: 'bi-slash-lg', title: app.utils.t('Switched off: passed over') },
	stopped: { icon: 'bi-stop-fill', title: app.utils.t('Stopped (the execution was killed here)') },
    };

    class Geometry {
	constructor(x, y, w, h) {
	    this.x = x || 0;
	    this.y = y || 0;
	    this.w = w || 0;
	    this.h = h || 0;
	}
    }

    let sequence = 1;
    class WfBaseNode {
	wfid = null;
	//designer: the app.Workflow it belongs to, as `d` (not enumerable: JSON.stringify, the saved steps and the snapshots, leave it out)
	constructor(designer, wfid, type) {
	    Object.defineProperty(this, 'd', { value: designer });
	    ++sequence;
	    this.wfid = wfid || this.getId(type);
	}

	getId(t) {
	    t = t || 'node';
	    //CLD: 2026-12-26T14:00:00+02:00: not one of the canvas (several steps are pasted at once)
	    let id;
	    do {
		id = `${t}-${sequence}-${Math.floor(Math.random()*1000)}`;
	    } while ((this.d.workflow || []).some((e) => e.wfid === id));
	    return id;
	}
    }

    class WfNode extends WfBaseNode {
	isNode = true;
	parentId = null;
	config = {};
	geometry = null;
	fqname = null;

	constructor(designer, wfid, fqname, geometry, title, config) {
	    super(designer, wfid, 'node');
	    this.title = title;
	    this.fqname = fqname;

	    if (!geometry.w || !geometry.h) {
		const def = designer.nodeDefs[fqname];
		geometry.w = def.minWidth;
		geometry.h = def.minHeight;
	    }
	    this.geometry = geometry;
	    this.config = config || {};
	}

	//CLD: 2026-12-26T14:00:00+02:00: the step's own options, set only when it has them (WfNode::DEFINITION): disabled (switched off), retry { tries, wait }, pinned { port, variables, from, at }
	setOptions(o) {
	    [ 'disabled', 'retry', 'pinned' ].forEach((k) => {
		if (o[k])
		    this[k] = o[k];
		else
		    delete this[k];
	    });
	}

	getDescendants(){
	    const direct = this.d.workflow.filter(n=>n.parentId===this.wfid);
	    let all = [...direct];
	    direct.forEach(d=>{ all = all.concat(d.getDescendants()); });

	    console.log('getDescendants: all=', all);

	    return all;
	}

	portPos(isInput, index){
	    const def = this.d.nodeDefs[this.fqname];
	    //the step's own outputs (outPortsOf); more than 2 are spread evenly
	    const count = isInput ? def.inputs : this.d.outPortsOf(this).count;
	    let ty;
	    if(count <= 1)
		ty = 0.5;
	    else if (count === 2)
		ty = index === 0 ? 0.34 : 0.66;
	    else
		ty = (index + 1) / (count + 1);
	    return { x: this.geometry.x + (isInput ? 0 : this.geometry.w), y: this.geometry.y + this.geometry.h*ty };
	}

	getDepth(){
	    let d = 0, cur = this;
	    const seen = new Set();
	    while(cur && cur.parentId && !seen.has(cur.wfid)){
    		seen.add(cur.wfid);
    		cur = this.d.workflow.find(n=>n.wfid===cur.parentId);
    		if(!cur)
    		    break;
    		d++;
	    }
	    return d;
	}

	//the header classes are shared with the step boxes
	renderContainer(def) {
    	    const title = window.app.utils.escapeHtml(this.title);
	    return `
	    <div class="node-box container-box" style="width:${this.geometry.w}px;height:${this.geometry.h}px;">
		<div class="node-header">
		    <span class="node-header-icon"><i class="bi ${def.icon}"></i></span>
		    <span class="node-header-title">${title}</span>
		</div>
	    </div>
	    `;
	}

	renderNote(def) {
    	    const hasText = this.config.text && this.config.text.trim().length > 0;
    	    const bodyText = hasText ? app.utils.escapeHtml(this.config.text) : app.utils.t('Click to add a description…');
    	    return `
    	    <div class="node-box note-box" style="width:${this.geometry.w}px;height:${this.geometry.h}px;">
		<i class="bi ${def.icon} note-icon"></i>
		<div class="note-body">${bodyText}</div>
	    </div>
	    `;
	}

	render() {
	    //the designer's state through this.d
	    const d = this.d;
    	    const def = d.nodeDefs[this.fqname];
	    //the step's outputs; tall enough for them (e.g. a Switch with many cases)
	    const outs = d.outPortsOf(this);
	    if (!def.isContainer && !def.isNote && this.geometry.h < d.minHeightFor(this))
		this.geometry.h = d.minHeightFor(this);
    	    const isDropTarget = d.dragState && d.dragState.dropTargetId === this.wfid && d.dragState.node.wfid !== this.wfid;
    	    const el = document.createElement('div');
    	    const isSelected = d.selected.has(this.wfid);

    	    //CLD: 2026-11-11T21:05:00+02:00: loops are .wf-loop, not .container: Bootstrap's .container max-width (1320px and less) capped a wide loop, its box
    	    //overflowing centred, shifted left with its ports, while edges start at the loop's real right edge
    	    el.className = 'node' + (def.isContainer ? ' wf-loop' : '') + (def.isNote ? ' note' : '') + (isSelected ? ' selected' : '') + (isDropTarget ? ' drop-target' : '') + (this.disabled ? ' is-off' : '');
    	    el.style.left = this.geometry.x + 'px';
    	    el.style.top = this.geometry.y + 'px';
    	    el.style.width = this.geometry.w + 'px';
    	    //CLD: 2026-11-12T23:00:00+02:00: the step's color from its type and name (the theme's [data-wf-type] / [data-wf-step] rules set --type-color)
    	    el.dataset.wfType = def.type;
    	    el.dataset.wfStep = def.type + '::' + def.name;
    	    el.dataset.id = this.wfid;

	    switch(true) {
		case def.isContainer:
    		    el.innerHTML = this.renderContainer(def);
    		    break;
    		case def.isNote:
    		    el.innerHTML = this.renderNote(def);
    		    break;
    		//laid out like the loop: icon and title in a header at the top of the box;
    		//below it, the variable the step sets (variableOf)
    		default:
    		    const title = window.app.utils.escapeHtml(this.title);
    		    const variable = d.variableOf(this);
    		    const varHtml = variable ? `<span class="node-var" title="${app.utils.t('Sets the variable {:name}', { name: window.app.utils.escapeHtml(variable) })}"><i class="bi bi-box-arrow-right"></i><span>${window.app.utils.escapeHtml(variable)}</span></span>` : '';
    		    //the step's label (its kind, e.g. Download File) in the body, above the variable
    		    const label = window.app.utils.escapeHtml(def.label || def.name || '');
    		    const labelHtml = label ? `<span class="node-label" title="${label}">${label}</span>` : '';
    		    el.innerHTML = `
        	    <div class="node-box step-box" style="width:${this.geometry.w}px;height:${this.geometry.h}px;">
        		<div class="node-header">
        		    <span class="node-header-icon"><i class="bi ${def.icon}"></i></span>
        		    <span class="node-header-title" title="${title}">${title}</span>
        		</div>
        		<div class="node-body">${labelHtml}${varHtml}</div>
        	    </div>
    		    `;
    		    break;
    	    }

	    //steps with connection problems get a small icon at the bottom-right (red: error, amber: warning),
	    //messages as tooltip; inside the step's box (already position: relative), else (containers, notes) the node itself
	    const issue = d.nodeIssues[this.wfid];
	    if (issue) {
		const isError = issue.level === 'error';
		const marker = app.utils.el('i', 'bi ' + (isError ? 'bi-exclamation-circle-fill text-danger' : 'bi-exclamation-triangle-fill text-warning'));
		marker.title = issue.messages.join('\n');
		Object.assign(marker.style, {
		    position: 'absolute',
		    right: '8px',
		    bottom: '6px',
		    fontSize: '0.9rem',
		    lineHeight: '1',
		    zIndex: '2',
		});
		(el.querySelector('.node-box') || el).appendChild(marker);
	    }

	    //scheduled steps (nodeDefs[..].scheduled, WfNode::$scheduled) get a small clock at the bottom-right, left of the problem
	    //marker if any: the daemon starts them on their schedule (util\Scheduler)
	    if (def.scheduled) {
		const marker = app.utils.el('i', 'bi bi-alarm text-muted');
		marker.title = app.utils.t('Runs on its schedule while the workflow is published');
		Object.assign(marker.style, {
		    position: 'absolute',
		    right: issue ? '26px' : '8px',
		    bottom: '6px',
		    fontSize: '0.9rem',
		    lineHeight: '1',
		    zIndex: '2',
		});
		(el.querySelector('.node-box') || el).appendChild(marker);
	    }

	    //CLD: 2026-12-26T14:00:00+02:00: its options at the bottom-left: switched off, retried on failure, a pinned result
	    const flags = [];
	    if (this.disabled)
		flags.push([ 'bi-slash-circle', app.utils.t('Switched off: a run passes over it, on its first output') ]);
	    if (this.retry)
		flags.push([ 'bi-arrow-repeat', app.utils.t('When it fails: {:tries} tries, {:wait} s apart', { tries: Number(this.retry.tries), wait: Number(this.retry.wait) }) ]);
	    if (this.pinned)
		flags.push([ 'bi-pin-angle-fill', app.utils.t('Pinned result: runs of the draft use it, the step does not run') ]);
	    if (flags.length) {
		const box = app.utils.el('div', 'node-flags');
		box.innerHTML = flags.map(([ icon, title ]) => `<i class="bi ${icon}" title="${app.utils.escapeHtml(title)}"></i>`).join('');
		(el.querySelector('.node-box') || el).appendChild(box);
	    }

	    //the execution shown (setRun): a badge at the top-right corner of the step (RUN_STATUS), its box outlined (.run-<status>)
	    const run = d.run && d.run.nodes[this.wfid];
	    const runDef = run && RUN_STATUS[run.status];
	    if (runDef) {
		el.classList.add('run-' + run.status);
		const badge = app.utils.el('span', 'run-badge run-badge-' + run.status);
		badge.innerHTML = `<i class="bi ${runDef.icon}"></i>`;
		badge.title = runDef.title + (run.runs > 1 ? ' (' + app.utils.tn('{:n} run', '{:n} runs', run.runs) + ')' : '');
		(el.querySelector('.node-box') || el).appendChild(badge);
	    }

    	    //one step selected; several have the bar at the bottom (renderSelectionBar)
    	    if(isSelected && d.selected.size === 1 && !d.options.readonly) {
    		const toolbar = app.utils.el('div', 'node-toolbar');
    		//type="button": the canvas is inside a <form>, so a plain button also submitted it (app.pjax then posted the page and closed the dialogs)
    		toolbar.innerHTML = `
        	<div class="btn-group btn-group-sm shadow-sm bg-white border rounded-2">
        	    <button type="button" class="btn btn-light tool-edit" title="${app.utils.t('Edit step')}"><i class="bi bi-pencil"></i></button>
        	    ${d.options.onRunStep && def.canRunAlone ? `<button type="button" class="btn btn-light tool-run" title="${app.utils.t('Run only this step')}"><i class="bi bi-play"></i></button>` : ''}
        	    ${d.options.onPinStep && def.canPin ? `<button type="button" class="btn btn-light tool-pin${this.pinned ? ' active' : ''}" title="${this.pinned ? app.utils.t('Pinned result…') : app.utils.t('Pin its result…')}"><i class="bi bi-pin-angle"></i></button>` : ''}
        	    ${def.canDisable ? `<button type="button" class="btn btn-light tool-off${this.disabled ? ' active' : ''}" title="${this.disabled ? app.utils.t('Switch on') : app.utils.t('Switch off')}"><i class="bi bi-power"></i></button>` : ''}
        	    <button type="button" class="btn btn-light text-danger tool-delete" title="${app.utils.t('Delete step')}"><i class="bi bi-trash"></i></button>
        	</div>
    		`;
    		//opens the step's editor (a dialog)
    		toolbar.querySelector('.tool-edit').addEventListener('click', (e)=>{
        	    e.stopPropagation();
        	    d.openEditor(this.wfid);
    		});
    		const tool = (name, fn) => toolbar.querySelector('.tool-' + name)?.addEventListener('click', (e) => {
        	    e.stopPropagation();
        	    fn();
    		});
    		tool('run', () => d.options.onRunStep(this));
    		tool('pin', () => d.options.onPinStep(this));
    		tool('off', () => d.toggleSelected());
    		toolbar.querySelector('.tool-delete').addEventListener('click', (e)=>{
        	    e.stopPropagation();
        	    d.deleteNode(this.wfid);
    		});
    		toolbar.addEventListener('pointerdown', e=>e.stopPropagation());
    		el.appendChild(toolbar);
    	    }

    	    // ports
    	    for(let i=0;i<def.inputs;i++){
    		const p = this.portPos(true, i);
    		const port = app.utils.el('div', 'port in');
    		port.style.left=(p.x - this.geometry.x - 1.5)+'px';
    		port.style.top=(p.y - this.geometry.y-8)+'px';
    		port.dataset.node = this.wfid;
    		port.dataset.dir='in';
    		port.dataset.index=i;
    		el.querySelector('.node-box').appendChild(port);
    	    }
    	    for(let i=0;i<outs.count;i++){
    		const p = this.portPos(false, i);
    		const port = app.utils.el('div', 'port out');
    		port.style.left=(p.x - this.geometry.x-5.5)+'px';
    		port.style.top=(p.y - this.geometry.y-5.5)+'px';
    		port.dataset.node = this.wfid;
    		port.dataset.dir='out';
    		port.dataset.index=i;
    		el.querySelector('.node-box').appendChild(port);
    		if(outs.labels){
        	    const lbl = app.utils.el('div', 'port-label');
        	    lbl.textContent = outs.labels[i];
        	    lbl.style.left = (p.x - this.geometry.x+9)+'px';
        	    lbl.style.top = (p.y - this.geometry.y-6)+'px';
        	    el.querySelector('.node-box').appendChild(lbl);
    		}
    	    }

    	    // resize handle (bottom-right corner of the box)
    	    if (!d.options.readonly) {
    		const handle = app.utils.el('div', 'resize-handle');
    		handle.addEventListener('pointerdown', (e)=>{
    		    e.stopPropagation();
    		    d.startNodeResize(e, this);
    		});
    		el.querySelector('.node-box').appendChild(handle);

    		el.querySelector('.node-box').addEventListener('pointerdown', (e)=>{
    		    if(e.target.classList.contains('port') || e.target.closest('.resize-handle')) return;
    		    d.startNodeDrag(e, this);
    		});
    	    }

    	    el.addEventListener('click', (e)=>{
    		if(d.dragMoved)
    		    return;
    		//CLD: 2026-12-26T14:00:00+02:00: with Shift, Ctrl or Cmd: added to the steps selected, or taken off them
    		if (e.shiftKey || e.ctrlKey || e.metaKey) {
    		    const ids = d.selectedSteps().map((n) => n.wfid);
    		    d.select(ids.includes(this.wfid) ? ids.filter((id) => id !== this.wfid) : [ ...ids, this.wfid ]);
    		    d.render();
    		    return;
    		}
    		//a second click on the same step within 400 ms (a double click) opens its editor; the first one re-renders the canvas, so the
    		//browser's dblclick never reaches the new element
    		const now = Date.now();
    		const twice = d.lastClick.id === this.wfid && now - d.lastClick.time < 400;
    		d.lastClick = { id: this.wfid, time: now };
    		d.selectedId = this.wfid;
    		d.render();
    		if (twice)
    		    d.openEditor(this.wfid);
    	    });

    	    d.worldEl.appendChild(el);

    	    // add-buttons on unconnected outputs
    	    if (!d.options.readonly) {
    		for(let i=0;i<outs.count;i++){
    		    const connected = d.workflow.some(ed=>ed.fromNode===this.wfid && ed.fromPort===i);
    		    if(connected)
    			continue;
    		    const p = this.portPos(false, i);
    		    const btn = document.createElement('button');
    		    //not a submit button (the canvas is inside a <form>)
    		    btn.type = 'button';
    		    btn.className='btn btn-sm btn-circle-xs btn-outline-primary add-btn';
    		    btn.style.position = 'absolute';
    		    btn.style.zIndex = 6;
    		    //after the output's label
    		    btn.style.left = (p.x + 14 + (outs.labels ? String(outs.labels[i]).length * 5 + 6 : 0))+'px';
		    btn.style.top = (p.y-10)+'px';
    		    btn.innerHTML = '<i class="bi bi-plus-lg"></i>';
    		    btn.title = app.utils.t('Add a step');
    		    btn.addEventListener('click', (e)=>{
    			e.preventDefault();
        		e.stopPropagation();
        		d.openPicker(btn, this, i);
    		    });
    		    d.worldEl.appendChild(btn);
    		}
    	    }
	}


    }

    class WfEdge extends WfBaseNode {
	isEdge = true;
	fromNode = null;
	fromPort = null;
	toNode = null;
	toPort = null;
	branch = null;

	constructor(designer, wfid, fromNode, fromPort, toNode, toPort, branch) {
	    super(designer, wfid, 'edge');
	    this.fromNode = fromNode;
	    this.fromPort = fromPort;
	    this.toNode = toNode;
	    this.toPort = toPort;
	    this.branch = branch;
	}

	render() {
	    var svg = '';
    	    const fn = this.d.workflow.find(n=>n.wfid===this.fromNode);
    	    const tn = this.d.workflow.find(n=>n.wfid===this.toNode);
    	    if(!fn||!tn)
    		return;
    	    const p1 = fn.portPos(false, this.fromPort);
    	    const p2 = tn.portPos(true, this.toPort);
    	    const d = bezier(p1.x,p1.y,p2.x,p2.y);
    	    const isSelected = this.wfid === this.d.selectedId;
    	    const sel = isSelected ? ' selected' : '';
	    //the execution shown (setRun): a connection passed (green, a tick in the middle) or carrying a token now (moving dashes)
	    const run = this.d.run ? this.d.run.edges[this.wfid] : null;
	    const runCls = run ? ' run-' + run : '';
    	    svg += `<path class="edge-hit" data-edge="${this.wfid}" d="${d}"></path>`;
    	    svg += `<path class="edge-path ${sel}${runCls}" data-edge="${this.wfid}" d="${d}" marker-end="url(#${run === 'passed' ? 'arrowhead-passed' : 'arrowhead'})"></path>`;
	    if (run === 'passed' && !(isSelected && !this.d.options.readonly)) {
		const mid = bezierPoint(p1.x,p1.y,p2.x,p2.y,0.5);
		svg += `<g class="edge-run-tick" transform="translate(${mid.x},${mid.y})"><title>${app.utils.t('Passed')}</title><circle r="7"></circle><path d="M-3.2,0.2 L-0.9,2.5 L3.4,-2.3"></path></g>`;
	    }

    	    if(isSelected && !this.d.options.readonly) {
    		const mid = bezierPoint(p1.x,p1.y,p2.x,p2.y,0.5);
    		svg += `<g class="edge-del" data-edge="${this.wfid}" transform="translate(${mid.x},${mid.y})">
        	    <circle r="10"></circle>
        	    <text x="0" y="4" text-anchor="middle">✕</text>
    		</g>`;
    	    }
    	    return svg;
	}
    }


    /* ---------------- Utilities ---------------- */
    function bezier(x1,y1,x2,y2) {
	const dx = Math.max(Math.abs(x2-x1)*0.55, 46);
	return `M ${x1} ${y1} C ${x1+dx} ${y1}, ${x2-dx} ${y2}, ${x2} ${y2}`;
    }

    function bezierPoint(x1,y1,x2,y2,t) {
	const dx = Math.max(Math.abs(x2-x1)*0.55, 46);
	const cx1=x1+dx, cy1=y1, cx2=x2-dx, cy2=y2;
	const mt=1-t;
	const x = mt*mt*mt*x1 + 3*mt*mt*t*cx1 + 3*mt*t*t*cx2 + t*t*t*x2;
	const y = mt*mt*mt*y1 + 3*mt*mt*t*cy1 + 3*mt*t*t*cy2 + t*t*t*y2;
	return {x,y};
    }

    function buildPicker() {
	//"no match" line; the search box is wired by showPicker()
	return $(`
	<div class="picker card bg-white p-2 position-fixed active-picker" style="z-index:20">
	    <!-- the "Advanced" switch: the advanced steps listed or not (wired by showPicker) -->
	    <div class="d-flex align-items-center justify-content-between gap-3 mb-2">
		<h6 class="mb-0">${app.utils.t('Add a step')}</h6>
		<div class="form-check form-switch small mb-0" title="${app.utils.t('List the advanced (technical) steps too; the search finds them always')}">
		    <input class="form-check-input picker-advanced-switch" type="checkbox" role="switch" id="picker-advanced-switch">
		    <label class="form-check-label text-muted" for="picker-advanced-switch">${app.utils.t('Advanced')}</label>
		</div>
	    </div>
	    <input type="text" class="form-control form-control-sm picker-search" placeholder="${app.utils.t('Search…')}" autocomplete="off">
	    <div class="nodes-container mt-2" style="overflow-y: scroll; max-height: 50vh;"></div>
	    <div class="picker-empty small text-muted px-1 d-none">${app.utils.t('No matching step')}</div>
	</div>
	`);
    }

    //moves a shown picker inside the window (10px from its edges); taller than the window: its list gets shorter and scrolls
    function fitPicker(picker) {
	const el = picker[0];
	const list = el.querySelector('.nodes-container');
	const margin = 10;
	const vw = window.innerWidth, vh = window.innerHeight;
	if (list)
	    list.style.maxHeight = '50vh';
	let r = el.getBoundingClientRect();
	if (list && r.height > vh - 2 * margin) {
	    list.style.maxHeight = Math.max(80, list.getBoundingClientRect().height - (r.height - (vh - 2 * margin))) + 'px';
	    r = el.getBoundingClientRect();
	}
	const left = Math.min(Math.max(margin, r.left), Math.max(margin, vw - r.width - margin));
	const top = Math.min(Math.max(margin, r.top), Math.max(margin, vh - r.height - margin));
	picker.css({ left: left + 'px', top: top + 'px' });
    }

    function buildDragPreview(def) {
	const el = $('<div>', {
	    css: { position: 'fixed', top: '-1000px', left: '-1000px', },
	    class: 'node',
	    'data-wf-type': def.type,
	    'data-wf-step': def.type + '::' + def.name,
	});
	//the step box's header (icon and name), as on the canvas
	const inner = $('<div>', { class: 'node-box step-box', width: def.defaultWidth + 'px', height: def.defaultHeight + 'px', })
	    .append($(`<div class="node-header"><span class="node-header-icon"><i class="bi ${def.icon}"></i></span><span class="node-header-title"></span></div>`))
	    .appendTo(el);
	inner.find('.node-header-title').text(def.label || '');

	return el;
    }


    //the designer of one canvas; its state is in its fields, its functions are its methods
    class Workflow {
	//a new instance starts clean
	constructor(root, options) {
	    if (current)
		current.destroy();
	    current = this;

	    this.options = options || {};
	    //node definitions, indexed by fqname; CLD: 2026-12-13T12:00:00+02:00: this designer's copy (the tab shares the page's, app.wfNodeDefs): loadNodes adds a
	    //stand-in for a step type the server does not have
	    this.nodeDefs = Object.assign({}, this.options.nodeDefs || {});
	    this.options.canvas = this.options.canvas || {};

	    //the listeners this designer adds outside its own elements (the document) or that must not stay on a reused element; destroy() removes them
	    this.unlisten = [];

	    this.wrapEl = null;
	    this.worldEl = null;
	    this.svgEl = null;

	    this.canvas = {
		pan: {
		    x: 80,
		    y: 120
		},
		zoom: 1,
	    };

	    /* ---------------- Dragging nodes ---------------- */
	    this.dragState = null;
	    this.dragMoved = false;

	    this.workflow = [];
	    this.selectedId = null;
	    //the step last told to options.onSelect
	    this.toldStep = null;
	    //problems per node from the server (options.issues): { wfid: { level: 'error'|'warning', messages: [...] } }
	    this.nodeIssues = {};
	    //errors in the steps' settings from the server (options.stepIssues; the draft is saved with them): { wfid: { config: JSON of the
	    //step's config when loaded, issues: [...] } }; shown while the step's config is unchanged (the server checks it again on save)
	    this.serverStepIssues = {};
	    //the execution shown on the canvas (setRun): { nodes: { wfid: { status, runs } }, edges: { wfid: status } }, null: none
	    this.run = null;
	    this.runJson = 'null';

	    //undo / redo (HISTORY_DELAY above)
	    this.history = [];
	    this.historyAt = -1;
	    this.historyTimer = null;
	    this.pointerHeld = false;

	    //the problems last told to the page (updateIssues)
	    this.lastIssuesJson = null;

	    //the step editor (openEditor) and the double click on a step
	    this.editor = null;
	    this.lastClick = { id: null, time: 0 };

	    //the listener that closes the open picker on a click outside it (showPicker)
	    this.pickerOutside = null;

	    //an editor left open by a previous page goes away
	    document.querySelectorAll('.modal.wf-editor').forEach((m) => m.remove());

	    //problems are computed live in render() (validateFlow)

	    //the element, or the element of id `root`
	    this.wrapEl = typeof root === 'string' ? document.getElementById(root) : root;
	    this.worldEl = this.wrapEl.getElementsByClassName('canvas-main')[0];
	    this.svgEl = this.wrapEl.getElementsByClassName('canvas-edges')[0];

	    this.worldEl.style.width = '4000px';
	    this.worldEl.style.height = '2600px';
	    this.worldEl.style.transformOrigin = '0 0';

	    this.svgEl.style.width = '4000px';
	    this.svgEl.style.height = '2600px';
	    this.svgEl.style.overflow = 'visible';
	    this.svgEl.style.pointerEvents = 'none';

	    this.loadNodes(this.options.workflow || []);
	    //the server's errors in the steps' settings, with each step's config as loaded
	    (this.options.stepIssues || []).forEach((i) => {
		const n = this.workflow.find((e) => e.wfid === i.node);
		if (!n)
		    return;
		this.serverStepIssues[n.wfid] = this.serverStepIssues[n.wfid] || { config: JSON.stringify(n.config ?? null), issues: [] };
		this.serverStepIssues[n.wfid].issues.push(i);
	    });

	    this.setupZoom();
	    //pinch to zoom (touch screens); before setupPan (its handler runs first)
	    this.setupPinch();
	    this.setupPan();

	    //setup initial canvas settings
	    if (this.options.canvas.zoom)
		this.canvas.zoom = parseFloat(this.options.canvas.zoom) || 1;
	    if (this.options.canvas.pan)
		this.canvas.pan = { x: parseFloat(this.options.canvas.pan.x) || 80, y: parseFloat(this.options.canvas.pan.y) || 120,};

	    if (!this.options.canvas.pan && !this.options.canvas.zoom)
		this.fit();

	    this.setupKeyboard();
	    //undo / redo; the first state is the steps as loaded
	    this.setupHistory();
	    if (!this.options.readonly) {
		this.history = [ this.snapshot() ];
		this.historyAt = 0;
	    }
	    this.setupPickerButton();

	    this.setupInspectorResize();
	    this.setupDebugResize();


	    this.render();
	}

	//CLD: 2026-12-26T14:00:00+02:00: what is selected: `selected`, the ids (steps, or one connection); selectedId: the last one, setting it selects that one only
	get selectedId() {
	    return this.lastSelected || null;
	}
	set selectedId(id) {
	    this.select(id ? [ id ] : []);
	}
	select(ids) {
	    this.selected = new Set(ids);
	    this.lastSelected = ids.length ? ids[ids.length - 1] : null;
	}
	selectedSteps() {
	    return this.workflow.filter((n) => n.isNode && this.selected.has(n.wfid));
	}

	//the designer of the page (null when there is none)
	static get current() {
	    return current;
	}

	/* ---------------- Public ---------------- */
	//the view fitted to the steps
	fitView() {
	    this.fit();
	    this.render();
	}

	//zoom in (factor > 1) or out (< 1) about the middle of the canvas (the toolbar's + / - buttons)
	zoomBy(factor) {
	    const r = this.wrapEl.getBoundingClientRect();
	    this.zoomAt(r.width / 2, r.height / 2, this.canvas.zoom * factor);
	}

	//select step `id` and centre the view on it (same zoom); e.g. a problem clicked in the debug panel
	showNode(id) {
	    const n = this.workflow.find(n => n.wfid === id);
	    if (!n)
		return;
	    const r = this.wrapEl.getBoundingClientRect();
	    this.canvas.pan.x = r.width / 2 - (n.geometry.x + n.geometry.w / 2) * this.canvas.zoom;
	    this.canvas.pan.y = r.height / 2 - (n.geometry.y + n.geometry.h / 2) * this.canvas.zoom;
	    if (this.options.onCanvasChange)
		this.options.onCanvasChange(this.canvas.pan, this.canvas.zoom);
	    this.selectedId = id;
	    this.render();
	}

	//the current steps and connections as plain data (as saved; e.g. the Assistant sends them to the server)
	getNodes() {
	    return JSON.parse(JSON.stringify(this.workflow));
	}

	//replaces the steps and connections (e.g. built by the Assistant, or its Undo): nothing selected, open editor / picker closed, the view
	//fitted; saved by the page's autosave (onCommit) and undone (Undo) as any change
	setNodes(nodes) {
	    if (this.options.readonly)
		return;
	    this.closePicker();
	    this.closeEditor();
	    this.workflow = [];
	    this.selectedId = null;
	    this.loadNodes(Array.isArray(nodes) ? nodes : Object.values(nodes || {}));
	    this.fit();
	    this.render();
	}

	//undo / redo (the toolbar buttons)
	undo() {
	    this.restore(this.historyAt - 1);
	}
	redo() {
	    this.restore(this.historyAt + 1);
	}

	//commit a change still waiting for the canvas to be still (e.g. before leaving the page, Run, Publish); whether one is waiting
	commitNow() {
	    this.commit();
	}
	hasPendingChange() {
	    return this.historyTimer !== null;
	}

	//after `sent` (a snapshot from onCommit) was saved: the steps' configs as the server saved them (normalized by their config forms: cast values,
	//defaults; e.g. a webhook token) replace those on the canvas, in the current state too (no new undo step), when nothing changed since; whether the canvas changed
	applySaved(sent, nodes) {
	    if (this.options.readonly || this.historyTimer !== null || this.history[this.historyAt] !== sent)
		return false;
	    const saved = {};
	    (Array.isArray(nodes) ? nodes : Object.values(nodes || {})).forEach((n) => { if (n && n.wfid) saved[n.wfid] = n; });
	    let changed = false;
	    this.workflow.forEach((n) => {
		const s = saved[n.wfid];
		if (!n.isNode || !s)
		    return;
		//an empty config comes back as [] (PHP)
		const config = (Array.isArray(s.config) && !s.config.length) || !s.config ? {} : s.config;
		if (JSON.stringify(config) !== JSON.stringify(n.config)) {
		    n.config = config;
		    changed = true;
		}
	    });
	    if (!changed)
		return false;
	    this.history[this.historyAt] = this.snapshot();
	    this.render();
	    clearTimeout(this.historyTimer);
	    this.historyTimer = null;
	    return true;
	}

	//the server's errors in the steps' settings after a save (as options.stepIssues), with each step's config now
	setStepIssues(issues) {
	    this.serverStepIssues = {};
	    (issues || []).forEach((i) => {
		const n = this.workflow.find((e) => e.wfid === i.node);
		if (!n)
		    return;
		this.serverStepIssues[n.wfid] = this.serverStepIssues[n.wfid] || { config: JSON.stringify(n.config ?? null), issues: [] };
		this.serverStepIssues[n.wfid].issues.push(i);
	    });
	    //not a change of the data: a commit is not started here (one already waiting is kept)
	    const pending = this.historyTimer !== null;
	    this.render();
	    if (!pending) {
		clearTimeout(this.historyTimer);
		this.historyTimer = null;
	    }
	}

	//show an execution on the canvas (the Executions panel's selected one, refreshed while it runs): `run` as WorkflowController::runStatus,
	//null: none. Steps / connections not on the canvas (e.g. a published version's) are left out. Drawn again only when it changed; not a change of the data (as setStepIssues)
	setRun(run) {
	    const json = JSON.stringify(run || null);
	    if (json === this.runJson)
		return;
	    this.runJson = json;
	    this.run = run ? { nodes: run.nodes || {}, edges: run.edges || {} } : null;
	    const pending = this.historyTimer !== null;
	    this.render();
	    if (!pending) {
		clearTimeout(this.historyTimer);
		this.historyTimer = null;
	    }
	}

	//a change still waiting is committed (onCommit: the page saves it), the editor / picker closed, the listeners removed, the palette button taken off
	destroy() {
	    if (this.historyTimer !== null && !this.options.readonly)
		this.commit();
	    clearTimeout(this.historyTimer);
	    this.historyTimer = null;
	    this.closePicker();
	    this.closeEditor();
	    this.unlisten.splice(0).forEach((f) => f());
	    if (this.wrapEl)
		$(this.wrapEl).find('.btn-palette, .wf-empty, .wf-selection-bar, .wf-marquee').remove();
	    if (current === this)
		current = null;
	}

	/* ---------------- Internals ---------------- */
	//a listener removed by destroy()
	listen(target, type, fn, opts) {
	    target.addEventListener(type, fn, opts);
	    this.unlisten.push(() => target.removeEventListener(type, fn, opts));
	}

	//the outputs of step n: { count, labels } (labels null = numbered). Steps whose outputs follow their config (def.outPorts, e.g. Switch: one per
	//case) read them from its rows (missing: the field's default); keep in sync with WfNode::outLabelsFor
	outPortsOf(n) {
	    const def = this.nodeDefs[n.fqname] || {};
	    const p = def.outPorts;
	    if (!p)
		return { count: def.outputs || 0, labels: def.outLabels || null };
	    //outputs that depend on a setting ({ field, values: { value: [ labels ] } }; another value = the class's own outputs)
	    if (p.field) {
		let value = n.config ? n.config[p.field] : undefined;
		//def.portDefault (WfNode::withCanvasHints; the definitions have no configSchema: openEditor asks it)
		if (value === undefined || value === null)
		    value = def.portDefault;
		const labels = (p.values || {})[String(value)];
		return labels ? { count: labels.length, labels: labels } : { count: def.outputs || 0, labels: def.outLabels || null };
	    }
	    let rows = n.config ? n.config[p.rows] : undefined;
	    if (!Array.isArray(rows))
		rows = Array.isArray(def.portDefault) ? def.portDefault : [];
	    const labels = rows.map((r, i) => (r && r[p.label] !== undefined && r[p.label] !== null && r[p.label] !== '') ? String(r[p.label]) : String(i + 1)).concat(p.after || []);
	    return { count: labels.length, labels: labels };
	}

	//the variable a step sets, shown in its box: its first setting marked as a variable name to write (variableName 'write'),
	//or that setting's default; '' when it has none (loops: they show only their header)
	variableOf(n) {
	    const def = this.nodeDefs[n.fqname] || {};
	    if (def.isContainer || def.isNote)
		return '';
	    //def.writeVariable (WfNode::withCanvasHints)
	    const f = def.writeVariable;
	    if (!f)
		return '';
	    const value = (n.config && n.config[f.key] !== undefined && n.config[f.key] !== null) ? n.config[f.key] : f.default;
	    return (value === undefined || value === null) ? '' : String(value).trim();
	}

	//the height a step needs for its outputs (more than 2: 26px each)
	minHeightFor(n) {
	    const count = this.outPortsOf(n).count;
	    return count > 2 ? (count + 1) * 26 : 0;
	}

	toWorld(clientX, clientY){
	    const r = this.wrapEl.getBoundingClientRect();
	    return { x:(clientX - r.left - this.canvas.pan.x) / this.canvas.zoom, y:(clientY - r.top - this.canvas.pan.y) / this.canvas.zoom };
	}

	fit(){
	    const canvas = this.canvas;
	    if (!this.workflow.length) {
		canvas.pan = { x:80, y:120};
		canvas.zoom=1;

		if (this.options.onCanvasChange)
		    this.options.onCanvasChange(canvas.pan, canvas.zoom);
		return;
	    }
	    const margin = 100;
	    const nodes = this.workflow.filter(n => n.isNode);
	    const xs = nodes.map(n=>n.geometry.x), ys = nodes.map(n=>n.geometry.y);
	    const rights = nodes.map(n=>n.geometry.x + n.geometry.w), bottoms = nodes.map(n=>n.geometry.y + n.geometry.h);
	    const minX=Math.min(...xs) - margin, maxX=Math.max(...rights) + margin;
	    const minY=Math.min(...ys) - margin, maxY=Math.max(...bottoms) + margin;
	    const r = this.wrapEl.getBoundingClientRect();

	    const z = Math.min(r.width/(maxX-minX), r.height/(maxY-minY), 1.2);
	    canvas.zoom = Math.max(0.4, Math.min(1.6, z));
	    canvas.pan.x = (r.width - (maxX-minX) * canvas.zoom)/2 - minX * canvas.zoom;
	    canvas.pan.y = (r.height - (maxY-minY) * canvas.zoom)/2 - minY * canvas.zoom;

	    if (this.options.onCanvasChange)
		this.options.onCanvasChange(canvas.pan, canvas.zoom);
	}

	/* ---------------- Canvas pan & zoom ---------------- */
	setupPan() {
	    //listen()
	    this.listen(this.wrapEl, 'pointerdown', (e) => {
		let panState = null;

		if(e.target !== this.wrapEl && e.target !== this.svgEl && e.target !== this.worldEl) {
    		    if(e.target.tagName !== 'svg' && e.target !== this.svgEl)
    			return;
		}
		//a second finger on the canvas is a pinch (setupPinch), not a new pan
		if (this.pinchState)
		    return;
		//CLD: 2026-12-26T14:00:00+02:00: Shift + drag selects the steps it goes over
		if (e.shiftKey && e.button === 0) {
		    this.startMarquee(e);
		    return;
		}
		const several = this.selected.size > 1;
		this.selectedId=null;
		if (several)
		    this.render();
		//pointerId: only this pointer's moves pan (with two fingers down, the other one's moves came here too)
		const pointerId = e.pointerId;
		panState = {startX:e.clientX, startY:e.clientY, ox:this.canvas.pan.x, oy:this.canvas.pan.y};
		this.wrapEl.classList.add('panning');

		const onPan = (e) => {
    		    if(!panState || e.pointerId !== pointerId)
    			return;
    		    this.canvas.pan.x = panState.ox + (e.clientX - panState.startX);
    		    this.canvas.pan.y = panState.oy + (e.clientY - panState.startY);
    		    this.worldEl.style.transform = `translate(${this.canvas.pan.x}px, ${this.canvas.pan.y}px) scale(${this.canvas.zoom})`;

		    if (this.options.onCanvasChange)
			this.options.onCanvasChange(this.canvas.pan, this.canvas.zoom);
		};
		//pointercancel; only this pointer's up ends it; also ended by a pinch starting (this.endPan)
		const endPan = (e) => {
		    if (e && e.pointerId !== pointerId)
			return;
    		    panState=null;
		    this.endPan = null;
    		    this.wrapEl.classList.remove('panning');
    		    document.removeEventListener('pointermove', onPan);
    		    document.removeEventListener('pointerup', endPan);
    		    document.removeEventListener('pointercancel', endPan);
		};
		this.endPan = endPan;

		document.addEventListener('pointermove', onPan);
		document.addEventListener('pointerup', endPan);
		document.addEventListener('pointercancel', endPan);
	    });
	}

	//pinch to zoom on touch screens (two fingers on the canvas; the wheel is setupZoom). The point between the fingers stays
	//under them: the canvas zooms by the change of their distance and moves with their midpoint, so it also pans. Started when a second finger touches the canvas
	//while the first one pans it (not during a step drag, resize or a new connection), ending that pan; ends when a finger lifts (the other one does not pan
	//then: a new touch does). #canvas-wrap has touch-action none (theme local/_workflow.scss), so the browser does not zoom or scroll the page instead
	setupPinch() {
	    const touches = new Map(); //pointerId -> { x, y }, the fingers down on the canvas
	    this.pinchState = null;

	    const distMid = () => {
		const [ a, b ] = [ ...touches.values() ];
		const r = this.wrapEl.getBoundingClientRect();
		return { d: Math.hypot(b.x - a.x, b.y - a.y), mx: (a.x + b.x) / 2 - r.left, my: (a.y + b.y) / 2 - r.top };
	    };

	    //capture: before setupPan's handler, which must see pinchState
	    this.listen(this.wrapEl, 'pointerdown', (e) => {
		if (e.pointerType !== 'touch')
		    return;
		//the first finger of a new gesture: fingers whose lift was missed (e.g. lifted outside the window) are dropped, else they would count
		if (e.isPrimary)
		    touches.clear();
		touches.set(e.pointerId, { x: e.clientX, y: e.clientY });
		//only while the first finger pans the canvas (this.endPan set; not when it drags, resizes or connects a step)
		if (touches.size !== 2 || !this.endPan || this.pinchState)
		    return;
		const { d, mx, my } = distMid();
		if (d < 10)
		    return;
		//the second finger, also when on a step, is the pinch's only (no step drag)
		e.stopPropagation();
		this.endPan();
		const canvas = this.canvas;
		this.pinchState = { d0: d, wx: (mx - canvas.pan.x) / canvas.zoom, wy: (my - canvas.pan.y) / canvas.zoom, z0: canvas.zoom };
		this.wrapEl.classList.add('panning');
	    }, true);

	    this.listen(document, 'pointermove', (e) => {
		if (!touches.has(e.pointerId))
		    return;
		touches.set(e.pointerId, { x: e.clientX, y: e.clientY });
		const ps = this.pinchState;
		if (!ps || touches.size < 2)
		    return;
		const canvas = this.canvas;
		const { d, mx, my } = distMid();
		canvas.zoom = Math.min(1.6, Math.max(0.4, ps.z0 * d / ps.d0));
		canvas.pan.x = mx - ps.wx * canvas.zoom;
		canvas.pan.y = my - ps.wy * canvas.zoom;
		this.worldEl.style.transform = `translate(${canvas.pan.x}px, ${canvas.pan.y}px) scale(${canvas.zoom})`;

		if (this.options.onCanvasChange)
		    this.options.onCanvasChange(canvas.pan, canvas.zoom);
	    });

	    const release = (e) => {
		if (!touches.delete(e.pointerId))
		    return;
		if (this.pinchState) {
		    this.pinchState = null;
		    this.wrapEl.classList.remove('panning');
		}
	    };
	    this.listen(document, 'pointerup', release);
	    this.listen(document, 'pointercancel', release);
	}

	setupZoom() {
	    //listen()
	    this.listen(this.wrapEl, 'wheel', (e)=>{
		e.preventDefault();
		const r = this.wrapEl.getBoundingClientRect();
		//zoomAt (shared with zoomBy)
		this.zoomAt(e.clientX - r.left, e.clientY - r.top, this.canvas.zoom * (e.deltaY>0 ? 0.9 : 1.1));
	    }, {passive:false});
	}

	//zoom to `zoom` (kept within 0.4 - 1.6) with the canvas point at (cx, cy) staying where it is
	zoomAt(cx, cy, zoom) {
	    const canvas = this.canvas;
	    const worldX = (cx - canvas.pan.x) / canvas.zoom, worldY = (cy - canvas.pan.y) / canvas.zoom;
	    const newZoom = Math.min(1.6, Math.max(0.4, zoom));
	    canvas.pan.x = cx - worldX * newZoom;
	    canvas.pan.y = cy - worldY * newZoom;
	    canvas.zoom = newZoom;

	    this.worldEl.style.transform = `translate(${canvas.pan.x}px, ${canvas.pan.y}px) scale(${canvas.zoom})`;

	    if (this.options.onCanvasChange)
		this.options.onCanvasChange(canvas.pan, canvas.zoom);
	}


	/* ---------------- Resizing nodes ---------------- */
	startNodeResize(e, node){
	    if (this.options.readonly)
		return;

	    let resizeState = null;

	    e.preventDefault();
	    resizeState = { node, startX:e.clientX, startY:e.clientY, ow:node.geometry.w, oh:node.geometry.h };

	    const onNodeResize = (e) => {
		if(!resizeState)
		    return;

		const node = resizeState.node;
    		const def = this.nodeDefs[node.fqname];
    		const dx = (e.clientX - resizeState.startX) / this.canvas.zoom;
    		const dy = (e.clientY - resizeState.startY) / this.canvas.zoom;
    		let newW = Math.max(def.minWidth, resizeState.ow + dx);
    		let newH = Math.max(def.minHeight, resizeState.oh + dy);
    		//isContainer (`container` does not exist: loops could be shrunk smaller than their steps)
    		if(def.isContainer) {
    		    // never shrink a loop smaller than the children it currently holds
    		    const kids = this.workflow.filter(n=>n.parentId===node.wfid);
    		    if(kids.length){
        		const kidRight = Math.max(...kids.map(k=>k.geometry.x + k.geometry.w)) - node.geometry.x + 20;
			const kidBottom = Math.max(...kids.map(k=>k.geometry.y + k.geometry.h)) - node.geometry.y + 20;
        		newW = Math.max(newW, kidRight);
        		newH = Math.max(newH, kidBottom);
    		    }
    		}
    		node.geometry.w = newW;
    		node.geometry.h = newH;
    		this.render();
	    };

	    const endNodeResize = () => {
    		resizeState = null;
    		document.removeEventListener('pointermove', onNodeResize);
    		document.removeEventListener('pointerup', endNodeResize);
	    };

	    document.addEventListener('pointermove', onNodeResize);
	    document.addEventListener('pointerup', endNodeResize);
	}


	/* ---------------- Keyboard ---------------- */
	//once per designer, removed by destroy(); the read-only and "designer still on the page" checks are made per key press (after leaving the designer,
	//Delete must not act on its old selection)
	setupKeyboard() {
	    this.listen(document, 'keydown', (e)=>{
		if (this.options.readonly || !this.wrapEl || !document.body.contains(this.wrapEl))
		    return;
		const tag = (e.target.tagName||'').toLowerCase();
		if(tag==='input'||tag==='textarea'||tag==='select')
		    return;
		//keys pressed while working in the inspector never act on the canvas
		//nor in a dialog (the step editor)
		if(e.target.closest && (e.target.closest('.inspector') || e.target.closest('.modal')))
		    return;
		if (document.querySelector('.modal.show'))
		    return;
		if((e.key==='Delete'||e.key==='Backspace')) {
    		    if(this.selectedId)
    			this.deleteSelected();
		}
	    });

	    //CLD: 2026-12-26T14:00:00+02:00: Ctrl+A: all the steps; Escape: none
	    this.listen(document, 'keydown', (e) => {
		if (!this.ownsKeys(e))
		    return;
		if (e.key === 'Escape' && this.selected.size) {
		    this.select([]);
		    this.render();
		} else if ((e.ctrlKey || e.metaKey) && !e.shiftKey && (e.key || '').toLowerCase() === 'a') {
		    e.preventDefault();
		    this.select(this.workflow.filter((n) => n.isNode).map((n) => n.wfid));
		    this.render();
		}
	    });
	    //no text of the page selected by Shift + click / drag on the canvas, nor left selected: Ctrl+C would copy it instead of the steps
	    this.listen(this.wrapEl, 'mousedown', (e) => {
		if (!this.ownsKeys(e))
		    return;
		window.getSelection()?.removeAllRanges();
		if (e.shiftKey)
		    e.preventDefault();
	    });
	    //the browser's own clipboard events (Ctrl+C / X / V, no permission asked): steps go from a workflow to another, also in another tab. Text selected on the page is
	    //copied as usual
	    const copy = (e) => {
		if (!this.ownsKeys(e) || String(window.getSelection() || '') !== '' || !this.selectedSteps().length)
		    return;
		e.preventDefault();
		e.clipboardData.setData('text/plain', this.copyText());
		if (e.type === 'cut' && !this.options.readonly) {
		    //a loop with the steps inside it, which were copied
		    this.select(this.selectedDeep().map((n) => n.wfid));
		    this.deleteSelected();
		}
	    };
	    this.listen(document, 'copy', copy);
	    this.listen(document, 'cut', copy);
	    this.listen(document, 'paste', (e) => {
		if (!this.ownsKeys(e) || this.options.readonly)
		    return;
		if (this.paste(e.clipboardData.getData('text/plain')))
		    e.preventDefault();
	    });
	    //where the pointer is on the canvas (paste); null: not on it
	    this.pointerAt = null;
	    this.listen(this.wrapEl, 'pointermove', (e) => { this.pointerAt = { x: e.clientX, y: e.clientY }; });
	    this.listen(this.wrapEl, 'pointerleave', () => { this.pointerAt = null; });
	}

	//whether a key or clipboard event is for the canvas: not one of a field, the inspector or a dialog, nor after the page was left
	ownsKeys(e) {
	    if (!this.wrapEl || !document.body.contains(this.wrapEl) || document.querySelector('.modal.show'))
		return false;
	    const t = e.target && e.target.closest ? e.target : document.body;
	    return !t.isContentEditable && !t.closest('input, textarea, select, .inspector, .modal, .active-picker');
	}

	/* ---------------- Several steps ---------------- */
	//CLD: 2026-12-26T14:00:00+02:00: Shift + drag on the canvas: the steps the rectangle touches, with those selected before
	startMarquee(e) {
	    const before = this.selectedSteps().map((n) => n.wfid);
	    const from = this.toWorld(e.clientX, e.clientY);
	    const r = this.wrapEl.getBoundingClientRect();
	    const box = app.utils.el('div', 'wf-marquee');
	    this.wrapEl.appendChild(box);
	    const pointerId = e.pointerId;
	    let to = from;
	    const move = (ev) => {
		if (ev.pointerId !== pointerId)
		    return;
		to = this.toWorld(ev.clientX, ev.clientY);
		Object.assign(box.style, { left: Math.min(e.clientX, ev.clientX) - r.left + 'px', top: Math.min(e.clientY, ev.clientY) - r.top + 'px',
		    width: Math.abs(ev.clientX - e.clientX) + 'px', height: Math.abs(ev.clientY - e.clientY) + 'px' });
	    };
	    const end = (ev) => {
		if (ev.pointerId !== pointerId)
		    return;
		document.removeEventListener('pointermove', move);
		document.removeEventListener('pointerup', end);
		document.removeEventListener('pointercancel', end);
		box.remove();
		const [ x1, x2 ] = [ Math.min(from.x, to.x), Math.max(from.x, to.x) ];
		const [ y1, y2 ] = [ Math.min(from.y, to.y), Math.max(from.y, to.y) ];
		//a loop only when the rectangle holds it whole: else its steps could not be chosen inside it
		const hit = this.workflow.filter((n) => {
		    if (!n.isNode)
			return false;
		    const g = n.geometry;
		    return this.nodeDefs[n.fqname].isContainer ? g.x >= x1 && g.y >= y1 && g.x + g.w <= x2 && g.y + g.h <= y2
			: g.x < x2 && g.x + g.w > x1 && g.y < y2 && g.y + g.h > y1;
		}).map((n) => n.wfid);
		this.select([ ...new Set([ ...before, ...hit ]) ]);
		this.render();
	    };
	    document.addEventListener('pointermove', move);
	    document.addEventListener('pointerup', end);
	    document.addEventListener('pointercancel', end);
	}

	//the steps selected, with those inside the loops among them
	selectedDeep() {
	    const all = new Set(this.selectedSteps());
	    this.selectedSteps().forEach((n) => { if (this.nodeDefs[n.fqname].isContainer) n.getDescendants().forEach((c) => all.add(c)); });
	    return [ ...all ];
	}

	//all of them moved together (startNodeDrag, on one of several selected)
	startGroupDrag(e) {
	    const moved = this.selectedDeep().map((n) => ({ n, x: n.geometry.x, y: n.geometry.y }));
	    const move = (ev) => {
		const dx = (ev.clientX - e.clientX) / this.canvas.zoom, dy = (ev.clientY - e.clientY) / this.canvas.zoom;
		if (Math.abs(dx) > 2 || Math.abs(dy) > 2)
		    this.dragMoved = true;
		if (!this.dragMoved)
		    return;
		moved.forEach((m) => { m.n.geometry.x = m.x + dx; m.n.geometry.y = m.y + dy; });
		this.render();
	    };
	    const end = () => {
		document.removeEventListener('pointermove', move);
		document.removeEventListener('pointerup', end);
		document.removeEventListener('pointercancel', end);
		if (this.dragMoved)
		    this.relevel(moved.map((m) => m.n));
		//after the click of this drag (startNodeDrag)
		setTimeout(() => this.render(), 0);
	    };
	    document.addEventListener('pointermove', move);
	    document.addEventListener('pointerup', end);
	    document.addEventListener('pointercancel', end);
	}

	//steps `list` were placed together: each one in the loop it is on now (one inside a loop of the list stays in it), the connections that would cross a loop's border removed
	relevel(list) {
	    const ids = new Set(list.map((n) => n.wfid));
	    list.forEach((n) => {
		if (n.parentId && ids.has(n.parentId))
		    return;
		n.parentId = this.findContainerFor(n, ids);
		if (n.parentId)
		    this.growContainers(n);
	    });
	    const level = {};
	    this.workflow.forEach((n) => { if (n.isNode) level[n.wfid] = n.parentId || null; });
	    this.workflow = this.workflow.filter((c) => c.isNode || !(ids.has(c.fromNode) || ids.has(c.toNode)) || level[c.fromNode] === level[c.toNode]);
	}

	//switched off (all of them when one is on), or on again
	toggleSelected() {
	    if (this.options.readonly)
		return;
	    const steps = this.selectedSteps().filter((n) => this.nodeDefs[n.fqname].canDisable);
	    const off = steps.some((n) => !n.disabled);
	    steps.forEach((n) => n.setOptions({ disabled: off, retry: n.retry, pinned: n.pinned }));
	    this.render();
	}

	deleteSelected() {
	    if (this.options.readonly)
		return;
	    [ ...this.selected ].forEach((id) => this.removeNode(id));
	    this.select([]);
	    this.render();
	}

	setPinned(id, pinned) {
	    const n = this.workflow.find((e) => e.wfid === id);
	    if (!n || this.options.readonly)
		return;
	    n.setOptions({ disabled: n.disabled, retry: n.retry, pinned: pinned });
	    this.render();
	}

	//the steps selected (those inside a loop with it) and the connections between them, as text for the clipboard; their pinned results stay here
	copyText() {
	    const steps = this.selectedDeep();
	    const ids = new Set(steps.map((n) => n.wfid));
	    const edges = this.workflow.filter((e) => e.isEdge && ids.has(e.fromNode) && ids.has(e.toNode));
	    return JSON.stringify({ format: COPIED, nodes: [ ...steps, ...edges ].map((n) => { const c = JSON.parse(JSON.stringify(n)); delete c.pinned; return c; }) });
	}

	copySelected() {
	    const n = this.selectedSteps().length;
	    navigator.clipboard.writeText(this.copyText())
		.then(() => app.utils.toastText('success', app.utils.t('Copied'), app.utils.tn('{:n} step copied: paste it here or in another workflow (Ctrl+V)', '{:n} steps copied: paste them here or in another workflow (Ctrl+V)', n)))
		.catch(() => app.utils.toastText('error', app.utils.t('Not copied'), app.utils.t('The browser does not allow it: use Ctrl+C')));
	}

	//steps copied from a workflow (copyText) added here under new ids, at the pointer (else in the middle of the canvas), selected; whether `text` was steps.
	//A trigger only when the workflow has none; a step type this server does not have is left out
	paste(text) {
	    let data = null;
	    try {
		data = JSON.parse(text);
	    } catch (err) {}
	    if (!data || data.format !== COPIED || !Array.isArray(data.nodes))
		return false;
	    const num = (v) => Number.isFinite(Number(v)) ? Number(v) : 0;
	    const isMap = (v) => !!v && typeof v === 'object' && !Array.isArray(v);
	    let trigger = this.workflow.some((n) => n.isNode && this.nodeDefs[n.fqname].type === 'trigger');
	    const left = [];
	    const steps = data.nodes.filter((n) => {
		if (!n || !n.isNode || typeof n.fqname !== 'string' || !isMap(n.geometry))
		    return false;
		const def = this.nodeDefs[n.fqname];
		if (!def || def.unavailable || (def.type === 'trigger' && trigger)) {
		    left.push(String(n.title || n.fqname));
		    return false;
		}
		trigger = trigger || def.type === 'trigger';
		return true;
	    });
	    if (left.length)
		app.utils.toastText('info', app.utils.t('Not pasted'), app.utils.t('{:steps}: the workflow has its trigger already, or the step type is not available here', { steps: left.join(', ') }));
	    if (!steps.length)
		return true;

	    const minX = Math.min(...steps.map((n) => num(n.geometry.x))), minY = Math.min(...steps.map((n) => num(n.geometry.y)));
	    const maxX = Math.max(...steps.map((n) => num(n.geometry.x) + num(n.geometry.w))), maxY = Math.max(...steps.map((n) => num(n.geometry.y) + num(n.geometry.h)));
	    const r = this.wrapEl.getBoundingClientRect();
	    const at = this.pointerAt ? this.toWorld(this.pointerAt.x, this.pointerAt.y) : this.toWorld(r.left + r.width / 2, r.top + r.height / 2);
	    const dx = Math.round(at.x - (minX + maxX) / 2), dy = Math.round(at.y - (minY + maxY) / 2);
	    const ids = {};
	    const added = steps.map((n) => {
		const g = n.geometry;
		const title = String(n.title || this.nodeDefs[n.fqname].label).slice(0, 100);
		const step = new WfNode(this, null, n.fqname, new Geometry(num(g.x) + dx, num(g.y) + dy, num(g.w), num(g.h)), title, isMap(n.config) ? n.config : {});
		step.setOptions({ disabled: n.disabled === true, retry: isMap(n.retry) ? { tries: num(n.retry.tries), wait: num(n.retry.wait) } : null });
		ids[n.wfid] = step;
		this.workflow.push(step);
		return step;
	    });
	    steps.forEach((n, i) => { added[i].parentId = n.parentId && ids[n.parentId] ? ids[n.parentId].wfid : null; });
	    data.nodes.forEach((e) => {
		if (e && e.isEdge && ids[e.fromNode] && ids[e.toNode])
		    this.workflow.push(new WfEdge(this, null, ids[e.fromNode].wfid, num(e.fromPort), ids[e.toNode].wfid, num(e.toPort), typeof e.branch === 'string' ? e.branch : null));
	    });
	    this.relevel(added);
	    //values of its own (e.g. a webhook's address)
	    added.forEach((n) => this.initNodeConfig(n));
	    this.select(added.map((n) => n.wfid));
	    this.render();
	    return true;
	}

	//the bar at the bottom of the canvas while several steps are selected
	renderSelectionBar() {
	    const steps = this.selectedSteps();
	    let bar = this.wrapEl.querySelector('.wf-selection-bar');
	    if (steps.length < 2) {
		if (bar)
		    bar.remove();
		return;
	    }
	    if (!bar) {
		bar = app.utils.el('div', 'wf-selection-bar position-absolute bottom-0 start-50 translate-middle-x mb-3 d-flex align-items-center gap-1 px-2 py-1 bg-body border rounded-3 shadow-sm text-nowrap');
		bar.addEventListener('pointerdown', (e) => e.stopPropagation());
		bar.addEventListener('click', (e) => {
		    const b = e.target.closest('button');
		    if (!b)
			return;
		    e.preventDefault();
		    e.stopPropagation();
		    ({ copy: () => this.copySelected(), off: () => this.toggleSelected(), del: () => this.deleteSelected(), none: () => { this.select([]); this.render(); } })[b.dataset.do]();
		});
		this.wrapEl.appendChild(bar);
	    }
	    const allOff = !steps.some((n) => this.nodeDefs[n.fqname].canDisable && !n.disabled);
	    const btn = (what, icon, label, cls) => `<button type="button" class="btn btn-sm btn-light ${cls || ''}" data-do="${what}"><i class="bi ${icon} me-1"></i>${label}</button>`;
	    bar.innerHTML = `<span class="small text-body-secondary px-1">${app.utils.tn('{:n} step', '{:n} steps', steps.length)}</span>` + btn('copy', 'bi-copy', app.utils.t('Copy'))
		+ (this.options.readonly ? '' : btn('off', 'bi-power', allOff ? app.utils.t('Switch on') : app.utils.t('Switch off')) + btn('del', 'bi-trash', app.utils.t('Delete'), 'text-danger'))
		+ `<button type="button" class="btn-close ms-1" style="font-size: .7rem" data-do="none" aria-label="${app.utils.t('Select none')}" title="${app.utils.t('Select none')}"></button>`;
	}

	/* ---------------- Undo / redo, autosave ---------------- */
	//the steps and connections as saved (JSON)
	snapshot() {
	    return JSON.stringify(this.workflow);
	}

	//commit later (called by render(): the data may have changed)
	scheduleCommit() {
	    if (this.options.readonly || this.historyAt < 0)
		return;
	    clearTimeout(this.historyTimer);
	    this.historyTimer = setTimeout(() => this.commit(), HISTORY_DELAY);
	}

	//a new current state when the data differs from it (later states, the redo ones, are dropped)
	commit() {
	    clearTimeout(this.historyTimer);
	    this.historyTimer = null;
	    if (this.options.readonly || this.historyAt < 0)
		return;
	    if (this.pointerHeld) {
		this.scheduleCommit();
		return;
	    }
	    const s = this.snapshot();
	    if (s === this.history[this.historyAt])
		return;
	    this.history = this.history.slice(0, this.historyAt + 1);
	    this.history.push(s);
	    if (this.history.length > HISTORY_MAX)
		this.history.shift();
	    this.historyAt = this.history.length - 1;
	    this.historyChanged(true);
	}

	historyChanged(save) {
	    if (typeof this.options.onHistoryChange === 'function')
		this.options.onHistoryChange({ canUndo: this.historyAt > 0, canRedo: this.historyAt < this.history.length - 1 });
	    if (save && typeof this.options.onCommit === 'function')
		this.options.onCommit(this.history[this.historyAt]);
	}

	//go to state `at` (undo / redo): open editor / picker closed, the selection kept when the step is still there, the view not changed
	restore(at) {
	    this.commit();
	    if (this.options.readonly || at < 0 || at >= this.history.length || at === this.historyAt)
		return;
	    this.historyAt = at;
	    this.closePicker();
	    this.closeEditor();
	    this.workflow = [];
	    this.loadNodes(JSON.parse(this.history[at]));
	    this.select([ ...this.selected ].filter((id) => this.workflow.some((n) => n.wfid === id)));
	    this.render();
	    clearTimeout(this.historyTimer);
	    this.historyTimer = null;
	    this.historyChanged(true);
	}

	//pointers held anywhere (a drag, resize or new connection is not committed halfway); Ctrl+Z / Ctrl+Shift+Z / Ctrl+Y, Ctrl+S (commit now) on the canvas;
	//once per designer, removed by destroy()
	setupHistory() {
	    this.listen(document, 'pointerdown', () => { this.pointerHeld = true; }, true);
	    const release = () => {
		this.pointerHeld = false;
	    };
	    this.listen(document, 'pointerup', release, true);
	    this.listen(document, 'pointercancel', release, true);

	    this.listen(document, 'keydown', (e) => {
		if (this.options.readonly || !this.wrapEl || !document.body.contains(this.wrapEl) || !(e.ctrlKey || e.metaKey))
		    return;
		const key = (e.key || '').toLowerCase();
		if (key === 's') {
		    //saved anyway: the browser's Save page is not wanted here
		    e.preventDefault();
		    this.commit();
		    return;
		}
		//the text fields, the step editor and the Assistant have their own undo
		const tag = (e.target.tagName || '').toLowerCase();
		if (tag === 'input' || tag === 'textarea' || tag === 'select' || e.target.isContentEditable)
		    return;
		if (e.target.closest && (e.target.closest('.inspector') || e.target.closest('.modal')))
		    return;
		if (document.querySelector('.modal.show'))
		    return;
		if (key === 'z' && !e.shiftKey) {
		    e.preventDefault();
		    this.restore(this.historyAt - 1);
		} else if ((key === 'z' && e.shiftKey) || key === 'y') {
		    e.preventDefault();
		    this.restore(this.historyAt + 1);
		}
	    });
	}

	/* ---------------- Mutations ---------------- */
	deleteNode(id){
	    this.removeNode(id);
	    this.selectedId = null;
	    this.render();
	}

	removeNode(id) {
	    // deleting a loop container releases its children rather than deleting them
	    this.workflow.filter(n=>n.parentId===id).forEach(n=>n.parentId=null);

	    this.workflow = this.workflow.filter(n=>n.wfid!==id);
	    this.workflow = this.workflow.filter(e=>e.fromNode!==id && e.toNode!==id);
	}

	/* ---------------- Dragging nodes ---------------- */
	//module level: also places new steps in the loop they are added to
	// find the innermost loop container whose bounds contain a node's center
	findContainerFor(node, excludeIds){
	    const nodeDefs = this.nodeDefs;
	    //a trigger cannot be placed in a loop (it starts the workflow, not an iteration)
	    if (nodeDefs[node.fqname].type === 'trigger')
		return null;
	    //nor a loop in another loop
	    if (nodeDefs[node.fqname].isContainer)
		return null;
	    const cx = node.geometry.x + node.geometry.w/2, cy = node.geometry.y + node.geometry.h/2;
	    let best = null;
	    this.workflow.filter(n=>n.isNode).forEach(cand=>{
		if(cand.wfid === node.wfid || excludeIds.has(cand.wfid))
		    return;

		if (!nodeDefs[cand.fqname].isContainer)
		    return;

		const inside = cx > cand.geometry.x + 10 && cx < cand.geometry.x + cand.geometry.w - 10 &&
		    cy > cand.geometry.y + LOOP_HEADER && cy < cand.geometry.y + cand.geometry.h - 10;
		if(inside && (!best || cand.geometry.w*cand.geometry.h < best.area))
		    best = {wfid:cand.wfid, area:cand.geometry.w * cand.geometry.h};
	    });
	    return best ? best.wfid : null;
	}

	//grows the loops holding `node` (innermost first) so it fits inside, with the same margins as the resize rule
	growContainers(node) {
	    let child = node;
	    let parent = this.workflow.find(n => n.wfid === child.parentId);
	    while (parent && this.nodeDefs[parent.fqname].isContainer) {
		parent.geometry.w = Math.max(parent.geometry.w, child.geometry.x + child.geometry.w - parent.geometry.x + 20);
		parent.geometry.h = Math.max(parent.geometry.h, child.geometry.y + child.geometry.h - parent.geometry.y + 20);
		child = parent;
		parent = this.workflow.find(n => n.wfid === child.parentId);
	    }
	}

	startNodeDrag(e, node){
	    if (this.options.readonly)
		return;

	    e.stopPropagation();
	    this.dragMoved = false;
	    //one of several selected: all of them
	    if (this.selected.size > 1 && this.selected.has(node.wfid)) {
		this.startGroupDrag(e);
		return;
	    }
	    const def = this.nodeDefs[node.fqname];
	    const descendants = def.isContainer ? node.getDescendants() : [];

	    const childOrigins = def.isContainer ? descendants.map(n=>({n, ox:n.geometry.x, oy:n.geometry.y})) : null;
	    const excludeIds = new Set([node.wfid, ...descendants.map(n=>n.wfid)]);
	    this.dragState = { node, startX:e.clientX, startY:e.clientY, ox:node.geometry.x, oy:node.geometry.y, childOrigins, excludeIds, dropTargetId:node.parentId };

	    const onNodeDrag = (e) => {
		const dragState = this.dragState;
    		if(!dragState)
    		    return;
    		const dx = (e.clientX - dragState.startX) / this.canvas.zoom;
    		const dy = (e.clientY - dragState.startY) / this.canvas.zoom;
    		if(Math.abs(dx)>2||Math.abs(dy)>2)
    		    this.dragMoved = true;
    		dragState.node.geometry.x = dragState.ox + dx;
    		dragState.node.geometry.y = dragState.oy + dy;
    		if(dragState.childOrigins){
    		    dragState.childOrigins.forEach(c=>{ c.n.geometry.x = c.ox + dx; c.n.geometry.y = c.oy + dy; });
    		}
    		dragState.dropTargetId = this.findContainerFor(dragState.node, dragState.excludeIds);
    		this.render();
	    };

	    const endNodeDrag = () => {
		const dragState = this.dragState;
    		if(dragState) {
    		    //node moved to a different parent (or none)
    		    if (dragState.node.parentId != dragState.dropTargetId) {
    			//remove edges that are connected to this node
        		this.workflow = this.workflow.filter(n=> {
        		    if (n.isNode)
        			return true;
        		    return !(n.toNode === dragState.node.wfid || n.fromNode === dragState.node.wfid)
    			});
    		    }

    		    dragState.node.parentId = dragState.dropTargetId || null;
    		}

    		this.dragState = null;
    		document.removeEventListener('pointermove', onNodeDrag);
    		document.removeEventListener('pointerup', endNodeDrag);
    		// Defer the cleanup re-render (clears drop-target highlight, reorders DOM for
    		// the new parent/child stacking) until *after* the browser's native "click"
    		// event for this interaction has fired. Rebuilding the node DOM synchronously
    		// here would destroy the element the click is about to land on, silently
    		// breaking node selection.
    		setTimeout(() => this.render(), 0);
	    };

	    document.addEventListener('pointermove', onNodeDrag);
	    document.addEventListener('pointerup', endNodeDrag);
	}

	/* ---------------- Connecting ports ---------------- */
	startConnect(e, portEl){
	    if (this.options.readonly)
		return;

	    let connectState = null;

	    const node = this.workflow.find(n=>n.wfid===portEl.dataset.node);
	    const idx = +portEl.dataset.index;
	    const p = node.portPos(false, idx);
	    connectState = { fromNode:node, fromPort:idx, x:p.x, y:p.y };

	    //the input port the connection goes to: the one under the pointer, else the nearest within 16px (24px for a finger: it covers
	    //the port); used both for the highlight while moving and for the drop (the drop took only the port exactly under the pointer: a highlighted port near a
	    //finger was not connected; the highlight could also show several ports, now the nearest one)
	    const radius = e.pointerType === 'touch' ? 24 : 16;
	    const targetPort = (e) => {
		let best = null, bestDist = radius;
		document.querySelectorAll('.port.in').forEach(p => {
		    const r = p.getBoundingClientRect();
		    const dist = (e.target === p) ? 0 : Math.hypot(e.clientX - (r.left + r.width/2), e.clientY - (r.top + r.height/2));
		    if (dist < bestDist) {
			best = p;
			bestDist = dist;
		    }
		});
		return best;
	    };

	    const onConnectMove = (e) => {
    		if(!connectState)
    		    return;
    		const w = this.toWorld(e.clientX, e.clientY);
    		const d = bezier(connectState.x, connectState.y, w.x, w.y);
    		let temp = document.getElementById('temp-edge');
    		if(!temp){
    		    temp = document.createElementNS('http://www.w3.org/2000/svg','path');
    		    temp.id='temp-edge';
    		    temp.setAttribute('class','edge-path');
    		    temp.setAttribute('stroke-dasharray','5 4');
    		    this.svgEl.appendChild(temp);
    		}
    		temp.setAttribute('d', d);

    		const hit = targetPort(e);
    		document.querySelectorAll('.port.in').forEach(p=>{
    		    p.classList.toggle('compatible', p === hit);
    		});
	    };

	    const onConnectEnd = (e) => {
    		document.removeEventListener('pointermove', onConnectMove);
    		document.removeEventListener('pointerup', onConnectEnd);
    		const temp = document.getElementById('temp-edge');
    		if(temp)
    		    temp.remove();
    		document.querySelectorAll('.port.compatible').forEach(p=>p.classList.remove('compatible'));

    		if(!connectState)
		    return;
    		const els = document.elementsFromPoint(e.clientX, e.clientY);
    		const target = els.find(el=>el.classList && el.classList.contains('port') && el.classList.contains('in')) || targetPort(e);
    		if(target){
    		    const toNode = target.dataset.node;
    		    const toPort = +target.dataset.index;
    		    if(toNode !== connectState.fromNode.wfid){
    			//remove edges that are connected to target node/port
        		this.workflow = this.workflow.filter(n=> {
        		    if (n.isNode)
        			return true;
        		    return !(n.toNode===toNode && n.toPort===toPort)
    			});
        		const edge = new WfEdge(this, null, connectState.fromNode.wfid, connectState.fromPort, toNode, toPort);
        		//the source step's own output labels
        		const srcLabels = this.outPortsOf(connectState.fromNode).labels;
        		if(srcLabels)
        		    edge.branch = srcLabels[connectState.fromPort];
        		this.workflow.push(edge);
        		this.render();
    		    }
    		}
    		connectState = null;
	    };

	    document.addEventListener('pointermove', onConnectMove);
	    document.addEventListener('pointerup', onConnectEnd);
	}

	/* ---------------- New steps ---------------- */
	//steps of node types with their own initConfig() (nodeDefs[..].hasInitConfig) get their starting config
	//from the server right after they are added (e.g. a webhook token and URL); the inspector is refreshed if it shows the step
	initNodeConfig(node) {
	    const def = this.nodeDefs[node.fqname];
	    if (!def || !def.hasInitConfig || !this.options.nodeInitUrl)
		return;

	    $.getJSON(this.options.nodeInitUrl, { fqname: node.fqname })
		.done((resp) => {
		    if (!resp || !resp.config || typeof resp.config !== 'object' || !this.workflow.includes(node))
			return;
		    node.config = Object.assign({}, node.config || {}, resp.config);
		    //the step's editor, if open, shows the new values
		    if (this.editor && this.editor.nodeId === node.wfid) {
			this.editor.form.setData(Object.assign({}, node.config, this.nodeDefs[node.fqname].isNote ? {} : { __title: node.title }, node.retry ? { __tries: node.retry.tries, __wait: node.retry.wait } : {}));
			this.editor.before = null;
		    }
		    this.render();
		})
		.fail(() => console.error('Wf: cannot get the starting config of', node.fqname));
	}

	/* ---------------- Validation ---------------- */
	//client-side twin of models\Workflow::validateFlow (same rules and messages; the server check stays the
	//reference for saving and running): [ { level: 'error'|'warning', node: wfid|null, message } ]
	validateFlow() {
	    const issues = [];
	    const add = (level, node, message) => issues.push({ level, node, message });

	    const nodes = {};
	    const edges = [];
	    this.workflow.forEach((e) => {
		if (e.isNode)
		    nodes[e.wfid] = e;
		else if (e.isEdge)
		    edges.push(e);
	    });

	    //node types
	    const def = {};
	    Object.keys(nodes).forEach((id) => {
		let d = this.nodeDefs[nodes[id].fqname];
		if (!d) {
		    add('error', id, app.utils.t('Unknown step type'));
		    return;
		}
		//the step's own outputs when they follow its config (as Workflow::validateFlow)
		if (d.outPorts) {
		    const outs = this.outPortsOf(nodes[id]);
		    d = Object.assign({}, d, { outputs: outs.count, outLabels: outs.labels });
		}
		def[id] = d;
	    });

	    //the level of a step: the loop it is in, null at the top (keep in sync with Workflow::validateFlow)
	    const levelOf = (id) => {
		const parent = nodes[id].parentId;
		return (parent && def[parent] && def[parent].isContainer) ? parent : null;
	    };

	    //exactly one trigger
	    const triggers = Object.keys(def).filter((id) => def[id].type === 'trigger');
	    if (!triggers.length)
		add('error', null, app.utils.t('The workflow has no trigger'));
	    triggers.slice(1).forEach((id) => add('error', id, app.utils.t('Only one trigger is allowed')));
	    //a loop cannot be inside another loop (keep in sync with Workflow::validateFlow)
	    Object.keys(def).filter((id) => def[id].isContainer && levelOf(id) !== null).forEach((id) => add('error', id, 'A loop cannot be inside another loop'));
	    //a trigger cannot be inside a loop (keep in sync with Workflow::validateFlow)
	    triggers.forEach((id) => {
		const parent = nodes[id].parentId;
		if (parent && def[parent] && def[parent].isContainer)
		    add('error', id, 'A trigger cannot be inside a loop');
	    });

	    //connections
	    const seen = {}, adjacent = {}, inputsUsed = {}, outputsUsed = {};
	    edges.forEach((e) => {
		const from = e.fromNode, to = e.toNode;
		const fd = def[from], td = def[to];
		if (!fd || !td) {
		    add('error', fd ? from : (td ? to : null), 'A connection points to a missing step');
		    return;
		}
		if (fd.isNote || td.isNote) {
		    add('error', fd.isNote ? from : to, app.utils.t('Notes cannot be connected'));
		    return;
		}
		if (td.inputs == 0) {
		    add('error', to, app.utils.t('This step cannot have incoming connections'));
		    return;
		}
		//connections stay on their level (a loop's own input / output belong to the level around it)
		if (levelOf(from) !== levelOf(to)) {
		    add('error', from, app.utils.t('A connection cannot cross a loop\'s border'));
		    return;
		}
		const fromPort = Number(e.fromPort), toPort = Number(e.toPort);
		if (!Number.isInteger(fromPort) || fromPort < 0 || fromPort >= fd.outputs) {
		    add('error', from, 'A connection leaves from an output this step does not have');
		    return;
		}
		if (!Number.isInteger(toPort) || toPort < 0 || toPort >= td.inputs) {
		    add('error', to, 'A connection arrives at an input this step does not have');
		    return;
		}
		const key = from + '|' + fromPort + '|' + to + '|' + toPort;
		if (seen[key]) {
		    add('error', from, app.utils.t('Duplicate connection'));
		    return;
		}
		seen[key] = true;

		if (from === to)
		    add('warning', from, app.utils.t('This step is connected to itself'));

		(adjacent[from] = adjacent[from] || []).push(to);
		(inputsUsed[to] = inputsUsed[to] || {})[toPort] = true;
		(outputsUsed[from] = outputsUsed[from] || {})[fromPort] = true;
	    });

	    //computed for every level
	    const hasIncoming = {};
	    Object.keys(adjacent).forEach((from) => adjacent[from].forEach((to) => { hasIncoming[to] = true; }));

	    //every step must be reachable from the trigger
	    if (triggers.length === 1) {
		const reached = { [triggers[0]]: true };
		const queue = [ triggers[0] ];
		while (queue.length) {
		    const id = queue.shift();
		    (adjacent[id] || []).forEach((next) => {
			if (!reached[next]) {
			    reached[next] = true;
			    queue.push(next);
			}
		    });
		}
		//flag only where a disconnected chain starts (no incoming connection), not every step after it;
		//steps of a disconnected cycle (all have incoming connections, none starts the chain) are flagged too; top-level steps only (the steps inside a loop are
		//checked from the loop's starting step, below)
		const unreached = Object.keys(def).filter((id) => !def[id].isNote && levelOf(id) === null && !reached[id]);

		const starts = unreached.filter((id) => !hasIncoming[id]);
		const fromStarts = {};
		starts.forEach((id) => { fromStarts[id] = true; });
		const queue2 = starts.slice();
		while (queue2.length) {
		    const id = queue2.shift();
		    (adjacent[id] || []).forEach((next) => {
			if (!fromStarts[next]) {
			    fromStarts[next] = true;
			    queue2.push(next);
			}
		    });
		}
		unreached.forEach((id) => {
		    if (starts.includes(id) || !fromStarts[id])
			add('error', id, app.utils.t('Not connected to the trigger'));
		});
	    }

	    //the inside of each loop is a flow of its own: each pass starts at its one step without an incoming connection, every step inside
	    //must be reachable from it; notes and triggers (an error of their own) are left out
	    Object.keys(def).filter((id) => def[id].isContainer).forEach((loopId) => {
		const inner = Object.keys(def).filter((id) => !def[id].isNote && def[id].type !== 'trigger' && levelOf(id) === loopId);
		if (!inner.length) {
		    add('warning', loopId, app.utils.t('The loop is empty'));
		    return;
		}
		const starts = inner.filter((id) => !hasIncoming[id]);
		if (!starts.length) {
		    add('error', loopId, app.utils.t('The loop has no starting step: every step inside has an incoming connection'));
		    return;
		}
		if (starts.length > 1) {
		    starts.forEach((id) => add('error', id, app.utils.t('Only one step inside a loop may have no incoming connection: each pass starts there')));
		    return;
		}
		const reached = { [starts[0]]: true };
		const queue = [ starts[0] ];
		while (queue.length) {
		    const id = queue.shift();
		    (adjacent[id] || []).forEach((next) => {
			if (!reached[next]) {
			    reached[next] = true;
			    queue.push(next);
			}
		    });
		}
		inner.filter((id) => !reached[id]).forEach((id) => add('error', id, app.utils.t('Not connected to the loop\'s starting step')));
	    });

	    //several outputs (If): every output should lead somewhere; several inputs (Merge): every input should be fed
	    Object.keys(def).forEach((id) => {
		const d = def[id];
		if (d.isNote)
		    return;
		//CLD: 2026-12-26T14:00:00+02:00: keep in sync with Workflow::validateFlow
		if (nodes[id].disabled) {
		    add('warning', id, app.utils.t('Switched off: a run passes over it, on its first output'));
		    return;
		}
		if (d.outputs > 1) {
		    for (let p = 0; p < d.outputs; p++) {
			if (!(outputsUsed[id] || {})[p])
			    add('warning', id, app.utils.t('Output `{:output}` is not connected', { output: (d.outLabels || [])[p] ?? (p + 1) }));
		    }
		}
		if (d.inputs > 1) {
		    const used = Object.keys(inputsUsed[id] || {}).length;
		    if (used < d.inputs)
			add('warning', id, app.utils.t('Only {:used} of {:n} inputs are connected', { used, n: d.inputs }));
		}
	    });

	    return issues;
	}

	//recompute the problems; index them by node for the outlines (an error wins over a warning) and tell the
	//page when the list changed (options.onIssuesChange, e.g. header badges)
	updateIssues() {
	    const issues = this.validateFlow();
	    //the server's errors in the settings of steps not changed since loaded
	    this.workflow.forEach((n) => {
		const s = this.serverStepIssues[n.wfid];
		if (s && !n.disabled && s.config === JSON.stringify(n.config ?? null))
		    issues.unshift(...s.issues);
	    });

	    this.nodeIssues = {};
	    issues.forEach((i) => {
		if (!i.node)
		    return;
		const cur = this.nodeIssues[i.node] || { level: 'warning', messages: [] };
		if (i.level === 'error')
		    cur.level = 'error';
		cur.messages.push(i.message);
		this.nodeIssues[i.node] = cur;
	    });

	    const json = JSON.stringify(issues);
	    if (json !== this.lastIssuesJson) {
		this.lastIssuesJson = json;
		if (typeof this.options.onIssuesChange === 'function')
		    this.options.onIssuesChange(issues);
	    }
	}

	/* ---------------- Rendering ---------------- */
	render(){
	    //live validation of the connections before drawing (outlines + options.onIssuesChange)
	    this.updateIssues();

	    this.worldEl.style.transform = `translate(${this.canvas.pan.x}px, ${this.canvas.pan.y}px) scale(${this.canvas.zoom})`;

	    //remove all nodes
	    this.worldEl.querySelectorAll('.node, .add-btn').forEach(el=>el.remove());

	    // render parents before children so nested nodes visually sit on top of their loop container
	    const ordered = this.workflow.filter(n=>n.isNode).slice().sort((a,b)=>a.getDepth()-b.getDepth());
	    ordered.forEach(node => node.render());

	    // port connect handlers (delegate after nodes drawn)
	    this.worldEl.querySelectorAll('.port').forEach(p=>{
    		p.addEventListener('pointerdown', (e)=>{
    		    e.stopPropagation();
		    if(p.dataset.dir==='out')
			this.startConnect(e, p);
    		});
	    });

	    //render edges
	    let svg = '';
	    this.workflow.filter(edge => edge.isEdge).forEach(edge => {
		svg += edge.render();
	    });

	    //the edges' color of the theme (--wf-edge: the dark mode); arrowhead-passed: of a connection passed in the execution shown (setRun)
	    svg += `<defs><marker id="arrowhead" markerWidth="7" markerHeight="7" refX="5.5" refY="3.5" orient="auto"><path d="M0,0 L7,3.5 L0,7 z" style="fill:var(--wf-edge)"></path></marker><marker id="arrowhead-passed" markerWidth="7" markerHeight="7" refX="5.5" refY="3.5" orient="auto"><path d="M0,0 L7,3.5 L0,7 z" style="fill:var(--wf-run-done)"></path></marker></defs>`;
	    this.svgEl.innerHTML = svg;


	    this.svgEl.querySelectorAll('[data-edge]').forEach(el=>{
    		el.addEventListener('click', (e)=>{
    		    e.stopPropagation();
    		    const id = el.dataset.edge;
    		    if(el.classList.contains('edge-del')){
			if (!this.options.readonly)
        		    this.deleteNode(id);
    		    } else {
        		this.selectedId = id;
        		this.render();
    		    }
    		});
	    });

	    this.renderSelectionBar();

	    //the empty-canvas button (setupPickerButton) while there are no steps
	    const emptyEl = this.wrapEl.querySelector('.wf-empty');
	    if (emptyEl)
		emptyEl.classList.toggle('d-none', this.workflow.some(n => n.isNode));

	    if (typeof this.options.onDataChange === 'function')
		this.options.onDataChange(this.workflow);
	    //CLD: 2026-12-23T01:30:00+02:00: the page is told of the step selected (null: none; a connection is none) when it is another one: the Executions panel marks its log lines
	    const step = this.workflow.some((n) => n.isNode && n.wfid === this.selectedId) && this.selected.size === 1 ? this.selectedId : null;
	    if (step !== this.toldStep) {
		this.toldStep = step;
		if (this.options.onSelect)
		    this.options.onSelect(step);
	    }
	    //undo / redo, autosave
	    this.scheduleCommit();

	}




	//after the outputs of step `node` changed: each connection follows its output's label; a renamed output (no
	//label match, the same position holds a new label) keeps its connections; connections of removed outputs are removed
	remapOutputs(node, before) {
	    //outputs without labels (e.g. HTTP Request back to one output): the connections of the outputs that remain are kept
	    const outs = this.outPortsOf(node);
	    if (!outs.labels) {
		this.workflow = this.workflow.filter((e) => !(e.isEdge && e.fromNode === node.wfid && e.fromPort >= outs.count));
		this.workflow.forEach((e) => { if (e.isEdge && e.fromNode === node.wfid) e.branch = null; });
		return;
	    }
	    const after = outs.labels;
	    const newIndex = (label) => after.indexOf(label);
	    this.workflow = this.workflow.filter((e) => {
		if (!e.isEdge || e.fromNode !== node.wfid)
		    return true;
		const label = before[e.fromPort];
		let to = label === undefined ? -1 : newIndex(label);
		if (to < 0 && e.fromPort < after.length && !before.includes(after[e.fromPort]))
		    to = e.fromPort;
		if (to < 0)
		    return false;
		e.fromPort = to;
		e.branch = after[to];
		return true;
	    });
	}

	/* ---------------- Step editor ---------------- */
	//steps are edited in a dialog:
	//opened by a double click on the step, its toolbar's pencil, or when a step is added. OK applies the values to the step (saved with the workflow),
	//Cancel leaves it unchanged, Delete removes the step. Read-only (a version): the values only, Close
	//CLD: 2026-12-22T22:45:00Z: with changes, Escape and the X ask first and a click outside does not close it (they dropped the changes without a word)
	closeEditor() {
	    if (!this.editor)
		return;
	    const e = this.editor;
	    this.editor = null;
	    e.modal.hide();
	}

	openEditor(id) {
	    const node = this.workflow.find(n => n.wfid === id);
	    if (!node || !node.isNode)
		return;
	    //CLD: 2026-12-13T12:00:00+02:00: a step type the server does not have (addMissingDefs): no settings to show
	    if (this.nodeDefs[node.fqname].missing) {
		app.utils.toast({ type: 'warning', title: app.utils.t('Step'), body: app.utils.t('Step type {:type} is not on this server: its plugin is off or not installed', { type: app.utils.escapeHtml(node.fqname) }), delay: 5000 });
		return;
	    }
	    if (this.editor)
		this.closeEditor();

	    //the step's form is asked now, with the project's current choices (WorkflowController::node_schema).
	    //The dialog opens with the answer, unless another one was asked, the step is gone or the page was left
	    const asked = this.editorAsked = {};
	    document.body.style.cursor = 'progress';
	    $.getJSON(this.options.nodeSchemaUrl, { fqname: node.fqname })
		.done((resp) => {
		    if (this.editorAsked === asked && app.Workflow.current === this && this.workflow.includes(node))
			this.showEditor(node, (resp && resp.configSchema) || []);
		})
		.fail((xhr) => app.utils.toast({ type: 'error', title: app.utils.t('Step'), body: app.utils.t('The settings of this step could not be loaded ({:status})', { status: xhr.status || app.utils.t('no connection') }), delay: 5000 }))
		.always(() => {
		    if (this.editorAsked === asked)
			document.body.style.cursor = '';
		});
	}

	showEditor(node, configSchema) {
	    const id = node.wfid;
	    const def = this.nodeDefs[node.fqname];
	    const readonly = !!this.options.readonly;

	    //the step name is stored in node.title, everything else in node.config
	    //the settings every step places the same way:
	    //  row 1: Step name, the output variable (`variable` written by the step: variableName write; 3 wide), On error (`onError`, 3); the name takes the rest
	    //  row 2: Credential (`credential`, or what the step works on: `resource`, e.g. the data table; 6; without an operation, the step's width for it, the step's first
	    //  settings next to it), Operation (`operation`, 6)
	    //  then the step's own settings, in their order and widths (`newRow`: a field starts a line)
	    //  last row: the step's limits (`limit`: max size, max results, ...; 3 wide each, in their order), then Timeout (`timeout`, a number, 3)
	    const own = configSchema.map((f) => Object.assign({}, f));
	    //CLD: 2026-11-28T12:00:00+02:00: the settings of what an AI step may use (`tools`: util\AgentTools, NodeAppAi) are one Tools picker (app.smartform ToolsField),
	    //where the first of them was
	    const toolFields = own.filter((f) => f.tools);
	    if (toolFields.length) {
		const at = own.indexOf(toolFields[0]);
		own.splice(at, 0, { type: 'tools', label: app.utils.t('Tools'), owns: toolFields, newRow: true,
		    helpText: app.utils.t('What the model may use; Ask: a person approves each call first (Approvals… says who)') });
		toolFields.forEach((f) => own.splice(own.indexOf(f), 1));
	    }
	    const take = (test) => {
		const i = own.findIndex(test);
		return i < 0 ? null : own.splice(i, 1)[0];
	    };
	    const output = take((f) => f.key === 'variable' && f.variableName === 'write');
	    const onError = take((f) => f.key === 'onError');
	    const credential = take((f) => f.key === 'credential' || f.resource);
	    const operation = take((f) => f.key === 'operation');
	    //not a timeout marked advanced: false (the Human task's deadline: stays in its place, next to its unit)
	    const timeout = take((f) => f.key === 'timeout' && f.type === 'number' && f.advanced !== false);
	    //the technical settings in a section "Advanced…" at the end, closed (opened when one of them is not at its default, or is invalid):
	    //the step's `advanced` fields (in their order and widths), then a last row of On error, the limits and Timeout (3 wide each); row 1 is the step name and the output
	    //variable (On error was there)
	    const fields = [];
	    if (!def.isNote)
		fields.push({ type: 'text', key: '__title', label: app.utils.t('Step name'), required: true, width: 12 - (output ? 3 : 0) });
	    if (output)
		fields.push(Object.assign(output, { width: 3 }));
	    if (credential)
		fields.push(Object.assign(credential, { width: operation ? 6 : (credential.width || 6) }));
	    if (operation)
		fields.push(Object.assign(operation, { width: 6 }));
	    own.filter((f) => !f.limit && !f.advanced && !f.section).forEach((f) => fields.push(f));
	    //the fields of a named section (`section`, e.g. the AI steps' Integrations) in a section of that name after the step's own settings, closed
	    //(opened when one of them is not at its default, or is invalid)
	    const sections = {};
	    own.filter((f) => f.section && !f.limit && !f.advanced).forEach((f) => (sections[f.section] = sections[f.section] || []).push(f));
	    Object.keys(sections).forEach((name) => fields.push({ type: 'section', label: name + '…', collapsed: true, openIfChanged: true, fields: sections[name] }));
	    const advanced = own.filter((f) => f.advanced && !f.limit);
	    const last = [ onError, ...own.filter((f) => f.limit), timeout ].filter((f) => f).map((f) => Object.assign(f, { width: 3 }));
	    last.forEach((f, i) => advanced.push(Object.assign(f, { newRow: i === 0 })));
	    //CLD: 2026-12-26T14:00:00+02:00: Retry on failure (the step's `retry`, not its settings)
	    if (def.canRetry)
		advanced.push({ type: 'number', key: '__tries', label: app.utils.t('Tries'), default: 1, min: 1, max: 10, step: 1, width: 3, newRow: true, helpText: app.utils.t('More than 1: tried again when it fails') },
		    { type: 'number', key: '__wait', label: app.utils.t('Seconds between tries'), default: 5, min: 0, max: 3600, step: 1, width: 3, showIf: { key: '__tries', operator: 'gt', value: 1 } },
		    { type: 'paragraph', width: 6, showIf: { key: '__tries', operator: 'gt', value: 1 },
			text: app.utils.t('If a failed try did reach the service, an operation that sends, creates or charges something is done twice.') });
	    if (advanced.length)
		fields.push({ type: 'section', label: app.utils.t('Advanced…'), collapsed: true, openIfChanged: true, fields: advanced });
	    if (readonly)
		//the named sections' fields
		advanced.concat(fields, ...Object.values(sections)).forEach(f => f.editable = false);

	    const el = app.utils.el('div', 'modal fade wf-editor');
	    //two sizes: nearly full screen with a designer (.modal-near-fullscreen: a margin all around; the whole screen on phones,
	    //modal-fullscreen-sm-down: theme local/_modal.scss), else extra-large
	    //CLD: 2026-11-15T16:00:00+02:00: only a designer always shown (Send email, Form, Human task) makes the dialog the designer; one shown for some settings (the email
	    //services' send steps: Content "Designed") stays a field of an extra-large dialog
	    //CLD: 2026-11-22T12:00:00+02:00: and the PDF designer (PDF document)
	    const isDesigner = (f) => [ 'formdesigner', 'emaildesigner', 'pdfdesigner' ].includes(f.type) && !f.showIf && !f.hideIf;
	    //CLD: 2026-12-26T23:00:00+02:00: HTTP Request: a cURL command as its settings (setupCurl)
	    const canCurl = node.fqname === 'app::http' && !!this.options.curlUrl && !readonly;
	    const dialogSize = configSchema.some(isDesigner) ? 'modal-near-fullscreen' : 'modal-xl';
	    el.tabIndex = -1;
	    el.innerHTML = `
		<!-- the email designer (Send Email) -->
		<div class="modal-dialog ${dialogSize} modal-fullscreen-sm-down modal-dialog-scrollable">
		    <div class="modal-content">
			<div class="modal-header">
			    <span class="badge d-inline-flex align-items-center gap-1 me-2" data-wf-type="${def.type}" data-wf-step="${def.type}::${def.name}" style="background:var(--type-color)"><i class="bi ${def.icon}"></i>${app.utils.escapeHtml(def.label)}</span>
			    <h5 class="modal-title text-truncate">${app.utils.escapeHtml(def.isNote ? app.utils.t('Note') : (node.title || def.label))}</h5>
			    ${canCurl ? `<button type="button" class="btn btn-sm btn-light border ms-auto flex-shrink-0 btn-curl"><i class="bi bi-terminal me-1"></i>${app.utils.t('Import cURL')}</button>` : ''}
			    <button type="button" class="btn-close${canCurl ? ' ms-2' : ''}" data-bs-dismiss="modal" aria-label="${app.utils.t('Close')}"></button>
			</div>
			<div class="modal-body">${canCurl ? `
			    <div class="wf-curl border rounded p-2 mb-3 d-none">
				<label class="form-label" for="wf-curl-text">${app.utils.t('cURL command')}</label>
				<textarea class="form-control font-monospace small" id="wf-curl-text" rows="5" spellcheck="false" placeholder="curl -H 'Accept: application/json' https://api.example.com/items"></textarea>
				<div class="form-text">${app.utils.t('It replaces the method, the address, the parameters, the headers and the body. Nothing is sent now')}</div>
				<div class="text-danger small mt-1 wf-curl-error"></div>
				<div class="mt-2"><button type="button" class="btn btn-sm btn-primary btn-curl-import">${app.utils.t('Import')}</button>
				    <button type="button" class="btn btn-sm btn-secondary btn-curl-close">${app.utils.t('Cancel')}</button></div>
			    </div>
			    <div class="alert alert-info py-2 small wf-curl-notes d-none"></div>` : ''}
			    <div class="wf-editor-form"></div></div>
			<div class="modal-footer">
			    ${readonly ? `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">${app.utils.t('Close')}</button>` : `
			    <button type="button" class="btn btn-outline-danger me-auto btn-editor-delete"><i class="bi bi-trash me-1"></i>${def.isNote ? app.utils.t('Delete note') : app.utils.t('Delete step')}</button>
			    <button type="button" class="btn btn-secondary btn-editor-cancel">${app.utils.t('Cancel')}</button>
			    <button type="button" class="btn btn-primary btn-editor-ok"><i class="bi bi-check me-1"></i>${app.utils.t('OK')}</button>`}
			</div>
		    </div>
		</div>`;
	    document.body.appendChild(el);

	    //expression fields get live help: checked / completed by the server with the variables available at this step (the current, unsaved steps are sent)
	    const expression = (this.options.exprUrl && !readonly) ? { url: this.options.exprUrl, params: () => ({ node: node.wfid, nodes: JSON.stringify(this.workflow) }) } : null;
	    const form = new app.smartform(el.querySelector('.wf-editor-form'), { fields: fields, expression: expression });
	    const formEl = form.render();
	    form.setData(Object.assign({}, node.config || {}, def.isNote ? {} : { __title: node.title }, node.retry ? { __tries: node.retry.tries, __wait: node.retry.wait } : {}));

	    //a step with a form or an email (Form trigger, Human task, Send Email; user's choice): the dialog is the form / email designer; the step's other settings (name, ...)
	    //are in the designer's right panel, shown when no field of the form is selected (the same inputs: data and checks); stacked there (the panel is narrow)
	    const designerField = form.fields.find((f) => isDesigner(f.schema) && f.designer);
	    let stepPanel = null;
	    if (designerField) {
		const root = el.querySelector('.wf-editor-form form');
		let top = designerField.el;
		while (top && top.parentElement !== root)
		    top = top.parentElement;
		stepPanel = app.utils.el('div', 'fd-step-settings');
		[ ...root.children ].forEach((c) => { if (c !== top) stepPanel.appendChild(c); });
		stepPanel.querySelectorAll('[class*="col-md-"]').forEach((c) => { c.className = c.className.replace(/\bcol-md-\d+\b/g, 'col-md-12'); });
		if (designerField.labelEl)
		    designerField.labelEl.classList.add('d-none');
		//the designer fills the dialog's body (which does not scroll): its columns scroll on their own; the chain from the body down to the
		//designer stretches (flex column, min-height 0)
		const body = el.querySelector('.modal-body');
		body.style.cssText += 'display:flex; flex-direction:column; overflow:hidden';
		//CLD: 2026-11-28T17:45:00+02:00: margin-bottom 0 as important (the field's wrapper has Bootstrap's mb-3, !important); the body has no padding: the
		//designer (no border here) runs edge to edge, the field's problem / help text padded as the body was
		body.style.padding = '0';
		[ el.querySelector('.wf-editor-form'), root, top, designerField.designer.container ].forEach((n) => {
		    n.style.cssText += 'display:flex; flex-direction:column; flex:1 1 auto; min-height:0';
		    n.style.setProperty('margin-bottom', '0', 'important');
		});
		designerField.el.querySelectorAll(':scope > .invalid-feedback, :scope > .form-text').forEach((n) => n.classList.add('px-2'));
		designerField.designer.o.fill = true;
		//the PDF designer's preview (WorkflowController::pdf_preview)
		designerField.designer.o.previewUrl = this.options.pdfPreviewUrl || null;
		designerField.designer.setStepPanel(stepPanel);
	    }

	    const modal = bootstrap.Modal.getOrCreateInstance(el);
	    this.editor = { nodeId: id, form: form, modal: modal };
	    el.addEventListener('hidden.bs.modal', () => {
		if (this.editor && this.editor.modal === modal)
		    this.editor = null;
		modal.dispose();
		el.remove();
	    });
	    el.addEventListener('shown.bs.modal', () => {
		const first = el.querySelector('.wf-editor-form input:not([type=hidden]), .wf-editor-form textarea');
		if (first && !readonly)
		    first.focus();
	    });
	    modal.show();

	    if (readonly)
		return;

	    //the values before the person's first click, key or text in the dialog (editor.before): what the designers and lists fill in by themselves while it opens is not a change
	    let outside = false;
	    [ 'pointerdown', 'keydown', 'beforeinput' ].forEach((type) => el.addEventListener(type, (e) => {
		outside = type === 'pointerdown' && e.target === el;
		if (this.editor && this.editor.modal === modal && !this.editor.before)
		    this.editor.before = JSON.stringify(form.getData());
	    }, true));
	    //closeEditor (OK, Cancel, Delete, ...) has cleared this.editor: it closes without asking
	    el.addEventListener('hide.bs.modal', (e) => {
		if (e.target !== el || !this.editor || this.editor.modal !== modal || !this.editor.before || JSON.stringify(form.getData()) === this.editor.before)
		    return;
		if (outside) {
		    e.preventDefault();
		    //Bootstrap's own sign that the dialog stays
		    el.classList.add('modal-static');
		    setTimeout(() => el.classList.remove('modal-static'), 300);
		} else if (!window.confirm(app.utils.t('Discard the changes to this step?')))
		    e.preventDefault();
	    });

	    if (canCurl)
		this.setupCurl(el, form);

	    const save = () => {
		if (!form.validate()) {
		    //a problem in the step's settings while a field of the form is selected: show them
		    if (stepPanel && !stepPanel.isConnected && stepPanel.querySelector('.is-invalid'))
			designerField.designer.select(null);
		    return;
		}

		const data = form.getData();
		if (!def.isNote)
		    node.title = data.__title;
		delete data.__title;
		node.setOptions({ disabled: node.disabled, pinned: node.pinned, retry: data.__tries > 1 ? { tries: Math.round(data.__tries), wait: Math.round(data.__wait ?? 5) } : null });
		delete data.__tries;
		delete data.__wait;
		//outputs that follow the config (Switch cases): connections stay with their output
		const before = this.outPortsOf(node).labels || [];
		node.config = data;
		if (def.outPorts)
		    this.remapOutputs(node, before);

		this.closeEditor();
		this.render();
	    };

	    //Enter in a text input must not submit the page
	    formEl.addEventListener('submit', (e) => {
		e.preventDefault();
		save();
	    });
	    el.querySelector('.btn-editor-ok').addEventListener('click', save);
	    el.querySelector('.btn-editor-cancel').addEventListener('click', () => this.closeEditor());
	    el.querySelector('.btn-editor-delete').addEventListener('click', () => {
		this.closeEditor();
		this.deleteNode(node.wfid);
	    });
	}


	//CLD: 2026-12-26T23:00:00+02:00: Import cURL in the HTTP Request dialog `el`: the button opens a box for the command; one pasted into the URL field is imported at once
	//(WorkflowController::curl)
	setupCurl(el, form) {
	    const box = el.querySelector('.wf-curl'), text = box.querySelector('textarea'), error = box.querySelector('.wf-curl-error'), notes = el.querySelector('.wf-curl-notes');
	    const button = box.querySelector('.btn-curl-import');
	    const show = (on) => {
		box.classList.toggle('d-none', !on);
		error.textContent = '';
		if (on)
		    text.focus();
	    };
	    const run = () => {
		button.disabled = true;
		error.textContent = '';
		app.utils.post(this.options.curlUrl, { command: text.value })
		    .then((resp) => {
			if (!el.isConnected)
			    return;
			form.setData(Object.assign({}, form.getData(), resp.config));
			text.value = '';
			show(false);
			notes.classList.toggle('d-none', !resp.notes.length);
			notes.innerHTML = resp.notes.map((n) => `<div>${app.utils.escapeHtml(n)}</div>`).join('');
		    })
		    .catch((err) => {
			box.classList.remove('d-none');
			error.textContent = err.data?.error || app.utils.t('The command could not be read');
		    })
		    .finally(() => { button.disabled = false; });
	    };
	    el.querySelector('.btn-curl').addEventListener('click', () => show(box.classList.contains('d-none')));
	    box.querySelector('.btn-curl-close').addEventListener('click', () => show(false));
	    button.addEventListener('click', run);
	    const url = form.fields.find((f) => f.key === 'url');
	    el.addEventListener('paste', (e) => {
		const pasted = e.clipboardData.getData('text/plain');
		if (!url || !url.el.contains(e.target) || !/^\s*(\$\s+)?curl(\.exe)?\s/i.test(pasted))
		    return;
		e.preventDefault();
		e.stopPropagation();
		text.value = pasted;
		run();
	    }, true);
	}

	/* ---------------- Node Picker ---------------- */
	//grouped by the steps' category (WfNode::CATEGORIES, in their order); the items carry what the search box matches (name, label, type,
	//fqname), groups / items get classes for filtering; the advanced steps (audience) get the picker-advanced class and an "advanced" badge: showPicker lists them or not.
	//No trigger offered when the workflow has one; insideLoop: the step goes inside a loop, so no loop is offered (a loop cannot be inside another loop)
	buildPickerContent(picker, insideLoop) {
	    const nodeDefs = this.nodeDefs;
	    const main_ul = $('<ul>', { class: "list-unstyled p-0 m-0" });

	    var hasTriggerNode = false;
	    this.workflow.forEach((n) => {
		if (n.isNode && n.fqname.includes('trigger'))
		    hasTriggerNode = true;
	    });

	    //without the steps the account's tier does not have (`unavailable`: views/workflow/index.php)
	    const allNodeTypes = Object.keys(nodeDefs).filter((fqname) => !nodeDefs[fqname].unavailable && !(insideLoop && nodeDefs[fqname].isContainer)
		&& !(hasTriggerNode && nodeDefs[fqname].type === 'trigger'));

	    const groups = {};
	    allNodeTypes.forEach((fqname) => {
		const def = nodeDefs[fqname];
		const key = def.category || def.type;
		if (!groups[key])
		    groups[key] = { label: def.categoryLabel || (def.type[0].toUpperCase() + def.type.slice(1)), order: def.categoryOrder ?? 99, items: [] };
		groups[key].items.push(fqname);
	    });

	    Object.keys(groups).sort((a, b) => groups[a].order - groups[b].order).forEach((key) => {
		const li = $('<li>', { class: 'mb-1 picker-group' });
		const btn = $('<button>', {
		    type: 'button',
		    class: "btn btn-toggle d-inline-flex align-items-center border-0 text-muted",
		    "data-bs-toggle": "collapse",
		    "data-bs-target": "#picker-" + key + "-collapse",
		    "aria-expanded": true,
		    "text": groups[key].label,
		}).appendTo(li);

		const collapse = $('<div>', { class: 'collapse show', id: "picker-" + key + "-collapse", }).appendTo(li);
		const collapse_ul = $('<ul>', { class: "btn-toggle-nav list-group list-group-flush" }).appendTo(collapse);
		groups[key].items.forEach((fqname) => {
		    const def = nodeDefs[fqname];
		    const advanced = def.audience === 'advanced';
		    //CLD: 2026-12-20T20:00:00+02:00: the English name too (labelEn: the label translated, WfNode::designerDefs)
		    const search = [ def.name, def.label, def.labelEn || '', def.type, def.categoryLabel || '', advanced ? 'advanced' : '', fqname ].join(' ').toLowerCase();
		    //the step's label; the name when it has no label
		    const item = $('<li>', { class: 'list-group-item list-group-item-action picker-item d-flex align-items-center gap-2' + (advanced ? ' picker-advanced' : ''), 'data-fqname': fqname, 'data-search': search, draggable: true })
			.html(`<span class="d-inline-flex align-items-center justify-content-center rounded-2 text-white" data-wf-type="${def.type}" data-wf-step="${def.type}::${def.name}" style="width:20px;height:20px;background:var(--type-color);font-size:11px;"><i class="bi ${def.icon}"></i></span>`)
			.append(document.createTextNode(def.label || def.name))
			.appendTo(collapse_ul);
		    if (advanced)
			item.append($('<span>', { class: 'badge text-bg-light border fw-normal ms-auto me-1', text: 'advanced' }));
		});
		li.appendTo(main_ul);
	    });
	    main_ul.appendTo($(picker).find('.nodes-container'));
	}

	//one way to open / close every picker. Typing filters the steps (groups without matches hidden), arrows move the highlight, Enter
	//adds the highlighted (or first) step, Escape closes. Clicks inside the picker keep it open (they closed it, e.g. clicking the search box); any click
	//outside closes it (capture phase: also clicks the canvas stops). Was: no search, a document listener per opening
	closePicker() {
	    $('.active-picker').remove();
	    if (this.pickerOutside) {
		document.removeEventListener('click', this.pickerOutside, true);
		this.pickerOutside = null;
	    }
	}

	//picker: buildPicker() result, already positioned; onPick(fqname) adds the step
	//insideLoop (buildPickerContent)
	showPicker(picker, onPick, insideLoop) {
	    this.buildPickerContent(picker, insideLoop);

	    const search = picker.find('.picker-search');
	    const visible = () => picker.find('.picker-item').not('.d-none');
	    const highlight = (el) => {
		picker.find('.picker-item.active').removeClass('active');
		if (el && el.length) {
		    el.addClass('active');
		    el[0].scrollIntoView({ block: 'nearest' });
		}
	    };
	    const pick = (fqname) => {
		if (!this.nodeDefs[fqname])
		    return;
		this.closePicker();
		onPick(fqname);
	    };

	    //currentTarget: the item, also when its icon is clicked (e.target was the icon: no fqname)
	    picker.on('click', '.picker-item', (e) => {
		e.preventDefault();
		pick(e.currentTarget.dataset.fqname);
	    });

	    //the advanced steps listed when the "Advanced" switch is on (User hide_advanced_steps, options.showAdvancedSteps); a search finds every step
	    const filter = () => {
		const q = search.val().trim().toLowerCase();
		const showAdvanced = !!this.options.showAdvancedSteps;
		picker.find('.picker-item').each(function() {
		    this.classList.toggle('d-none', q !== '' ? !this.dataset.search.includes(q) : (!showAdvanced && this.classList.contains('picker-advanced')));
		});
		picker.find('.picker-group').each(function() {
		    this.classList.toggle('d-none', $(this).find('.picker-item').not('.d-none').length == 0);
		    //collapsed groups open while searching
		    if (q !== '')
			$(this).find('.collapse').addClass('show');
		});
		picker.find('.picker-empty').toggleClass('d-none', visible().length > 0);
		highlight(q !== '' ? visible().first() : null);
	    };
	    search.on('input', filter);

	    const advancedSwitch = picker.find('.picker-advanced-switch');
	    advancedSwitch.prop('checked', !!this.options.showAdvancedSteps);
	    advancedSwitch.on('change', () => {
		this.options.showAdvancedSteps = advancedSwitch.prop('checked');
		filter();
		fitPicker(picker);
		search.trigger('focus');
		//kept for the user by /site/prefs (User prefs hide_advanced_steps)
		app.utils.post('/site/prefs', { hide_advanced_steps: this.options.showAdvancedSteps ? 0 : 1 })
		    .catch((err) => console.warn('app.Workflow: the steps view was not saved', err.status));
	    });
	    filter();

	    search.on('keydown', (e) => {
		const list = visible();
		const index = list.index(list.filter('.active'));
		if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
		    e.preventDefault();
		    highlight(list.eq(e.key === 'ArrowDown' ? Math.min(index + 1, list.length - 1) : Math.max(index - 1, 0)));
		} else if (e.key === 'Enter') {
		    e.preventDefault();
		    const el = index >= 0 ? list.eq(index) : list.first();
		    if (el.length)
			pick(el[0].dataset.fqname);
		} else if (e.key === 'Escape') {
		    e.preventDefault();
		    this.closePicker();
		}
	    });

	    $('body').append(picker);
	    //kept inside the window, measured as it is; again when a group opens / closes
	    fitPicker(picker);
	    picker.on('shown.bs.collapse hidden.bs.collapse', () => fitPicker(picker));
	    search.trigger('focus');

	    //registered after the click that opened the picker
	    setTimeout(() => {
		this.pickerOutside = (e) => {
		    if (!picker[0].contains(e.target))
			this.closePicker();
		};
		document.addEventListener('click', this.pickerOutside, true);
	    }, 0);
	}

	/* ---------------- Node picker popover ---------------- */
	openPicker(anchorEl, sourceNode, sourcePortIndex){
	    //closePicker / showPicker (search, keyboard, closing)
	    this.closePicker();

	    const rect = anchorEl.getBoundingClientRect();
	    const vw = window.innerWidth, vh = window.innerHeight;
	    const pickerW = 180;
	    const pickerH = 210;

	    let left = rect.right + 8;
	    let top = rect.top - 6;
	    if(left + pickerW > vw - 10)
		left = rect.left - pickerW - 8;
	    if(top + pickerH > vh - 10)
		top = vh - pickerH - 10;
	    if(top < 10)
		top = 10;

	    const picker = buildPicker();
	    picker.css({ left: left + 'px', top: top + 'px' });

	    this.showPicker(picker, (fqname) => {
		const def = this.nodeDefs[fqname];
		const geo = new Geometry(
		    //CLD: 2026-11-11T14:00:00+02:00: 80px right of the source and centred on its middle (for a 120px step: x + 200, the same y as before), so a step added from
		    //a loop's output lands after the loop, level with its output, not on it
		    sourceNode.geometry.x + sourceNode.geometry.w + 80,
		    sourceNode.geometry.y + (sourceNode.geometry.h - def.minHeight)/2 + (sourcePortIndex - (this.outPortsOf(sourceNode).count - 1)/2)*70
		);
		const n = new WfNode(this, null, fqname, geo, def.label);
		//in the same loop as the step it follows (a trigger never goes in a loop)
		if (def.type !== 'trigger' && sourceNode.parentId) {
		    n.parentId = sourceNode.parentId;
		    this.growContainers(n);
		}
		this.workflow.push(n)
		//starting config from the server (e.g. webhook token)
		this.initNodeConfig(n);

		if (def.inputs) {
		    const edge = new WfEdge(this, null, sourceNode.wfid, sourcePortIndex, n.wfid, 0);
		    const srcLabels = this.outPortsOf(sourceNode).labels;
		    if(srcLabels)
			edge.branch = srcLabels[sourcePortIndex];
    		    this.workflow.push(edge);
    		}
    		this.selectedId = n.wfid;
    		this.render();
    		//a new step opens its editor
    		this.openEditor(n.wfid);
    	    //from a step inside a loop: no loop offered
    	    }, !!sourceNode.parentId);
	}



	/* ---------------- Palette (click & drag to add) ---------------- */
	//a new step at world position (x, y) (top-left corner), selected
	addNodeAt(fqname, x, y) {
	    const def = this.nodeDefs[fqname];
	    const n = new WfNode(this, null, fqname, new Geometry(x, y), def.label);
	    //placed on a loop: inside it (findContainerFor: not for triggers)
	    n.parentId = this.findContainerFor(n, new Set());
	    if (n.parentId)
		this.growContainers(n);
	    this.workflow.push(n)
	    //starting config from the server (e.g. webhook token)
	    this.initNodeConfig(n);

	    this.selectedId = n.wfid;
	    this.render();
	    //a new step opens its editor
	    this.openEditor(n.wfid);
	}

	//the palette below anchorEl (the + button, the empty-canvas button): a click adds the step at the middle of the canvas, or drag it
	//onto the canvas (was inside the + button's click handler, which added another canvas drop handler at each opening: one drop added several steps)
	openPalette(anchorEl) {
	    this.closePicker();

	    const picker = buildPicker();
	    const rect = anchorEl.getBoundingClientRect();
	    picker.css({ left: rect.left + 'px', top: (rect.bottom + 5) + 'px' });

	    this.showPicker(picker, (fqname) => {
		const def = this.nodeDefs[fqname];
		const r = this.wrapEl.getBoundingClientRect();
		const w = this.toWorld(r.left + r.width/2, r.top + r.height/2);
		this.addNodeAt(fqname, w.x - def.defaultWidth/2, w.y - def.defaultHeight/2);
	    });

	    //drag handler
	    picker.on('dragstart', '.picker-item', (e) => {
		const fqname = e.currentTarget.dataset.fqname;
		const def = this.nodeDefs[fqname];

		e.originalEvent.dataTransfer.setData('text/plain', fqname);
		e.originalEvent.dataTransfer.effectAllowed = 'copy';
		const preview = buildDragPreview(def);
		$('body').append(preview);
		//the preview is held at its middle (def.w / def.h do not exist: NaN)
		e.originalEvent.dataTransfer.setDragImage(preview.get(0), def.defaultWidth/2, def.defaultHeight/2);
		setTimeout(() => preview.remove(), 0);
	    });
	}

	setupPickerButton() {
	    if (this.options.readonly)
		return;

	    const btnPalette = $(`
		<button type="button" class="btn btn-sm btn-success btn-palette position-absolute top-0 start-0 mt-4 ms-4" style="z-index: 20" title="${app.utils.t('Add a step')}">
		    <i class="bi bi-plus-lg"></i>
		</button>
	    `);
	    btnPalette.on('click', (e) => {
		e.stopPropagation();
		this.openPalette(e.currentTarget);
	    });
	    btnPalette.appendTo(this.wrapEl);

	    //steps dragged from the palette: one handler, set once (listen())
	    this.listen(this.wrapEl, 'dragover', e=>e.preventDefault());
	    this.listen(this.wrapEl, 'drop', e => {
		e.preventDefault();
		const fqname = e.dataTransfer.getData('text/plain');
		const def = this.nodeDefs[fqname];
		if(!fqname || !def)
		    return;
		this.closePicker();
		const w = this.toWorld(e.clientX, e.clientY);
		this.addNodeAt(fqname, w.x, w.y);
	    });

	    //empty canvas: a button in the middle opens the palette (shown by render() while there are no steps)
	    const empty = $(`
		<div class="wf-empty position-absolute top-50 start-50 translate-middle text-center d-none" style="z-index: 15">
		    <button type="button" class="btn btn-outline-success btn-lg rounded-circle mb-2" style="width: 64px; height: 64px">
			<i class="bi bi-plus-lg"></i>
		    </button>
		    <div class="text-muted small">${app.utils.t('Add the first step: a trigger starts the workflow')}</div>
		</div>
	    `);
	    empty.find('button').on('click', (e) => {
		e.stopPropagation();
		this.openPalette(e.currentTarget);
	    });
	    empty.on('pointerdown', (e) => e.stopPropagation());
	    empty.appendTo(this.wrapEl);
	}


	/* ---------------- Inspector and debug resize ---------------- */
	setupInspectorResize() {
	    const minWidth = 320; //in px, 20rem
	    const maxWidth = 640; //in px, 40rem
	    let lastWidth = minWidth;

	    let el = $('.inspector');
	    if (!el.length)
		return;

	    const handle = el.find('.inspector-resize-handle');
	    if (!handle.length)
		return;

	    //the width set by the handle is kept in localStorage (this browser), and used again when a designer opens; lastWidth starts
	    //at the panel's own width (a click on the handle without a drag stores that, not minWidth)
	    const WIDTH_KEY = 'qflows.wf.inspector.width';
	    lastWidth = Math.max(minWidth, Math.min(maxWidth, Math.round(el.outerWidth()) || minWidth));
	    try {
		const stored = parseInt(localStorage.getItem(WIDTH_KEY), 10);
		if (Number.isFinite(stored)) {
		    lastWidth = Math.max(minWidth, Math.min(maxWidth, stored));
		    el.css({ width: lastWidth + 'px', minWidth: lastWidth + 'px' });
		}
	    } catch (e) {}

	    //namespaced, removed by destroy()
	    this.unlisten.push(() => handle.off('.wfdesigner'));
	    //pointer events (mouse, touch and pen), as setupPanelResize: the pointer is captured by the handle,
	    //pointercancel ends the drag like pointerup; touch-action none on the handle (theme local/_workflow.scss)
	    handle.on('pointerdown.wfdesigner', (e) => {
		//main button only (a touch or a pen contact is button 0 too)
		if (e.button !== 0)
		    return;
		e.preventDefault();
		const pointerId = e.originalEvent.pointerId;
		try {
		    handle[0].setPointerCapture(pointerId);
		} catch (err) {}

		//from the panel's width (it may have been hidden when the designer opened: the Assistant's panel; a click without a drag stores that)
		lastWidth = Math.max(minWidth, Math.min(maxWidth, Math.round(el.outerWidth()) || minWidth));
		handle.addClass('dragging');
		el.removeClass('collapsed');
		$('body').css({ userSelect: 'none', cursor: 'col-resize' });

		handle
		    .on('pointermove.iresize', (e) => {
			if (e.originalEvent.pointerId !== pointerId)
			    return;
			lastWidth = Math.max(minWidth, Math.min(maxWidth, window.innerWidth - e.originalEvent.clientX));
			el.css({ width: lastWidth + 'px', minWidth: lastWidth + 'px' });
		    })
		    .on('pointerup.iresize pointercancel.iresize', (e) => {
			if (e.originalEvent.pointerId !== pointerId)
			    return;
    			handle.removeClass('dragging');
			$('body').css({ userSelect: '', cursor: '' });
			handle.off('.iresize');
			try {
			    handle[0].releasePointerCapture(pointerId);
			} catch (err) {}
			//kept for the next designers
			try {
			    localStorage.setItem(WIDTH_KEY, String(lastWidth));
			} catch (e) {}
		    });
	    });
	}

	//each bottom panel (debug, executions) resizes on its own
	setupDebugResize() {
	    $('.debug-panel').each((i, el) => {
		this.setupPanelResize($(el));
	    });
	}

	setupPanelResize(el) {
	    const minHeight = 40; //px
	    const maxHeight = 520; //px

	    let lastHeight = minHeight;

	    const handle = el.find('.debug-resize-handle');
	    if (!handle.length)
		return;

	    //the height set by the handle is kept in localStorage (this browser), one per panel, and used again when a designer opens (opening a panel
	    //lower than 120px still makes it 300px: debug.open / exec.open in views/workflow/index.php)
	    const HEIGHT_KEY = el.hasClass('exec-panel') ? 'qflows.wf.exec.height' : el.hasClass('wf-debug-panel') ? 'qflows.wf.debug.height' : null;
	    if (HEIGHT_KEY) {
		try {
		    const stored = parseInt(localStorage.getItem(HEIGHT_KEY), 10);
		    if (Number.isFinite(stored)) {
			lastHeight = Math.max(minHeight, Math.min(maxHeight, stored));
			el.css('height', lastHeight + 'px');
		    }
		} catch (e) {}
	    }

	    // Resize (debug panel height) — drag the handle up/down; height is
	    // measured from the bottom of the viewport up to the cursor.

	    //namespaced, removed by destroy()
	    this.unlisten.push(() => handle.off('.wfdesigner'));
	    //pointer events (mouse, touch and pen). The pointer is captured by the
	    //handle, so its moves come to the handle even outside it; pointercancel (e.g. the browser takes the gesture) ends the drag like pointerup.
	    //The handle has touch-action none (theme local/_debug.scss), so a touch drag does not scroll the page
	    handle.on('pointerdown.wfdesigner', (e) => {
		//main button only (a touch or a pen contact is button 0 too)
		if (e.button !== 0)
		    return;
		e.preventDefault();
		const pointerId = e.originalEvent.pointerId;
		try {
		    handle[0].setPointerCapture(pointerId);
		} catch (err) {}

		//from the panel's own height (a click without a drag stores that, not minHeight)
		lastHeight = Math.max(minHeight, Math.min(maxHeight, Math.round(el.outerHeight()) || minHeight));
		handle.addClass('dragging');
		$('body').css({ 'user-select': 'none', 'cursor': 'row-resize' });

		handle
		    .on('pointermove.debug', (e) => {
			if (e.originalEvent.pointerId !== pointerId)
			    return;
			lastHeight = Math.max(minHeight, Math.min(maxHeight, window.innerHeight - e.originalEvent.clientY));
			el.css('height', lastHeight + 'px');
		    })
		    .on('pointerup.debug pointercancel.debug', (e) => {
			if (e.originalEvent.pointerId !== pointerId)
			    return;
    			handle.removeClass('dragging');
			$('body').css({ 'user-select': '', 'cursor': '' });
			handle.off('.debug');
			try {
			    handle[0].releasePointerCapture(pointerId);
			} catch (err) {}
			//kept for the next designers
			if (HEIGHT_KEY) {
			    try {
				localStorage.setItem(HEIGHT_KEY, String(lastHeight));
			    } catch (e) {}
			}
		    });
	    });
	}


	//load nodes
	loadNodes(nodes) {
	    this.addMissingDefs(nodes);
	    nodes.forEach((n) => {
		var node;
		if (n.title) {
		    node = new WfNode(this, n.wfid, n.fqname, n.geometry, n.title, n.config);
		    node.parentId = n.parentId || null;
		    node.setOptions(n);
		} else {
		    node = new WfEdge(this, n.wfid, n.fromNode, n.fromPort, n.toNode, n.toPort, n.branch);
		}
		this.workflow.push(node);
	    });
	}

	//CLD: 2026-12-13T12:00:00+02:00: a stand-in definition for each step type of `nodes` the server does not have (its plugin is off or not installed), so the
	//step is drawn, with its connections: its type as its label, an input unless it is a trigger, as many outputs as its connections use; never offered
	//(unavailable), its dialog not opened (openEditor). The server's checks name it (Workflow::validateFlow)
	addMissingDefs(nodes) {
	    nodes.forEach((n) => {
		if (!n.title || !n.fqname || this.nodeDefs[n.fqname])
		    return;
		const used = nodes.filter((e) => !e.title && e.fromNode === n.wfid).map((e) => (e.fromPort || 0) + 1);
		const [ type, name ] = String(n.fqname).split('::');
		this.nodeDefs[n.fqname] = { objectName: null, type: type, name: name || '', label: n.fqname, icon: 'bi-question-octagon', inputs: type === 'trigger' ? 0 : 1,
		    outputs: Math.max(1, ...used), defaultWidth: 120, defaultHeight: 120, minWidth: 120, minHeight: 120, outLabels: null, outPorts: null, isContainer: false,
		    isNote: false, audience: 'advanced', category: 'data', unavailable: true, missing: true };
	    });
	}
    }

    return Workflow;
})();
