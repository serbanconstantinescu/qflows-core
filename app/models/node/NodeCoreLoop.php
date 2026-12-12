<?php

/*
    the loop runtime (user's choices): List = one expression giving a list (syntax `value`); one pass per item, one at a time: each pass runs the steps
//inside the loop from its start step (the inner step without an incoming connection), with the item and its position in variables (names editable, default item / index);
//a pass ends when no token is left inside the loop (WfExecution::stepLoops). On error inside a pass: stop the workflow (default) or skip the item (the error collected).
//Collect (optional): an expression evaluated at the end of each pass, its values listed. After the last pass the loop continues on its output; the item / index variables
//are removed. Wait steps inside work: the position is kept with the execution
//CLD: 2026-12-12T12:00:00Z: variable `loop` (name editable) = { count, results, errors } from the start of the loop, kept current after each pass (count: the passes done,
//results: the Collect values, errors: the skipped items): the step's data stays small. The list is never saved with the execution (data()): it stays in memory, a run
//continued from a save (a Wait inside, a restart) evaluates List again: a list of another length fails the loop
*/

namespace models\node;

class NodeCoreLoop extends \models\wf\WfNode {
    //static data/structure
    public static $type = 'core';
    public static $name = 'loop';
    public static $label = 'Loop';
    public static $icon = 'bi-arrow-repeat';
    public static $inputs = 1;
    public static $outputs = 1;
    public static $isContainer = true;
    public static $defaultWidth = 240; //px
    public static $defaultHeight = 160; //px
    public static $minWidth = 240; //px
    public static $minHeight = 160; //px

    const ON_ERROR = [ 'stop' => 'Stop the workflow', 'skip' => 'Skip the item and continue' ];

    public static function configSchema() {
	$identifier = [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ];
	//pattern from the validate rule (util\WidgetsUtil)
	$nameUi = [ 'width' => 6, 'variableName' => 'write' ];
	return [
	    [
		'key' => 'list',
		'type' => 'text',
		'label' => 'List',
		'required' => true,
		'help' => 'One expression giving a list, at most ' . \data\Constants::LOOP_MAX_ITEMS . ' items',
		'ui' => [ 'expression' => 'value', 'placeholder' => 'e.g. {{ mail.attachments }}' ],
	    ],
	    [
		'key' => 'itemVariable',
		'type' => 'text',
		'label' => 'Item variable',
		'required' => true,
		'default' => 'item',
		'help' => 'The current item, inside the loop',
		'validate' => $identifier,
		'ui' => $nameUi,
	    ],
	    [
		//under "Advanced…" (the designer's closed section of the technical settings)
		'key' => 'indexVariable',
		'type' => 'text',
		'label' => 'Position variable',
		'required' => true,
		'default' => 'index',
		'help' => 'The current item\'s position (0, 1, ...)',
		'validate' => $identifier,
		'ui' => $nameUi,
		'ui' => [ 'advanced' => true ],
	    ],
	    [
		//under "Advanced…" (the designer's closed section of the technical settings)
		'key' => 'collect',
		'type' => 'text',
		'label' => 'Collect',
		'help' => 'Optional: evaluated at the end of each pass, the values listed in the result\'s `results`, e.g. {{ ai.json }}',
		'ui' => [ 'advanced' => true, 'expression' => true, 'placeholder' => 'e.g. {{ item.filename }}' ],
	    ],
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Result variable',
		'required' => true,
		'default' => 'loop',
		'help' => '{ count, results, errors }, current after each pass',
		'validate' => $identifier,
		'ui' => $nameUi,
	    ],
	    [
		'key' => 'onError',
		'type' => 'select',
		'label' => 'On error in a pass',
		'required' => true,
		'default' => 'stop',
		'choices' => self::ON_ERROR,
		'ui' => [ 'width' => 6 ],
	    ],
	];
    }

    //the item and position names must differ
    public function validates($options = []) {
	$valid = parent::validates($options);
	if ((string)$this->cfg('itemVariable', 'item') === (string)$this->cfg('indexVariable', 'index')) {
	    $this->errors('config', 'Position variable: must differ from the item variable');
	    $valid = false;
	}
	return $valid;
    }

    //the variables of each pass, for the steps inside: the item typed as the list's items (Workflow::variablesAt: itemsOf)
    public static function innerVariables($config) {
	$config = is_array($config) ? $config : [];
	$vars = [];
	$item = (string)($config['itemVariable'] ?? 'item');
	$index = (string)($config['indexVariable'] ?? 'index');
	if (\util\Validator::isIdentifier($item))
	    $vars[$item] = [ 'type' => 'any', 'info' => 'the current item of the loop', 'itemsOf' => (string)($config['list'] ?? '') ];
	if (\util\Validator::isIdentifier($index))
	    $vars[$index] = [ 'type' => 'number', 'info' => 'the position of the current item (0, 1, ...)' ];
	return $vars;
    }

    //after the loop: its result
    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? 'loop') : 'loop';
	return \util\Validator::isIdentifier($name) ? [ $name => [ 'type' => 'object', 'info' => 'the loop\'s result: { count, results, errors }, current after each pass', 'fields' => [
	    'count' => [ 'type' => 'number', 'info' => 'the passes' ],
	    'results' => [ 'type' => 'array', 'info' => 'the Collect values, one per pass (none when Collect is empty)' ],
	    'errors' => [ 'type' => 'array', 'info' => 'skipped items', 'items' => [ 'type' => 'object', 'fields' => [ 'index' => [ 'type' => 'number' ], 'step' => [ 'type' => 'string' ],
		'error' => [ 'type' => 'string' ] ] ] ],
	] ] ] : [];
    }

    // ------------------------------------------------------------------------------------
    //running (WfExecution::stepLoops drives the passes)

    //a token arrives: the list is evaluated and kept; the passes start (WfExecution::stepLoops calls next() while the loop is active and nothing runs inside it)
    public function execute($edgeId = null) {
	//the project variables (vars)
	$items = \util\Expression::render((string)$this->cfg('list', ''), $this->exec->expressionVariables(), 'value');
	if (!is_array($items) || !array_is_list($items))
	    throw new \ErrorException('Loop: List does not give a list (it gives ' . (is_array($items) ? 'an object' : get_debug_type($items)) . ')');
	if (count($items) > \data\Constants::LOOP_MAX_ITEMS)
	    throw new \ErrorException('Loop: the list has ' . count($items) . ' items, at most ' . \data\Constants::LOOP_MAX_ITEMS);

	$this->items = $items;
	$this->itemCount = count($items);
	$this->index = -1;
	$this->exec->setVariable((string)$this->cfg('variable', 'loop'), [ 'count' => 0, 'results' => [], 'errors' => [] ]);
	$this->active = true;
	$this->exec->log($this->wfid, 'loop: ' . count($items) . ' item(s)');
	return null;
    }

    //the end of a pass (or the start, index -1): Collect, then the next item -> 'enter' (the caller starts the inner flow), or the end -> the output ports
    public function next() {
	$vars = $this->exec->expressionVariables();
	//the list not saved (data()): evaluated again, the same length
	if (!is_array($this->items)) {
	    $again = \util\Expression::render((string)$this->cfg('list', ''), $vars, 'value');
	    if (!is_array($again) || !array_is_list($again) || count($again) !== (int)$this->itemCount)
		throw new \ErrorException('Loop: the run was continued after a restart and List no longer gives the same list (' . (int)$this->itemCount . ' items before)');
	    $this->items = $again;
	}
	$items = array_values($this->items);
	$index = (int)$this->index;
	//a pass ended: counted, its Collect value listed
	if ($index >= 0) {
	    $result = $this->result();
	    $result['count'] = $index + 1;
	    if (empty($this->skipped) && trim((string)$this->cfg('collect', '')) !== '')
		$result['results'][] = \util\Expression::render((string)$this->cfg('collect', ''), $vars);
	    $this->exec->setVariable((string)$this->cfg('variable', 'loop'), $result);
	}
	$this->skipped = false;

	$index++;
	$this->index = $index;
	if ($index < count($items)) {
	    $this->exec->setVariable((string)$this->cfg('itemVariable', 'item'), $items[$index]);
	    $this->exec->setVariable((string)$this->cfg('indexVariable', 'index'), $index);
	    //CLD: 2026-11-12T12:00:00+02:00: each pass logged: the lines of the steps inside (e.g. a Wait) are read as those of this item
	    $this->exec->log($this->wfid, 'loop: item ' . ($index + 1) . ' of ' . count($items));
	    return 'enter';
	}

	//done: the result; the pass variables go away
	$all = $this->exec->variables;
	unset($all[(string)$this->cfg('itemVariable', 'item')], $all[(string)$this->cfg('indexVariable', 'index')]);
	$this->exec->variables = $all;
	$result = $this->result();
	$result['count'] = count($items);
	$this->exec->setVariable((string)$this->cfg('variable', 'loop'), $result);
	$this->exec->log($this->wfid, 'loop: done, ' . count($items) . ' pass(es)' . ($result['errors'] ? ', ' . count($result['errors']) . ' skipped' : ''));
	$this->items = null;
	$this->active = false;
	$this->state = 'done';
	$this->runs = (int)$this->runs + 1;
	$this->end_at = new \MongoDB\BSON\UTCDateTime();
	return [ 0 ];
    }

    //the step's data saved with the execution: without the list (see above)
    public function data($data = null) {
	$d = parent::data($data);
	if ($data === null && is_array($d))
	    unset($d['items']);
	return $d;
    }

    //the loop's variable so far: { count, results, errors }
    private function result() {
	$r = $this->exec->getVariable((string)$this->cfg('variable', 'loop'));
	$r = is_array($r) ? $r : [];
	return [ 'count' => (int)($r['count'] ?? 0), 'results' => is_array($r['results'] ?? null) ? $r['results'] : [], 'errors' => is_array($r['errors'] ?? null) ? $r['errors'] : [] ];
    }

    //a step inside failed and the loop skips the item: the error is listed, the pass ends (its Collect is not evaluated)
    public function skip($stepTitle, $message) {
	$result = $this->result();
	$result['errors'][] = [ 'index' => (int)$this->index, 'step' => (string)$stepTitle, 'error' => (string)$message ];
	$this->exec->setVariable((string)$this->cfg('variable', 'loop'), $result);
	$this->skipped = true;
	$this->exec->log($this->wfid, 'loop: item ' . (int)$this->index . ' skipped: ' . $message);
    }
}
