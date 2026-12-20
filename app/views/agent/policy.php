<?php
/*
    the account's AI policy (AgentController::policy; Settings, AI policy), in tabs ($tab, $tabs), a form each that saves only its own fields:
	integrations (the owners): the families the agents may use (models\agent\AgentPolicy: $policy; switches allowed_families[]), All on / All off
	limits (the owners): the tools that change something, the monthly budget and the month's spending ($spent, models\agent\AgentUsage)
	mcp (who may change the account, Account::update): the projects whose MCP server is on (switches mcp_projects[]: Account::mcpEnabled);
	    $account, $projects (id => Project), $owners (id => User): the owners of the personal projects
*/
$this->pageTitle = 'AI policy';

$labels = [ 'integrations' => 'Integrations', 'limits' => 'Limits', 'mcp' => 'MCP server' ];
$items = [];
foreach($tabs as $t)
    $items[$t] = [ 'label' => $labels[$t], 'href' => \V::app()->createUrl('/agent/policy', [ '__tab' => $t ]) ];

$families = '';
foreach($tab === 'integrations' ? \util\agent\Tools::families() : [] as $key => $fam) {
    if (!\util\agent\Tools::operations($key))
	continue;
    $families .= \util\VString::insert('<div class="col-md-4 col-xl-3"><div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" role="switch" name="allowed_families[]" value="{:key}" id="fam-{:key}"{:checked}>'
	. '<label class="form-check-label small" for="fam-{:key}">{:label}</label></div></div>', [
	'key' => \V::app()->html->escape($key),
	'label' => \V::app()->html->escape($fam['label']),
	'checked' => $policy->familyAllowed($key) ? ' checked' : '',
    ]);
}
$rows = '';
if ($tab === 'mcp') {
    $on = array_map('strval', (array)($account->mcp_projects ?? []));
    foreach($projects as $id => $p) {
	//a personal project: its owner's name, as every user's is named "Personal"
	$who = $p->personal ? (isset($owners[(string)$p->owner]) ? trim((string)$owners[(string)$p->owner]) : 'a removed user') : '';
	$rows .= \util\VString::insert('<tr><td class="align-middle">{:name}{:owner}</td><td class="text-end"><div class="form-check form-switch d-inline-block mb-0">'
	    . '<input class="form-check-input" type="checkbox" role="switch" name="mcp_projects[]" value="{:id}" id="mcp-{:id}" aria-label="MCP server of {:label}"{:checked}></div></td></tr>', [
	    'name' => \V::app()->html->escape((string)$p->name),
	    'owner' => $p->personal ? \util\VString::insert(' <span class="text-muted">({:who})</span>', [ 'who' => \V::app()->html->escape($who) ]) : '',
	    'label' => \V::app()->html->escape((string)$p->name . ($p->personal ? ' (' . $who . ')' : '')),
	    'id' => \V::app()->html->escape($id),
	    'checked' => in_array($id, $on, true) ? ' checked' : '',
	]);
    }
}
//limits: the chosen tools only for "Only those chosen"; integrations: All on / All off ([data-families]: true / false)
\V::app()->cs->addPageScript("
+function() {
    const mode = document.querySelector('[name=\"write_mode\"]');
    const chosen = document.getElementById('ai-chosen-writes');
    if (mode && chosen) {
	const sync = () => { chosen.classList.toggle('d-none', mode.value !== 'chosen'); };
	mode.addEventListener('change', sync);
	sync();
    }
    document.querySelectorAll('[data-families]').forEach(btn => btn.addEventListener('click', () => {
	document.querySelectorAll('[name=\"allowed_families[]\"]').forEach(box => { box.checked = btn.dataset.families === 'on'; });
    }));
}();
");
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => 'Home', 'href' => '/site/index' ],
	[ 'label' => 'AI policy' ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <h5 class="mb-0"><i class="bi bi-shield-check"></i> AI policy</h5>
    <?= (new \sys\html\Nav([ 'items' => $items, 'active' => $tab ]))->render() ?>
    <?= \V::app()->form->create($policy ?? $account, [ 'action' => \V::app()->createUrl('/agent/policy', [ '__tab' => $tab ]) ]) ?>
	<?php if ($tab === 'integrations'): ?>
	<div class="pt-4">
	    <div class="d-flex align-items-center gap-2 mb-2">
		<h6 class="mb-0 flex-fill">Integrations agents may use</h6>
		<button type="button" class="btn btn-sm btn-outline-secondary" data-families="on">All on</button>
		<button type="button" class="btn btn-sm btn-outline-secondary" data-families="off">All off</button>
	    </div>
	    <div class="row"><?= $families ?></div>
	    <div class="form-text">The AI steps' agents only. A step that names one that is off is refused when saved, and does not get its tools when it runs. Workflow steps of these integrations are not affected.</div>
	</div>
	<?php elseif ($tab === 'limits'): ?>
	<div class="row">
	    <div class="col-xl-6">
		<div class="pt-4">
		    <h6>Tools that change something</h6>
		    <?= $policy->schema['write_mode']->input([ 'cols' => '6,6' ]) ?>
		    <div id="ai-chosen-writes"><?= $policy->schema['allowed_writes']->input([ 'cols' => '6,6' ]) ?></div>
		    <?= $policy->schema['writes_need_approval']->input([ 'cols' => '0,12' ]) ?>
		    <div class="form-text">Integration operations that change something, workflows run as tools, project tools and MCP tools not marked read-only.</div>
		</div>
	    </div>
	    <div class="col-xl-6">
		<div class="pt-4">
		    <h6>Monthly AI budget</h6>
		    <?= $policy->schema['budget']->input([ 'cols' => '6,6' ]) ?>
		    <div class="form-text">All AI steps with the account's own keys, per calendar month (UTC), estimated from the tokens: about <strong><?= \V::app()->html->escape(number_format($spent, 2)) ?> USD</strong> so far, at the providers' list prices. Empty: no limit. A model whose price qflows does not know still runs but is not counted: the designer warns about it. The System AI is paid in credits instead.</div>
		</div>
	    </div>
	</div>
	<?php else: ?>
	<div class="row">
	    <div class="col-xl-6">
		<div class="pt-4">
		    <div class="form-text mt-0 mb-2">AI clients (Claude Desktop, Claude Code, Cursor, ...) can work with a project through its MCP server: its data tables, files and workflows, with the rights of the user who made the token. When it is on, the project's menu shows <strong>MCP server</strong>, where its members make their tokens. When it is off, the project's tokens stop working.</div>
		    <?php if ($rows === ''): ?>
			<div class="text-muted small">The account has no projects yet.</div>
		    <?php else: ?>
			<table class="table table-sm mb-0">
			    <thead><tr><th class="fw-normal text-muted small">Project</th><th class="fw-normal text-muted small text-end">MCP server</th></tr></thead>
			    <tbody><?= $rows ?></tbody>
			</table>
		    <?php endif; ?>
		</div>
	    </div>
	</div>
	<?php endif; ?>

	<div class="pt-4">
	    <button type="submit" class="btn btn-primary">Save</button>
	</div>
    <?= \V::app()->form->end() ?>
</div>
