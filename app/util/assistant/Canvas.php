<?php

/*
    the workflow in focus of a workflow conversation (models\assistant\AssistantConversation with wf: the designer's panel): the canvas as the designer sent it (unsaved changes
    included), changed by the model with set_workflow, the whole new canvas (steps + connections, built by util\WorkflowSpec::nodesFrom and checked by Workflow::validates, as when
    saving in the designer). Nothing is saved here: the answer carries the new steps (a `canvas` part), the designer puts them on its canvas, the person reviews them, Undo (Ctrl+Z).
	tool()        set_workflow, as util\assistant\Tools offers it (it changes only the canvas: never asked first)
	reminder()    what the model is told when it stops while the canvas it built has connection errors (small models do, and say they fixed them); null: nothing
	part()        the answer's `canvas` part (null: the canvas was not changed)
	prompt(), stepTypesText()   the system prompt's part about the canvas, and every step type in short (cached: the same for every request of the project; in full: list_step_types)
	request()     the canvas as the request's text begins with
*/

namespace util\assistant;

class Canvas {
    //how many times a model that stops with connection errors on the canvas is told to fix them
    const MAX_REMINDERS = 2;

    public $wf;
    //the designer's steps while the model works: [ element ] (a list, as the designer sends them)
    public $nodes = [];
    public $changed = false;
    //the settings of the current steps that are still wrong (set_workflow applies the steps anyway; the person fills them in), and why the last set_workflow was refused
    //(said in the answer when the canvas was not changed: models may say they built it anyway)
    public $toFix = [];
    public $lastError = null;
    private $reminders = 0;

    //$wf: the workflow (its nodes are replaced while the model works: never saved); $nodes: the canvas (a list or a map); $changed: it was changed earlier in this request
    //(going on after Run / Skip)
    public function __construct($wf, array $nodes, $changed = false) {
	$this->wf = $wf;
	$this->nodes = array_values(array_filter($nodes, 'is_array'));
	$this->changed = (bool)$changed;
    }

    public function tool() {
	return [ 'name' => 'set_workflow', 'kind' => 'canvas', 'title' => 'Change the canvas', 'writes' => false, 'taints' => false,
	    'description' => 'Replaces the steps and connections on the canvas of the workflow in focus with these (the whole new workflow: every step and connection that should remain). '
		. 'Steps: { id (yours; keep the ids of existing steps), type (a step type), title, config { setting: value }, parent (a loop\'s id) }; '
		. 'connections: { from, to, output (an output label such as true / false / otherwise / error, or a number; default 0), input (default 0) }. '
		. 'Steps that cannot be built are refused with the reasons (nothing changes); otherwise the canvas is updated and its connection problems are returned.',
	    'schema' => [ 'type' => 'object', 'properties' => \util\WorkflowSpec::schema() + [
		'relayout' => [ 'type' => 'boolean', 'default' => false, 'description' => 'Lay out every step again (else only the new ones)' ],
	    ], 'required' => [ 'steps', 'connections' ] ],
	    'run' => function(array $args) {
		try {
		    return [ $this->setWorkflow($args), false, [] ];
		} catch (\ErrorException $e) {
		    $this->lastError = $e->getMessage();
		    return [ $e->getMessage(), true, [] ];
		}
	    } ];
    }

    //set_workflow: the new steps, checked as when saving, kept for the designer also when settings are wrong (a setting only the person can give, e.g. a data table
    //that does not exist yet, must not refuse the whole canvas): the wrong settings are returned (to_fix) for the model to correct, else for the person;
    //only steps that cannot be built at all (WorkflowSpec::nodesFrom: unknown type, missing step, ...) are refused
    public function setWorkflow(array $args) {
	foreach([ 'steps', 'connections' ] as $key) {
	    if (!is_array($args[$key] ?? null) || ($args[$key] && !array_is_list($args[$key])))
		throw new \ErrorException("{$key}: a list (the whole new workflow)");
	}
	$nodes = \util\WorkflowSpec::nodesFrom($args['steps'], $args['connections'], $this->nodes, !empty($args['relayout']));
	$this->wf->nodes = $nodes;
	$toFix = [];
	if (!$this->wf->validates()) {
	    foreach((array)$this->wf->errors() as $list)
		foreach((array)$list as $m)
		    $toFix[] = (string)$m;
	}
	//as normalized by the steps' config forms (cast values, defaults; also for the steps with wrong settings)
	$this->nodes = array_values($this->wf->nodes);
	$this->changed = true;
	$this->lastError = null;
	$this->toFix = $toFix;
	$result = [ 'applied' => true, 'steps' => count(array_filter($this->nodes, fn($n) => !empty($n['isNode']))), 'problems' => \util\WorkflowSpec::problems($this->wf) ];
	if ($toFix) {
	    $result['to_fix'] = $toFix;
	    $result['note'] = 'Applied, but these settings are wrong: the workflow cannot be saved until they are fixed. Fix the ones you can with set_workflow; tell the person which ones they must fill in.';
	}
	return $result;
    }

    public function reminder() {
	if (!$this->changed || $this->reminders >= self::MAX_REMINDERS)
	    return null;
	$this->wf->nodes = $this->nodes;
	$errors = array_values(array_filter(\util\WorkflowSpec::problems($this->wf), fn($p) => $p['level'] === 'error'));
	if (!$errors)
	    return null;
	$this->reminders++;
	return "The canvas still has these connection errors:\n" . implode("\n", array_map(fn($p) => '- ' . (isset($p['step']) ? "step `{$p['step']}`: " : '') . $p['message'], $errors))
	    . "\nFix them now: call set_workflow with every step and every connection (each step except the trigger needs an incoming connection), then answer.";
    }

    //{ type: canvas, nodes, steps, errors, warnings, to_fix, status: new } (Workflow::validateFlow of the new steps), or null
    public function part() {
	if (!$this->changed)
	    return null;
	$this->wf->nodes = $this->nodes;
	$problems = $this->wf->validateFlow();
	return [ 'type' => 'canvas', 'nodes' => $this->nodes, 'steps' => count(array_filter($this->nodes, fn($n) => !empty($n['isNode']))),
	    'errors' => count(array_filter($problems, fn($p) => ($p['level'] ?? '') === 'error')), 'warnings' => count(array_filter($problems, fn($p) => ($p['level'] ?? '') === 'warning')),
	    'to_fix' => $this->toFix, 'status' => 'new' ];
    }

    public function request() {
	$this->wf->nodes = $this->nodes;
	$spec = \util\WorkflowSpec::toSpec($this->wf);
	unset($spec['id'], $spec['status']);
	return "The workflow on the canvas now (unsaved changes included):\n```json\n"
	    . \util\JSON::encode($spec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n```";
    }

    public static function prompt($name) {
	return <<<TXT
The person is in the workflow designer, on the workflow `{$name}`: it is in focus. You sit in a panel next to its canvas. They describe the workflow, or a change to it, in their own words; you build it on the canvas with the set_workflow tool (the canvas is not saved by you).

How workflows work:
- A workflow is steps joined by connections, from one output of a step to an input of the next. Exactly one trigger (kind `trigger`) starts it; every other step must be reachable from the trigger.
- Steps with several outputs (If: true / false; Switch: one per case, then otherwise; steps with an error output) take the connection's `output` as the output's label. Merge has 2 inputs (`input` 0 and 1).
- A loop (container) runs the steps inside it (their `parent` is the loop's id) once per item of its list. Inside a loop, exactly one step has no incoming connection: each pass starts there. Connections never cross a loop's border: the loop itself is connected to the steps around it. A trigger or another loop cannot be inside a loop.
- The system prompt lists every step type in short. Before you use a step type, or change the settings of a step on the canvas, read its settings, outputs and variables with list_step_types (`types`: the ones you need, several in one call).
- Settings are given in `config` with the keys of the step type's settings; missing settings get their defaults. Syntax of settings: `text` = text with {{ expression }} parts; `reference` = only {{ variable }} or {{ variable.field }}; `value` = one {{ expression }}; `script` = J code (the Code step: no {{ }}; assigning a name sets that workflow variable); `variable name` = a plain name (letters, digits, _).
- Expressions see the variables the steps before have set (each step type lists the variables it provides; the names often follow a setting such as `variable`), and the project variables as {{ vars.<name> }}. No step may set a variable named vars.
- Settings whose choices are listed (e.g. credentials) take one of the listed keys. A credential also takes one {{ expression }} giving its id: to do the same on many servers or devices, loop over the items of List credentials (app::credentials) with {{ item.id }} as the credential. Values a step gets from the server (e.g. a webhook's token and URL) are filled in for you: leave them out.

How to work on the canvas:
- The canvas as it is now is in the person's last message. set_workflow replaces the whole canvas, so always send every step and connection that should remain. Keep the ids of steps you keep: they keep their place and their server-set values. New steps are laid out automatically; relayout = true lays out every step again (use it when you restructure the workflow).
- The workflow in focus is changed with set_workflow only, never with update_workflow. Give steps short, clear titles; use the project's tables, variables and credentials by their real names.
- set_workflow refuses only steps it cannot build (an unknown type, a connection to a missing step, ...): fix what it reports and call it again. Steps with wrong or missing settings are applied, and those settings are returned as to_fix: correct the ones you can, the person fills in the others. It also returns connection problems: fix the errors.
- When something only the person can provide is missing (a credential that does not exist yet, an address, a URL), build the rest and say what to fill in.
- The person reviews the canvas (Undo puts it back) and publishes it themselves. Say briefly what you built or changed, and what they still need to set; do not repeat the steps as JSON.
TXT;
    }

    //CLD: 2026-12-21T12:00:00+02:00: every step type in short (WorkflowSpec::catalog, ~4,500 characters; all of them in full were ~240,000 in every request): their details with list_step_types
    public static function stepTypesText() {
	return "The step types (type, label, kind, group; their settings, outputs and variables: list_step_types with types):\n" . \util\JSON::encode(\util\WorkflowSpec::catalog(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
