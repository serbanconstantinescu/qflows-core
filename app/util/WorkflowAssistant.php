<?php

/*
    the Assistant of the workflow designer (right-side inspector):
	the person describes a workflow or a change in their own words, the model builds it on the canvas.

    The server, its protocol and the spending: util\ai\ChatLoop (the Assistant's settings: models\assistant\AssistantSettings, not a credential of the project).

    An agent loop (ask(): ChatLoop::turn until the model answers):
	the system prompt holds the rules and the step types (util\WorkflowSpec::stepTypes; cached: the same for every request of the project),
	the last user turn holds the designer's current steps (unsaved changes included) as a spec (util\WorkflowSpec::toSpec), then the request;
	tools:
	    set_workflow: the whole new canvas (steps + connections, built by util\WorkflowSpec::nodesFrom and checked by Workflow::validates, as when saving
	    in the designer; refused settings go back to the model with the reasons, it fixes them);
	    the project tools of util\mcp\ServerTools::forModels, as the user (their permissions apply; structure only unless the account lets it read data), but not
	    update_workflow of this one; images in their results go to the model as images.

    Nothing is saved here: the designer shows the new steps, the person reviews and saves them (and publishes) as always.
    The conversation is kept by the designer and sent back as text turns ([ { role, text } ]); thinking blocks are kept only within one request's loop.
    With $budget the loop stops once it is spent: what was built so far is returned, `stopped` says why.

    ask() = { reply, nodes (the designer's data; null when the canvas was not changed), problems (Workflow::validateFlow of the new steps), to_fix, rounds, usage, cost, stopped };
	\ErrorException on failure.
*/

namespace util;

use models\assistant\AssistantSettings;

class WorkflowAssistant extends \util\ai\ChatLoop {
    //most calls to the model per request (each tool use is one more)
    const MAX_ROUNDS = 12;
    //how many times a model that stops with connection errors on the canvas is asked to fix them
    const MAX_REMINDERS = 2;
    //earlier turns sent back, and their length (characters)
    const MAX_HISTORY = 20;
    const MAX_TURN = 10000;
    //a tool result longer than this is cut (characters)
    const MAX_TOOL_RESULT = 30000;

    private $wf;
    //whether the account lets the Assistant read the project's data (AssistantSettings::readsData), else its structure only (ServerTools::STRUCTURE_TOOLS)
    private $readsData = false;
    private $project;
    //the designer's steps while the model works: [ element ] (a list, as the designer sends them)
    private $nodes = [];
    private $changed = false;
    //the settings of the current steps that are still wrong (set_workflow applies the steps anyway; the person fills them in), and why the last
    //set_workflow was refused (told to the person when the canvas was not changed: models may say they built it anyway)
    private $toFix = [];
    private $lastError = null;

    //$settings: the Assistant's settings (models\assistant\AssistantSettings, or an object with the same fields; default: those of the workflow's account)
    public function __construct($wf, $project, $settings = null) {
	parent::__construct($wf->aid, $settings);
	$this->wf = $wf;
	$this->project = $project;
	$this->readsData = AssistantSettings::readsData($wf->aid);
    }


    //one request of the person: $message, after the earlier turns $history ([ { role: user | assistant, text } ]), on the designer's current $nodes (a list or a map)
    public function ask(array $history, $message, array $nodes) {
	$message = trim((string)$message);
	if ($message === '')
	    throw new \ErrorException('write what the workflow should do');
	$this->nodes = array_values(array_filter($nodes, 'is_array'));
	$this->changed = false;
	$this->toFix = [];
	$this->lastError = null;

	$this->wf->nodes = $this->nodes;
	$spec = \util\WorkflowSpec::toSpec($this->wf);
	unset($spec['id'], $spec['status']);
	$messages = self::historyMessages($history);
	$messages[] = $this->userMessage("The workflow on the canvas now (unsaved changes included):\n```json\n"
	    . \util\JSON::encode($spec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n```\n\n" . mb_substr($message, 0, self::MAX_TURN));

	$tools = $this->tools();
	//the rules, then the step types (cached: the same for every request of the project)
	$system = [ [ self::systemPrompt($this->readsData), false ], [ self::stepTypesText(), true ] ];
	//$this->usage, $this->cost: also known when the request fails
	$this->reset();
	$stopped = null;
	$reply = '';
	$reminders = 0;
	for($round = 1; ; $round++) {
	    //the budget (with credits: the credits reserved for it) is spent: no more turns (the last turn's tools ran: the canvas keeps what it built)
	    if ($round > 1 && $this->spent()) {
		$stopped = $this->rates !== null ? 'the credits reserved for this request are used up' : 'the monthly budget of the Assistant is spent';
		$round--;
		break;
	    }
	    if ($round > self::MAX_ROUNDS)
		throw new \ErrorException('the assistant did not finish in ' . self::MAX_ROUNDS . ' rounds: ask for a smaller change');
	    $turn = $this->turn($messages, $tools, $system);
	    if ($turn['text'] !== '')
		$reply = $turn['text'];
	    $results = [];
	    foreach($turn['calls'] as [ $id, $name, $args ])
		$results[] = $this->runTool($id, $name, $args);
	    if ($turn['stop'] === 'cut' && !$results)
		throw new \ErrorException('the answer was cut off: ask for a smaller change');
	    if ($turn['stop'] === 'pause')
		continue;
	    //the model stops while the canvas it built has connection errors (small models do, and say they fixed them): reminded, with the errors
	    if (!$results && $this->changed && $reminders < self::MAX_REMINDERS && $round < self::MAX_ROUNDS) {
		$this->wf->nodes = $this->nodes;
		$errors = array_values(array_filter(\util\WorkflowSpec::problems($this->wf), fn($p) => $p['level'] === 'error'));
		if ($errors) {
		    $reminders++;
		    $messages[] = [ 'role' => 'user', 'content' => "The canvas still has these connection errors:\n" . implode("\n", array_map(fn($p) => '- ' . (isset($p['step']) ? "step `{$p['step']}`: " : '') . $p['message'], $errors))
			. "\nFix them now: call set_workflow with every step and every connection (each step except the trigger needs an incoming connection), then answer." ];
		    continue;
		}
	    }
	    if (!$results)
		break;
	    $this->addResults($messages, $results);
	}

	$problems = [];
	if ($this->changed) {
	    $this->wf->nodes = $this->nodes;
	    $problems = $this->wf->validateFlow();
	}
	//set_workflow refused every time: said, whatever the model's answer claims
	if (!$this->changed && $this->lastError !== null)
	    $reply = trim($reply . "\n\n(The canvas was not changed: " . $this->lastError . ')');
	//stopped by the budget
	if ($stopped !== null)
	    $reply = trim($reply . "\n\n(Stopped before finishing: {$stopped}" . ($this->changed ? '; the canvas has what was built so far' : '') . '.)');
	return [
	    'reply' => $reply !== '' ? $reply : ($this->changed ? 'Done: the canvas is updated.' : ''),
	    'nodes' => $this->changed ? $this->nodes : null,
	    'problems' => $problems,
	    //the settings the person still has to fill in or correct (step title: message)
	    'to_fix' => $this->changed ? $this->toFix : [],
	    'rounds' => $round,
	    'usage' => $this->usage,
	    //the cost of this request (USD), and why it stopped early (null: it finished)
	    'cost' => round($this->cost, 6),
	    'stopped' => $stopped,
	];
    }

    // ------------------------------------------------------------------------------------
    //the conversation

    //the earlier turns as messages: text only, starting with the person, the roles alternating (turns of the same role joined), the last ones
    private static function historyMessages(array $history) {
	$messages = [];
	foreach(array_slice($history, -self::MAX_HISTORY) as $t) {
	    $role = is_array($t) ? (string)($t['role'] ?? '') : '';
	    $text = is_array($t) ? trim((string)($t['text'] ?? '')) : '';
	    if (!in_array($role, [ 'user', 'assistant' ], true) || $text === '')
		continue;
	    $text = mb_substr($text, 0, self::MAX_TURN);
	    if (!$messages && $role !== 'user')
		continue;
	    $last = count($messages) - 1;
	    if ($last >= 0 && $messages[$last]['role'] === $role)
		$messages[$last]['content'] .= "\n\n" . $text;
	    else
		$messages[] = [ 'role' => $role, 'content' => $text ];
	}
	//the request follows as a user turn
	if ($messages && end($messages)['role'] === 'user')
	    array_pop($messages);
	return $messages;
    }

    //the rules (the project tools change things at once, the canvas only with set_workflow; $readsData false: what the Assistant may not do, the account
    //lets it read the structure only); the step types are sent with them (the same for every request of the project: cached)
    private static function systemPrompt($readsData = true) {
	return self::basePrompt() . ($readsData ? '' : "\n\n" . <<<'TXT'
Privacy: this account lets you see the project's structure only. Your project tools show data tables and their columns, workflows, step types, file names and variable names, and let you build with them; you cannot read or change rows, read files or images, run workflows or see executions, and you do not see the variables' values. Never guess or invent data: when a request needs it, say that the account's owners allow it in the Assistant settings, or build the workflow so that it reads the data when it runs.
TXT);
    }

    private static function basePrompt() {
	return <<<'TXT'
You are the Assistant of qflows's workflow designer. You sit in a panel next to the person's canvas. They describe a workflow, or a change to the one on the canvas, in their own words; you build it on the canvas with the set_workflow tool.

How workflows work:
- A workflow is steps joined by connections, from one output of a step to an input of the next. Exactly one trigger (kind `trigger`) starts it; every other step must be reachable from the trigger.
- Steps with several outputs (If: true / false; Switch: one per case, then otherwise; steps with an error output) take the connection's `output` as the output's label. Merge has 2 inputs (`input` 0 and 1).
- A loop (container) runs the steps inside it (their `parent` is the loop's id) once per item of its list. Inside a loop, exactly one step has no incoming connection: each pass starts there. Connections never cross a loop's border: the loop itself is connected to the steps around it. A trigger or another loop cannot be inside a loop.
- Settings are given in `config` with the keys of the step type's settings; missing settings get their defaults. Syntax of settings: `text` = text with {{ expression }} parts; `reference` = only {{ variable }} or {{ variable.field }}; `value` = one {{ expression }}; `script` = J code (the Code step: no {{ }}; assigning a name sets that workflow variable); `variable name` = a plain name (letters, digits, _).
- Expressions see the variables the steps before have set (each step type lists the variables it provides; the names often follow a setting such as `variable`), and the project variables as {{ vars.<name> }}. No step may set a variable named vars.
- Settings whose choices are listed (e.g. credentials) take one of the listed keys. Values a step gets from the server (e.g. a webhook's token and URL) are filled in for you: leave them out.

How to work:
- The current workflow is in the person's last message. set_workflow replaces the whole canvas, so always send every step and connection that should remain. Keep the ids of steps you keep: they keep their place and their server-set values. New steps are laid out automatically; relayout = true lays out every step again (use it when you restructure the workflow).
- Give steps short, clear titles. Use the project tools (data tables, project variables, workflows, files) when the request refers to them, so the settings use real names.
- The project tools also change things at once, unlike the canvas: they add, change and delete data tables, columns and rows, create and change other workflows, and run workflows. Use them only when the person asks for that; never delete anything they did not ask you to. The workflow on the canvas is changed with set_workflow only.
- set_workflow refuses only steps it cannot build (an unknown type, a connection to a missing step, ...): fix what it reports and call it again. Steps with wrong or missing settings are applied, and those settings are returned as to_fix: correct the ones you can, the person fills in the others. It also returns connection problems: fix the errors.
- When the request is unclear in a way that changes what you would build, ask a short question instead of guessing. When something only the person can provide is missing (a credential that does not exist yet, an address, a URL), build the rest and say what to fill in.
- Nothing is saved by you: the person reviews the canvas, then saves it (the floppy icon) and publishes it themselves.
- Answer in the person's language, briefly, in plain text: what you built or changed, and what they still need to set. Do not repeat the steps as JSON.
TXT;
    }

    // ------------------------------------------------------------------------------------
    //tools

    //the tools as the API takes them: [ { name, description, input_schema } ]
    private function tools() {
	$tools = [ [
	    'name' => 'set_workflow',
	    'description' => 'Replaces the steps and connections on the canvas with these (the whole new workflow: every step and connection that should remain). '
		. 'Steps: { id (yours; keep the ids of existing steps), type (a step type), title, config { setting: value }, parent (a loop\'s id) }; '
		. 'connections: { from, to, output (an output label such as true / false / otherwise / error, or a number; default 0), input (default 0) }. '
		. 'Wrong settings are refused with the reasons (nothing changes); otherwise the canvas is updated and its connection problems are returned.',
	    'input_schema' => [ 'type' => 'object', 'properties' => \util\WorkflowSpec::schema() + [
		'relayout' => [ 'type' => 'boolean', 'default' => false, 'description' => 'Lay out every step again (else only the new ones)' ],
	    ], 'required' => [ 'steps', 'connections' ] ],
	] ];
	foreach(\util\mcp\ServerTools::forModels() as $t) {
	    //every tool (the structure tools only, unless the account lets it read data: a plugin's tools then too, what they read is not known);
	    //a plugin's set_workflow would clash with the Assistant's own
	    if ($t['name'] !== 'set_workflow' && $this->allowed($t['name']))
		$tools[] = [ 'name' => $t['name'], 'description' => mb_substr($t['description'], 0, 1000), 'input_schema' => $t['inputSchema'] ];
	}
	return $tools;
    }

    //whether the Assistant may use project tool $name: any when the account lets it read data, else the structure tools
    public function allowed($name) {
	return $this->readsData || in_array($name, \util\mcp\ServerTools::STRUCTURE_TOOLS, true);
    }

    //call $id of tool $name ($args null: not JSON): [ id, text, isError, images: [ [ mimeType, data (base64) ] ] (a tool such as read_image) ];
    //addResults makes the provider's message
    private function runTool($id, $name, $args) {
	$images = [];
	try {
	    if (!is_array($args))
		throw new \ErrorException('the arguments are not a JSON object: send them again');
	    if ($name === 'set_workflow')
		$result = $this->setWorkflow($args);
	    //the workflow on the canvas is changed with set_workflow (update_workflow would save its draft behind the designer's back)
	    elseif ($name === 'update_workflow' && in_array(trim((string)($args['workflow'] ?? '')), [ (string)$this->wf->_id, (string)$this->wf->name ], true))
		throw new \ErrorException('this is the workflow on the canvas: change it with set_workflow');
	    //a project tool (util\mcp\ServerTools::forModels), as the user, with the images of its result; a tool the account does not let it use (structure only)
	    //is refused; a structure tool's result without the data (ServerTools::structureOnly)
	    elseif (!$this->allowed($name))
		throw new \ErrorException("`{$name}` reads the project's data, which this account does not let the Assistant read (Assistant settings)");
	    elseif ($tool = \util\mcp\ServerTools::forModels()[$name] ?? null) {
		$answer = ($tool['run'])($args, $this->project, true);
		$result = $this->readsData ? $answer[0] : \util\mcp\ServerTools::structureOnly($name, $answer[0]);
		$images = (array)($answer[1] ?? []);
	    }
	    else
		throw new \ErrorException("unknown tool `{$name}`");
	    $text = \util\JSON::encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	    $isError = false;
	} catch (\ErrorException $e) {
	    $text = $e->getMessage();
	    $isError = true;
	    //kept for the answer when nothing gets applied
	    if ($name === 'set_workflow')
		$this->lastError = $text;
	}
	if (mb_strlen($text) > self::MAX_TOOL_RESULT)
	    $text = mb_substr($text, 0, self::MAX_TOOL_RESULT) . ' ... (cut)';
	return [ $id, $text === '' ? '(empty)' : $text, $isError, $images ];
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
	$this->toFix = $toFix;
	$result = [ 'applied' => true, 'steps' => count(array_filter($this->nodes, fn($n) => !empty($n['isNode']))), 'problems' => \util\WorkflowSpec::problems($this->wf) ];
	if ($toFix) {
	    $result['to_fix'] = $toFix;
	    $result['note'] = 'Applied, but these settings are wrong: the workflow cannot be saved until they are fixed. Fix the ones you can with set_workflow; tell the person which ones they must fill in.';
	}
	return $result;
    }

    //the step types for the system prompt
    private static function stepTypesText() {
	return "The step types (type, settings, outputs, variables):\n" . \util\JSON::encode(\util\WorkflowSpec::stepTypes(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
