<?php

/*
    the tools of qflows's MCP server (controllers\McpController), also run by the AI steps and the designer's Assistant (forModels()).
    Every tool works on one project ($project): as the current user (\V::app()->user: each object checked with the user's permissions, user->can, as the
	pages do), or for an AI step without permission checks ($asUser false: the workflow decides; runs started as trigger `ai`, no audit entry).
	data tables       list_tables; query_table, insert_rows, update_row, delete_row (the rules and casts of the table's columns: models\datatable\DataTableDef);
	                  their structure: create_table, update_table (rename), add_column, update_column, delete_column (the column designer's rules: models\datatable\FieldForm)
	workflows         list_workflows, run_workflow (Manual trigger; the published version, else the draft), get_execution (its result);
	                  building them (drafts; people publish): list_step_types, get_workflow, create_workflow, update_workflow (util\WorkflowSpec)
	tests             run_tests, get_test_run (util\agent\TestRuns; over the MCP server only: NOT_FOR_MODELS)
	files             list_files, read_file (text), read_image
	variables         list_variables (the project's)
	knowledge bases   list_knowledge_bases, query_knowledge_base (models\kb\KnowledgeBase::search: by meaning and by words; KnowledgeBase::read).
	                  query_knowledge_base, not search_knowledge_base: that is the AI steps' own tool (their Knowledge bases setting), offered next to these
    definitions() = the MCP tool list (name, title, description, inputSchema, annotations); call() = the result (plain array) or \ErrorException for the caller.
    STRUCTURE_TOOLS / structureOnly(): what the Assistant gets when the account lets it read the project's structure only.
    forModels() = the project's own tools a model may use (models\node\NodeAppAi: without permission checks, the workflow's own step; util\assistant\Tools: as the user):
	these tools without NOT_FOR_MODELS, then the plugins' (hook `mcp:tools`: its argument is an \ArrayObject they add theirs to, $tools[name] = [ ... ]):
	[ name => [ name, title, description, inputSchema, annotations?, run: fn(array $args, $project, bool $asUser = false) => [ result (an array), images: [ [ mimeType, data (base64) ] ] ] ] ];
	\ErrorException when the tool fails ($asUser: the signed-in user's permissions apply)
*/

namespace util\mcp;

class ServerTools {

    //the tools that read or change only the project's structure (tables and their columns, workflows, step types, file names, variable names: list_variables
    //without the values, see structureOnly; knowledge bases' names and descriptions): the ones the designer's Assistant gets when the account lets it read the structure only
    //(AssistantSettings::readsData)
    const STRUCTURE_TOOLS = [ 'list_tables', 'create_table', 'update_table', 'add_column', 'update_column', 'delete_column', 'list_workflows', 'get_workflow', 'create_workflow',
	'update_workflow', 'list_step_types', 'list_files', 'list_variables', 'list_knowledge_bases' ];

    //the result of tool $name with the data left out (a structure tool's: list_variables without the values)
    public static function structureOnly($name, $result) {
	if ($name === 'list_variables' && is_array($result['variables'] ?? null))
	    $result['variables'] = array_map(fn($v) => array_diff_key((array)$v, [ 'value' => 1 ]), $result['variables']);
	return $result;
    }

    //only over the MCP server (forModels leaves them out)
    const NOT_FOR_MODELS = [ 'run_tests', 'get_test_run' ];

    //not the tools that run a workflow's tests: for people's clients over MCP, an AI step or the Assistant must not start them
    public static function forModels() {
	$tools = new \ArrayObject();
	foreach(self::definitions() as $t)
	    if (!in_array($t['name'], self::NOT_FOR_MODELS, true))
		$tools[$t['name']] = $t + [ 'run' => fn(array $args, $project, $asUser = false) => self::images(self::call($t['name'], $args, $project, $asUser)) ];
	\V::app()->hooks->applyHook('mcp:tools', [ $tools ]);
	return $tools->getArrayCopy();
    }

    const MAX_DEPTH = 3;
    private static $depth = 0;

    //most rows a query returns
    const MAX_ROWS = 200;
    //most passages query_knowledge_base returns
    const MAX_PASSAGES = 20;
    //most rows inserted at once
    const MAX_INSERT = 100;
    //most columns create_table makes at once; column keys refused here besides the reserved ones (FieldForm): `id` is the row id in the rows these tools give
    const MAX_COLUMNS = 100;
    const KEYS_TAKEN = [ 'id' ];
    //CLD: 2026-12-21T12:00:00+02:00: most step types list_step_types gives in full per call (an AI step's are ~15,000 characters; the Assistant cuts a result at 30,000)
    const MAX_STEP_TYPES = 10;
    //largest file read_file returns (bytes)
    const MAX_FILE = 262144;
    //log lines get_execution returns (the last ones)
    const MAX_LOG = 50;
    //the largest image read_image returns: the AI steps' (models\node\NodeAppAi::MAX_IMAGE)
    const MAX_IMAGE = \models\node\NodeAppAi::MAX_IMAGE;
    //the key of a result holding images: [ [ mimeType, data (base64) ] ]; sent as image content (McpController, the AI steps), not as text (images())
    const IMAGES = '_images';


    public static function definitions() {
	$table = [ 'type' => 'string', 'description' => 'The data table: its name or id (list_tables)' ];
	$conditions = [
	    'type' => 'array',
	    'description' => 'Row conditions; column `id` = the row id, also created_at / updated_at',
	    'items' => [
		'type' => 'object',
		'properties' => [
		    'column' => [ 'type' => 'string' ],
		    'operator' => [ 'type' => 'string', 'enum' => array_keys(\util\Conditions::operators()), 'description' => 'in: a list (or comma-separated text); empty / notEmpty: no value' ],
		    'value' => [ 'description' => 'The value to compare with (cast to the column type)' ],
		],
		'required' => [ 'column', 'operator' ],
	    ],
	];
	//a column of create_table / add_column (models\datatable\FieldForm's settings)
	$targets = self::linkTargets();
	$column = [
	    'type' => 'object',
	    'properties' => [
		'key' => [ 'type' => 'string', 'description' => 'Letters, digits or underscore, not starting with a digit; unique in the table; cannot be changed later (not id, aid, created_at, updated_at)' ],
		'label' => [ 'type' => 'string', 'description' => 'The column title; empty: the key' ],
		'type' => [ 'type' => 'string', 'enum' => array_keys(\V::app()->om->getFieldTypes()), 'default' => 'text', 'description' => 'Cannot be changed later' ],
		'required' => [ 'type' => 'boolean', 'default' => false ],
		'choices' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'select: the values it may hold (at least one)' ],
		'points_to' => [ 'type' => 'string', 'description' => 'object: what it points to - a data table of the project (name or id)'
		    . ($targets ? ', or one of: ' . implode(', ', array_keys($targets)) : '') . '; cannot be changed later' ],
	    ],
	    'required' => [ 'key' ],
	];
	$ro = [ 'readOnlyHint' => true, 'openWorldHint' => false ];
	return [
	    [ 'name' => 'list_tables', 'title' => 'List data tables',
		'description' => 'The data tables of the project, with their columns (key, label, type, required; choices of a select, points_to of an object).',
		'inputSchema' => [ 'type' => 'object', 'properties' => (object)[] ], 'annotations' => $ro ],
	    [ 'name' => 'query_table', 'title' => 'Query a data table',
		'description' => 'Rows of a data table matching the conditions (all of them, or any with match = any), sorted and paged. Each row: { id, <columns>, created_at, updated_at }; times are ISO 8601, a date column\'s value is the day alone (YYYY-MM-DD).',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'table' => $table,
		    'conditions' => $conditions,
		    'match' => [ 'type' => 'string', 'enum' => [ 'all', 'any' ], 'default' => 'all' ],
		    'sort_by' => [ 'type' => 'string', 'description' => 'A column, id, created_at or updated_at' ],
		    'sort_dir' => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'asc' ],
		    'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_ROWS, 'default' => 50 ],
		    'offset' => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0 ],
		], 'required' => [ 'table' ] ], 'annotations' => $ro ],
	    [ 'name' => 'insert_rows', 'title' => 'Insert rows',
		'description' => 'Adds rows to a data table (at most ' . self::MAX_INSERT . '); each row is an object { column: value }. All rows are checked first: nothing is inserted when one fails the column rules.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'table' => $table,
		    'rows' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ], 'minItems' => 1, 'maxItems' => self::MAX_INSERT ],
		], 'required' => [ 'table', 'rows' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false ] ],
	    [ 'name' => 'update_row', 'title' => 'Update a row',
		'description' => 'Changes columns of one row of a data table (the other columns keep their values).',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'table' => $table,
		    'id' => [ 'type' => 'string', 'description' => 'The row id' ],
		    'values' => [ 'type' => 'object', 'description' => '{ column: new value }' ],
		], 'required' => [ 'table', 'id', 'values' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ] ],
	    [ 'name' => 'delete_row', 'title' => 'Delete a row',
		'description' => 'Deletes one row of a data table.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'table' => $table,
		    'id' => [ 'type' => 'string', 'description' => 'The row id' ],
		], 'required' => [ 'table', 'id' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ] ],
	    //the structure of the data tables (DataTable::create, DataTable::update)
	    [ 'name' => 'create_table', 'title' => 'Create a data table',
		'description' => 'Creates a data table in the project with its columns (at least one, at most ' . self::MAX_COLUMNS . '). The name: letters, digits or underscore. '
		    . 'Everything is checked first: nothing is created when the name or a column is refused. Answers the table as list_tables gives it.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'name' => [ 'type' => 'string', 'description' => 'Letters, digits or underscore, not starting with a digit; unique in the project' ],
		    'columns' => [ 'type' => 'array', 'items' => $column, 'minItems' => 1, 'maxItems' => self::MAX_COLUMNS ],
		], 'required' => [ 'name', 'columns' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false ] ],
	    [ 'name' => 'update_table', 'title' => 'Rename a data table',
		'description' => 'Renames a data table (its rows and columns stay). Steps that name the table by its old name must be changed too.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'table' => $table,
		    'name' => [ 'type' => 'string', 'description' => 'The new name: letters, digits or underscore; unique in the project' ],
		], 'required' => [ 'table', 'name' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ],
	    [ 'name' => 'add_column', 'title' => 'Add a column',
		'description' => 'Adds a column to a data table; the existing rows have no value in it. Answers the table as list_tables gives it.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'table' => $table,
		    'column' => $column,
		], 'required' => [ 'table', 'column' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false ] ],
	    [ 'name' => 'update_column', 'title' => 'Change a column',
		'description' => 'Changes the label, whether it is required, or the choices (select) of a column. Its key, type and points_to cannot be changed (add a new column instead). '
		    . 'Rows are not changed: a value no longer among the choices stays. Answers the table as list_tables gives it.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'table' => $table,
		    'key' => [ 'type' => 'string', 'description' => 'The column\'s key' ],
		    'label' => [ 'type' => 'string' ],
		    'required' => [ 'type' => 'boolean' ],
		    'choices' => $column['properties']['choices'],
		], 'required' => [ 'table', 'key' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ],
	    [ 'name' => 'delete_column', 'title' => 'Delete a column',
		'description' => 'Deletes a column of a data table and its values in every row (they cannot be brought back).',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'table' => $table,
		    'key' => [ 'type' => 'string', 'description' => 'The column\'s key' ],
		], 'required' => [ 'table', 'key' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ] ],
	    [ 'name' => 'list_workflows', 'title' => 'List workflows',
		'description' => 'The workflows of the project: id, name, status (draft / published), trigger, and whether run_workflow can start them (Manual trigger).',
		'inputSchema' => [ 'type' => 'object', 'properties' => (object)[] ], 'annotations' => $ro ],
	    [ 'name' => 'run_workflow', 'title' => 'Run a workflow',
		//the `queued` state
		'description' => 'Runs a workflow whose trigger is a Manual trigger and waits for it: its published version, else its draft. The variables given are its first variables. Returns the execution id, its state (end, error, sleep; queued: it ran longer than the request allows, the daemon finishes it: see get_execution), error and variables.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'workflow' => [ 'type' => 'string', 'description' => 'The workflow: its name or id (list_workflows)' ],
		    'variables' => [ 'type' => 'object', 'description' => '{ name: value }: variables the run starts with' ],
		], 'required' => [ 'workflow' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true ] ],
	    [ 'name' => 'get_execution', 'title' => 'Get an execution',
		'description' => 'A workflow execution: state, error, trigger, start / end time, variables and the last ' . self::MAX_LOG . ' log lines.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'id' => [ 'type' => 'string', 'description' => 'The execution id (run_workflow)' ],
		], 'required' => [ 'id' ] ], 'annotations' => $ro ],
	    [ 'name' => 'list_files', 'title' => 'List files',
		'description' => 'The files of the project (newest first): id, filename, size, type, created_at; optionally only names containing `search`.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'search' => [ 'type' => 'string' ],
		    'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ],
		] ], 'annotations' => $ro ],
	    [ 'name' => 'read_file', 'title' => 'Read a file',
		//PDF and Office documents, as their text
		'description' => 'The content of a text file of the project (UTF-8, at most ' . (self::MAX_FILE / 1024) . ' KB); of a PDF or an Office document (docx, xlsx, pptx, odt, ods, odp; at most '
		    . (\models\node\NodeAppAi::MAX_PDF / 1048576) . ' MB) its text.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'id' => [ 'type' => 'string', 'description' => 'The file id (list_files)' ],
		], 'required' => [ 'id' ] ], 'annotations' => $ro ],
	    //an image file, to look at
	    [ 'name' => 'read_image', 'title' => 'Look at an image',
		'description' => 'An image file of the project (PNG, JPEG, GIF, WebP; at most ' . (self::MAX_IMAGE / 1048576) . ' MB), given as an image to look at.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'id' => [ 'type' => 'string', 'description' => 'The file id (list_files)' ],
		], 'required' => [ 'id' ] ], 'annotations' => $ro ],
	    //building workflows (drafts; publishing stays with people, in the designer)
	    //CLD: 2026-12-21T12:00:00+02:00: in two levels: without types every type in short, with types those in full (all of them in full were ~240,000 characters)
	    [ 'name' => 'list_step_types', 'title' => 'List step types',
		'description' => 'The step types a workflow can use. Without `types`: every type in short (type = e.g. app::set, label, kind, group). '
		    . 'With `types` (at most ' . self::MAX_STEP_TYPES . ', only the ones you will use): those types in full, with their settings (key, type, required, default, choices; syntax: text = text with {{ expression }} parts, '
		    . 'reference = only {{ variable }} or {{ variable.field }}, value = one {{ expression }}, script = J code (the Code step: no {{ }}; assigning a name sets that workflow variable)), their outputs (labels, for connections) and the variables they provide. '
		    . 'A workflow has one trigger (kind trigger); a loop (container) runs the steps inside it (parent = the loop) once per item, starting at its inner step without an incoming connection. '
		    //the project variables
		    . 'Expressions also see the project variables as {{ vars.<name> }} (list_variables); no step may set a variable named vars.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'types' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'maxItems' => self::MAX_STEP_TYPES,
			'description' => 'The step types to get in full, e.g. [ "trigger::manual", "app::send-email" ]; leave it out for the short list of every type' ],
		] ], 'annotations' => $ro ],
	    [ 'name' => 'get_workflow', 'title' => 'Get a workflow',
		'description' => 'The draft of a workflow as steps [ { id, type, title, config, parent } ] and connections [ { from, to, output } ], with its connection problems.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'workflow' => [ 'type' => 'string', 'description' => 'The workflow: its name or id (list_workflows)' ],
		], 'required' => [ 'workflow' ] ], 'annotations' => $ro ],
	    [ 'name' => 'create_workflow', 'title' => 'Create a workflow',
		'description' => 'Creates a draft workflow (not published: a person publishes it). Steps: { id (your name for it), type (list_step_types), title, config { setting: value }, parent (a loop\'s id) }; '
		    . 'connections: { from, to, output (an output label such as true / false / otherwise / error, or a number; default 0) }. Positions are laid out automatically. '
		    . 'Wrong settings and connection problems are saved and returned in problems (a draft with errors cannot be published or run: fix them). Test a Manual-trigger draft with run_workflow.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'name' => [ 'type' => 'string', 'description' => 'The workflow name' ],
		] + \util\WorkflowSpec::schema(), 'required' => [ 'name', 'steps' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false ] ],
	    [ 'name' => 'update_workflow', 'title' => 'Update a workflow',
		'description' => 'Replaces the draft of a workflow: its steps and connections (both given: the whole new draft; get_workflow first), and/or its name. Steps keeping their id keep their place; '
		    . 'relayout = true lays out every step again. The published version runs unchanged until a person publishes. Wrong settings and connection problems are saved and returned in problems (a draft with errors cannot be published or run).',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'workflow' => [ 'type' => 'string', 'description' => 'The workflow: its name or id' ],
		    'name' => [ 'type' => 'string', 'description' => 'A new name' ],
		    'relayout' => [ 'type' => 'boolean', 'default' => false ],
		] + \util\WorkflowSpec::schema(), 'required' => [ 'workflow' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ] ],
	    //the knowledge bases
	    [ 'name' => 'list_knowledge_bases', 'title' => 'List knowledge bases',
		'description' => 'The knowledge bases of the project: id, name, description (what their documents are about), documents, chunks, state (ready; reindexing: not searchable meanwhile).',
		'inputSchema' => [ 'type' => 'object', 'properties' => (object)[] ], 'annotations' => $ro ],
	    [ 'name' => 'query_knowledge_base', 'title' => 'Search a knowledge base',
		'description' => 'Searches a knowledge base of the project by meaning and by words, and returns the passages that best match the query (best first): text, the document\'s title and key, page, '
		    . 'score (similarity, -1..1), match (both, meaning, words), meta. Ask a question or give keywords in the documents\' language; search again with other words when the passages do not answer.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'knowledge_base' => [ 'type' => 'string', 'description' => 'The knowledge base: its name or id (list_knowledge_bases)' ],
		    'query' => [ 'type' => 'string', 'description' => 'What to look for: a question or keywords' ],
		    'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PASSAGES, 'default' => 5, 'description' => 'How many passages' ],
		    'filter' => [ 'type' => 'object', 'description' => 'Optional: { meta name: value or a list of values } the passages must have, e.g. {"category": "hr"}' ],
		], 'required' => [ 'knowledge_base', 'query' ] ], 'annotations' => $ro ],
	    //a workflow's tests (util\agent\TestRuns)
	    [ 'name' => 'run_tests', 'title' => 'Run a workflow\'s tests',
		'description' => 'Runs all the test cases of a workflow on its saved draft, in the background, and waits for them: no step or tool that changes something runs, but the models are called (tokens are spent). Returns the run id, its state (passed, failed, stopped, error; queued, running: it takes longer than the request allows, see get_test_run), the totals and per case its result, answer and checks. One already running: that one.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'workflow' => [ 'type' => 'string', 'description' => 'The workflow: its name or id (list_workflows)' ],
		], 'required' => [ 'workflow' ] ], 'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true ] ],
	    [ 'name' => 'get_test_run', 'title' => 'Get a test run',
		'description' => 'A test run of a workflow as run_tests gives it, with what changed since the run before it; without id: the workflow\'s latest.',
		'inputSchema' => [ 'type' => 'object', 'properties' => [
		    'workflow' => [ 'type' => 'string', 'description' => 'The workflow: its name or id (list_workflows)' ],
		    'id' => [ 'type' => 'string', 'description' => 'The run id (run_tests)' ],
		], 'required' => [ 'workflow' ] ], 'annotations' => $ro ],
	    [ 'name' => 'list_variables', 'title' => 'List project variables',
		//they are the credentials of type Variable
		'description' => 'The variables of the project (credentials of type Variable): name, value, description.',
		'inputSchema' => [ 'type' => 'object', 'properties' => (object)[] ], 'annotations' => $ro ],
	];
    }


    //$wf with the steps / connections of $args (when given) as its draft, checked and saved (wrong step settings do not refuse the save: they are in `problems`); the answer:
    //{ id, name, url (the designer), status, problems }
    private static function saveSpec($wf, array $args, $relayout) {
	if (array_key_exists('steps', $args) || array_key_exists('connections', $args)) {
	    $wf->nodes = \util\WorkflowSpec::nodesFrom(self::listArg($args, 'steps'), self::listArg($args, 'connections'), is_array($wf->nodes) ? array_values($wf->nodes) : [], $relayout);
	}
	//validatesDraft: saved even with errors in the steps' settings (as the designer); they are returned in `problems`
	//and stop publishing / running; only the workflow's own rules refuse the save
	if (!$wf->validatesDraft()) {
	    $messages = [];
	    foreach((array)$wf->errors() as $list)
		foreach((array)$list as $m)
		    $messages[] = (string)$m;
	    throw new \ErrorException("not saved:\n- " . implode("\n- ", $messages ?: [ 'invalid workflow' ]));
	}
	//CLD: 2026-12-22T22:45:00Z: a new or renamed workflow: the open pages' sidebars show it (app.live: sidebar::changed; the Assistant, MCP and the AI steps have no page of their own to refresh)
	$listed = !$wf->exists() || array_key_exists('name', $wf->updated());
	$wf->save();
	if ($listed)
	    \util\Daemon::push('sidebar::changed', [ 'aid' => $wf->aid, 'project' => $wf->project ]);
	//the errors in the steps' settings, first (WorkflowSpec::problems has the connections only)
	$stepProblems = array_map(fn($i) => array_filter([ 'level' => $i['level'], 'step' => $i['node'] ?? null, 'message' => $i['message'] ], fn($v) => $v !== null), $wf->stepIssues);
	//absolute url from V::createAbsoluteUrl (app.env BASE_URL, always https://)
	return [ 'id' => (string)$wf->_id, 'name' => (string)$wf->name, 'url' => \V::app()->createAbsoluteUrl('/workflow/index', [ 'id' => $wf->_id ]),
	    'status' => (string)($wf->status ?: \models\Workflow::DRAFT), 'problems' => array_merge($stepProblems, \util\WorkflowSpec::problems($wf)) ];
    }

    //test run $run as the tools give it
    private static function testRun(array $run) {
	return \util\agent\TestRuns::summary($run) + [ 'cases' => array_values(array_map(fn($c) => array_intersect_key($c, array_flip([ 'name', 'state', 'error', 'answer', 'tokens', 'cost', 'checks', 'notes', 'execution' ])), (array)($run['cases'] ?? []))) ];
    }

    //CLD: 2026-12-26T23:30:00+02:00: the \ErrorException for what is not found or not allowed has the code 404 / 403 (the REST API's status: controllers\ApiController)
    //runs tool $name with $args on project $project as the current user; $asUser = false: for the AI steps (a workflow's own step: no web user; the workflow
    //decides, not a user's permissions): no permission checks, runs started as trigger `ai`, no audit entry (the execution log records them)
    public static function call($name, array $args, $project, $asUser = true) {
	$aid = $project->aid;
	$user = $asUser ? \V::app()->user : null;
	$om = \V::app()->om;

	switch($name) {
	    case 'list_tables':
		$list = [];
		//the tables shared with the project (with their project and what the project may do)
		foreach($om->find('DataTableDef', [ 'aid' => $aid ] + \models\datatable\DataTableDef::visibleInQuery($project->_id), [ 'sort' => [ 'name' => 1 ] ]) as $t) {
		    if (!self::allowed($asUser, 'DataTable::read', $t))
			continue;
		    //tableInfo (+ choices, points_to; shared with the structure tools)
		    $list[] = self::tableInfo($t) + ($t->isHome($project->_id) ? [] : [ 'shared_from' => (string)\V::app()->om->findById('Project', $t->project), 'access' => (string)($t->shareOf($project->_id)['access'] ?? '') ]);
		}
		return [ 'tables' => $list ];

	    case 'query_table':
		$t = self::table($args, $project, 'DataTable::readData', fn($permName, $o) => self::allowed($asUser, $permName, $o));
		$columns = $t->columns();
		$query = [ 'aid' => $aid ] + \util\Conditions::query(self::listArg($args, 'conditions'), (string)($args['match'] ?? 'all'), fn($name) => \models\datatable\DataTableRow::conditionField($columns, $name));
		$options = [ 'skip' => max(0, (int)($args['offset'] ?? 0)), 'limit' => max(1, min(self::MAX_ROWS, (int)($args['limit'] ?? 50))) ];
		$sortBy = trim((string)($args['sort_by'] ?? ''));
		if ($sortBy !== '') {
		    $key = $sortBy === 'id' ? '_id' : $sortBy;
		    if (!isset($columns[$sortBy]) && !in_array($key, [ '_id', 'created_at', 'updated_at' ], true))
			throw new \ErrorException("sort_by: the table has no column `{$sortBy}`");
		    $options['sort'] = [ $key => ($args['sort_dir'] ?? 'asc') === 'desc' ? -1 : 1 ];
		}
		$rows = [];
		foreach($om->find($t->iname, $query, $options) as $row)
		    $rows[] = $row->toValue();
		return [ 'rows' => $rows, 'count' => count($rows), 'total' => $om->count($t->iname, $query) ];

	    case 'insert_rows':
		$t = self::table($args, $project, 'DataTable::writeData', fn($permName, $o) => self::allowed($asUser, $permName, $o));
		$columns = $t->columns();
		$list = self::listArg($args, 'rows');
		if (!$list)
		    throw new \ErrorException('rows: give at least one row');
		if (count($list) > self::MAX_INSERT)
		    throw new \ErrorException('rows: at most ' . self::MAX_INSERT . ' rows at once');
		$models = [];
		foreach($list as $i => $item) {
		    $models[] = self::rowFrom($t, $columns, $item, null, 'row ' . ($i + 1) . ': ');
		}
		//the tier's limit of rows in a data table (util\Tiers): all of them, or none
		\util\Tiers::check($aid, 'datatable_records', count($models), $t->iname);
		$ids = [];
		foreach($models as $row) {
		    $row->save();
		    $ids[] = (string)$row->_id;
		}
		//CLD: 2026-12-27T12:00:00+02:00: here and below: a user's change starts the workflows with the Data table row trigger, an AI step's does not
		if ($asUser)
		    \util\RowEvents::of($t)?->saved($ids);
		return [ 'inserted' => count($ids), 'ids' => $ids ];

	    case 'update_row':
		$t = self::table($args, $project, 'DataTable::writeData', fn($permName, $o) => self::allowed($asUser, $permName, $o));
		$columns = $t->columns();
		$row = self::rowFrom($t, $columns, $args['values'] ?? null, self::rowById($t, $args['id'] ?? ''), 'values: ');
		$events = $asUser ? \util\RowEvents::of($t) : null;
		$events?->before([ '_id' => $row->_id ]);
		$row->save();
		$events?->saved([ $row->_id ]);
		return [ 'row' => $row->toValue() ];

	    case 'delete_row':
		$t = self::table($args, $project, 'DataTable::writeData', fn($permName, $o) => self::allowed($asUser, $permName, $o));
		$row = self::rowById($t, $args['id'] ?? '');
		$events = $asUser ? \util\RowEvents::of($t) : null;
		$events?->beforeDelete([ '_id' => $row->_id ]);
		$row->delete();
		$events?->deleted();
		return [ 'deleted' => 1 ];

	    //the structure of the data tables
	    case 'create_table':
		$proto = $om->create('DataTableDef', [ 'aid' => $aid, 'project' => $project->_id ]);
		if (!self::allowed($asUser, 'DataTable::create', $proto))
		    throw new \ErrorException('you may not create data tables in this project');
		$columns = self::listArg($args, 'columns');
		if (!$columns)
		    throw new \ErrorException('columns: give at least one column');
		if (count($columns) > self::MAX_COLUMNS)
		    throw new \ErrorException('columns: at most ' . self::MAX_COLUMNS . ' columns');
		//the tier's limit of data tables (util\Tiers)
		\util\Tiers::check($aid, 'datatables');
		//the next free internal name (as the data table pages)
		$n = $om->count('DataTableDef', [ 'aid' => $aid ]);
		do {
		    $iname = 'data-table-' . ++$n . '-' . $project->_id;
		} while ($om->count('DataTableDef', [ 'iname' => $iname ]) > 0);
		$t = $om->create('DataTableDef', [ 'aid' => $aid, 'name' => trim((string)($args['name'] ?? '')), 'iname' => $iname, 'project' => $project->_id ]);
		if (!$t->validates())
		    throw new \ErrorException('name: ' . self::messagesOf($t));
		$forms = [];
		foreach($columns as $i => $col) {
		    $form = self::columnForm($iname, $aid, $col, $project, 'columns[' . $i . ']: ');
		    foreach($forms as $other) {
			if ($other->key === $form->key)
			    throw new \ErrorException('columns[' . $i . "]: the key `{$form->key}` is used by another column");
		    }
		    $forms[] = $form;
		}
		$t->save();
		foreach($forms as $form)
		    \sys\fields\Field::create($form->data())->save();
		$om->registerDataTables();
		return [ 'table' => self::tableInfo($t) ];

	    case 'update_table':
		$t = self::table($args, $project, 'DataTable::update', fn($permName, $o) => self::allowed($asUser, $permName, $o));
		$t->name = trim((string)($args['name'] ?? ''));
		if (!$t->validates())
		    throw new \ErrorException('name: ' . self::messagesOf($t));
		$t->save();
		$om->registerDataTables();
		return [ 'table' => self::tableInfo($t) ];

	    case 'add_column':
		$t = self::table($args, $project, 'DataTable::update', fn($permName, $o) => self::allowed($asUser, $permName, $o));
		\sys\fields\Field::create(self::columnForm($t->iname, $aid, $args['column'] ?? null, $project, 'column: ')->data())->save();
		$om->registerDataTables();
		//CLD: 2026-12-06T12:00:00+02:00: the table's open pages load its columns again (views/datatable/manage.php: datatable::changed)
		\util\Daemon::push('datatable::changed', [ 'aid' => $t->aid ], [ 'table' => (string)$t->_id, 'columns' => true ]);
		return [ 'table' => self::tableInfo($t) ];

	    case 'update_column':
		$t = self::table($args, $project, 'DataTable::update', fn($permName, $o) => self::allowed($asUser, $permName, $o));
		$field = self::columnOf($t, $args['key'] ?? '');
		foreach([ 'type', 'points_to', 'new_key' ] as $locked) {
		    if (array_key_exists($locked, $args))
			throw new \ErrorException("{$locked}: a column's key, type and points_to cannot be changed (add a new column instead)");
		}
		$changes = array_intersect_key($args, [ 'label' => 1, 'required' => 1, 'choices' => 1 ]);
		if (!$changes)
		    throw new \ErrorException('give what to change: label, required or choices');
		if (array_key_exists('choices', $changes))
		    $changes['choices'] = self::choicesText($changes['choices'], 'choices: ');
		if (array_key_exists('required', $changes))
		    $changes['required'] = (bool)$changes['required'];
		//an existing column: key, type and target locked (FieldForm::afterAttachSchema), as the column designer
		$form = \models\datatable\FieldForm::create($field->data(), [ 'exists' => true ]);
		$form->assign($changes, true);
		if (!$form->validates())
		    throw new \ErrorException(self::messagesOf($form, true));
		$field->attachSchema();
		$field->assign($form->data());
		$field->save();
		$om->registerDataTables();
		//CLD: 2026-12-06T12:00:00+02:00: the table's open pages load its columns again (views/datatable/manage.php: datatable::changed)
		\util\Daemon::push('datatable::changed', [ 'aid' => $t->aid ], [ 'table' => (string)$t->_id, 'columns' => true ]);
		return [ 'table' => self::tableInfo($t) ];

	    case 'delete_column':
		$t = self::table($args, $project, 'DataTable::update', fn($permName, $o) => self::allowed($asUser, $permName, $o));
		$field = self::columnOf($t, $args['key'] ?? '');
		$key = (string)$field->key;
		$field->delete();
		//its values go from the rows (as the column designer)
		if ($om->isDefined($t->iname))
		    $om->updateMany($t->iname, [ 'aid' => $aid ], [ '$unset' => [ $key => '' ] ]);
		$om->registerDataTables();
		//CLD: 2026-12-06T12:00:00+02:00: the table's open pages load its columns again (views/datatable/manage.php: datatable::changed)
		\util\Daemon::push('datatable::changed', [ 'aid' => $t->aid ], [ 'table' => (string)$t->_id, 'columns' => true ]);
		return [ 'deleted' => $key, 'table' => self::tableInfo($t) ];

	    case 'list_workflows':
		$list = [];
		foreach($om->find('Workflow', [ 'aid' => $aid, 'project' => $project->_id ], [ 'sort' => [ 'name' => 1 ] ]) as $wf) {
		    if (!self::allowed($asUser, 'Workflow::read', $wf))
			continue;
		    //the published trigger (Workflow.live_trigger), else the draft's
		    $trigger = ($wf->status === \models\Workflow::PUBLISHED ? $wf->live_trigger : null) ?: $wf->trigger;
		    $list[] = [ 'id' => (string)$wf->_id, 'name' => (string)$wf->name, 'status' => (string)($wf->status ?: \models\Workflow::DRAFT),
			'trigger' => $trigger['fqname'] ?? null, 'runnable' => ($trigger['fqname'] ?? '') === 'trigger::manual' ];
		}
		return [ 'workflows' => $list ];

	    case 'run_workflow':
		$wf = self::findIn('Workflow', $args['workflow'] ?? '', $project, 'workflow');
		if (!self::allowed($asUser, 'Workflow::update', $wf))
		    throw new \ErrorException('you may not run this workflow');
		$live = $wf->liveCopy() ?: $wf;
		$trigger = $live->trigger;
		if (($trigger['fqname'] ?? '') !== 'trigger::manual')
		    throw new \ErrorException('only workflows with a Manual trigger can be run (this one starts by ' . ($trigger['fqname'] ?? 'nothing') . ')');
		//issues(): a draft may be saved with errors in the steps' settings
		if (array_filter($live->issues(), fn($i) => $i['level'] == 'error'))
		    throw new \ErrorException('the workflow has errors (steps\' settings or connections)');
		$vars = $args['variables'] ?? [];
		self::checkVariables($vars);
		if (self::$depth >= self::MAX_DEPTH)
		    throw new \ErrorException('workflows started from tools are nested too deep (at most ' . self::MAX_DEPTH . ')');
		//the caller waits for the result. Called by an AI step of a running execution (a daemon worker): run here, nested (waiting for another
		//worker could wait for ever when the account's are all busy); over MCP (a web request): queued for the daemon, waited for (WfExecution::waitFor, at most
		//WAIT_RESULT s)
		//CLD: 2026-11-30T23:45:00Z: run nested: its caller named (input.caller, not waited for: as an AI step's tool, util\agent\Tools::runWorkflow), so a crash of the
		//worker ends it with its caller and a daemon restart ends it for its caller to run the step again (WfExecution::endLost, DaemonCommand::continueInterrupted)
		$parent = \models\ExecutionLog::$execution;
		$caller = $parent ? [ 'caller' => [ 'execution' => (string)$parent->_id, 'wf' => (string)$parent->wf, 'wait' => false ] ] : [];
		$exe = \models\wf\WfExecution::startFor($live, $asUser ? 'mcp' : 'ai', [ 'user' => $user ? (string)$user->_id : null, 'vars' => $vars ] + $caller, (string)$trigger['wfid']);
		$exe->log(null, $asUser ? 'started by ' . (string)$user->name . ' over MCP' : 'started by an AI step');
		$exe->save();
		if ($asUser)
		    \models\AuditLog::record('workflow.run', $wf, 'execution ' . (string)$exe->_id . ' (MCP)');
		if (\models\ExecutionLog::$execution === null) {
		    $exe->queue();
		    $state = $exe->waitFor(\models\wf\WfExecution::WAIT_RESULT);
		} else {
		    self::$depth++;
		    try {
			$state = $exe->run();
		    } finally {
			self::$depth--;
		    }
		}
		//`queued`: still running, the daemon finishes it (get_execution)
		return [ 'execution' => (string)$exe->_id, 'state' => $state === 'queued' ? 'queued' : (string)$exe->state, 'error' => $exe->error ?: null,
		    'version' => $exe->version, 'variables' => $exe->value('variables') ?: [] ];

	    //building workflows (drafts)
	    //CLD: 2026-12-21T12:00:00+02:00: without types the short list; with types those in full, the unknown ones named
	    case 'list_step_types':
		if (!self::listArg($args, 'types'))
		    return [ 'step_types' => \util\WorkflowSpec::catalog() ];
		$only = array_values(array_unique(array_map('strval', $args['types'])));
		if (count($only) > self::MAX_STEP_TYPES)
		    throw new \ErrorException('types: at most ' . self::MAX_STEP_TYPES . ' types per call');
		$types = \util\WorkflowSpec::stepTypes($only);
		$unknown = array_values(array_diff($only, array_column($types, 'type')));
		return [ 'step_types' => $types ] + ($unknown ? [ 'unknown' => $unknown ] : []);

	    case 'get_workflow':
		$wf = self::findIn('Workflow', $args['workflow'] ?? '', $project, 'workflow');
		if (!self::allowed($asUser, 'Workflow::read', $wf))
		    throw new \ErrorException('you may not read this workflow');
		return \util\WorkflowSpec::toSpec($wf);

	    case 'create_workflow':
		$name = trim((string)($args['name'] ?? ''));
		if ($name === '')
		    throw new \ErrorException('name: give the workflow a name');
		$wf = $om->create('Workflow', [ 'aid' => $aid, 'project' => $project->_id, 'name' => mb_substr($name, 0, 100) ]);
		if (!self::allowed($asUser, 'Workflow::create', $wf))
		    throw new \ErrorException('you may not create workflows in this project');
		if (!self::listArg($args, 'steps'))
		    throw new \ErrorException('steps: give at least the trigger');
		return self::saveSpec($wf, $args + [ 'connections' => [] ], false);

	    case 'update_workflow':
		$wf = self::findIn('Workflow', $args['workflow'] ?? '', $project, 'workflow');
		if (!self::allowed($asUser, 'Workflow::update', $wf))
		    throw new \ErrorException('you may not change this workflow');
		if (array_key_exists('steps', $args) !== array_key_exists('connections', $args))
		    throw new \ErrorException('give both steps and connections (the whole new draft), or neither');
		if (isset($args['name'])) {
		    $name = trim((string)$args['name']);
		    if ($name === '')
			throw new \ErrorException('name: cannot be empty');
		    $wf->name = mb_substr($name, 0, 100);
		}
		return self::saveSpec($wf, $args, !empty($args['relayout']));

	    //a workflow's tests: over MCP the request waits for them as run_workflow does
	    case 'run_tests':
		$wf = self::findIn('Workflow', $args['workflow'] ?? '', $project, 'workflow');
		if (!self::allowed($asUser, 'Workflow::update', $wf))
		    throw new \ErrorException('you may not run this workflow\'s tests');
		[ $run, $new ] = \util\agent\TestRuns::start($wf, $user ? (string)$user->name . ' (MCP)' : 'MCP');
		if ($new && $asUser)
		    \models\AuditLog::record('workflow.test.run', $wf, 'test run ' . (string)$run['_id'] . ' (MCP)');
		$until = microtime(true) + \models\wf\WfExecution::WAIT_RESULT;
		while (in_array((string)$run['state'], \models\wf\WfTestRun::ACTIVE, true) && microtime(true) < $until) {
		    usleep(\models\wf\WfExecution::WAIT_POLL * 1000);
		    $run = \models\wf\WfTestRun::read((string)$run['_id'], $wf);
		}
		return self::testRun($run);

	    case 'get_test_run':
		$wf = self::findIn('Workflow', $args['workflow'] ?? '', $project, 'workflow');
		if (!self::allowed($asUser, 'Workflow::read', $wf))
		    throw new \ErrorException('you may not read this workflow');
		$id = trim((string)($args['id'] ?? ''));
		if ($id === '')
		    $id = (string)(\models\wf\WfTestRun::ofWorkflow($wf, 1)[0]['_id'] ?? '');
		$run = \models\wf\WfTestRun::read($id, $wf);
		if (!$run)
		    throw new \ErrorException($id === '' ? 'this workflow has no test runs' : "no test run `{$id}` of this workflow");
		return self::testRun($run) + [ 'changes' => \util\agent\TestRuns::diff($run, \models\wf\WfTestRun::previous($run)) ];

	    case 'get_execution':
		$id = (string)($args['id'] ?? '');
		$exe = \util\Validator::rule('oid', $id) ? $om->findOne('WfExecution', [ '_id' => $id, 'aid' => $aid, 'project' => $project->_id ]) : null;
		$wf = $exe ? $om->findOne('Workflow', [ '_id' => $exe->wf, 'aid' => $aid ]) : null;
		if (!$exe || !$wf || !self::allowed($asUser, 'Workflow::read', $wf))
			throw new \ErrorException("no execution `{$id}` in this project");
		$log = [];
		//CLD: 2026-12-12T12:00:00Z: the log's last lines (models\wf\WfExecutionMessage)
		foreach($exe->messages(self::MAX_LOG) as $line)
		    $log[] = [ 'ts' => \util\Format::date($line['ts'] ?? null, DATE_ATOM) ?: null, 'step' => $line['node'] ?? null, 'message' => (string)($line['message'] ?? '') ];
		return [ 'execution' => (string)$exe->_id, 'workflow' => (string)$wf->name, 'state' => (string)$exe->state, 'error' => $exe->error ?: null,
		    'trigger' => (string)$exe->trigger, 'version' => $exe->version, 'start_at' => $exe->value('start_at'),
		    'end_at' => $exe->value('end_at'), 'variables' => $exe->value('variables') ?: [], 'log' => $log ];

	    //the knowledge bases (KnowledgeBase::read)
	    case 'list_knowledge_bases':
		$list = [];
		foreach($om->find('KnowledgeBase', [ 'aid' => $aid, 'project' => $project->_id ], [ 'sort' => [ 'name' => 1 ] ]) as $kb) {
		    if (!self::allowed($asUser, 'KnowledgeBase::read', $kb))
			continue;
		    $list[] = [ 'id' => (string)$kb->_id, 'name' => (string)$kb->name, 'description' => (string)$kb->description, 'documents' => (int)$kb->documents,
			'chunks' => (int)$kb->chunks, 'state' => (string)($kb->state ?: 'ready') ];
		}
		return [ 'knowledge_bases' => $list ];

	    case 'query_knowledge_base':
		$kb = self::findIn('KnowledgeBase', $args['knowledge_base'] ?? '', $project, 'knowledge base');
		if (!self::allowed($asUser, 'KnowledgeBase::read', $kb))
		    throw new \ErrorException("you may not read knowledge base `{$kb->name}`");
		$query = trim((string)($args['query'] ?? ''));
		if ($query === '')
		    throw new \ErrorException('query: empty');
		$results = $kb->search($query, max(1, min(self::MAX_PASSAGES, (int)($args['limit'] ?? 5))), $args['filter'] ?? []);
		return [ 'knowledge_base' => (string)$kb->name, 'results' => $results, 'count' => count($results) ];

	    case 'list_files':
		$query = [ 'metadata.project' => $project->_id ];
		$search = trim((string)($args['search'] ?? ''));
		if ($search !== '')
		    $query['filename'] = new \MongoDB\BSON\Regex(preg_quote($search), 'i');
		$list = [];
		foreach($om->find('File', $query, [ 'sort' => [ '_id' => -1 ], 'limit' => max(1, min(200, (int)($args['limit'] ?? 50))) ]) as $f) {
		    if (($f->metadata['aid'] ?? $f->aid) != $aid || !self::allowed($asUser, 'File::read', $f))
			continue;
		    $list[] = [ 'id' => (string)$f->_id, 'filename' => (string)$f->filename, 'size' => (int)$f->length, 'type' => (string)$f->type,
			'created_at' => $f->value('created_at') ];
		}
		return [ 'files' => $list ];

	    case 'read_file':
		$id = (string)($args['id'] ?? '');
		$f = \util\Validator::rule('oid', $id) ? $om->findOne('File', [ '_id' => $id, 'metadata.project' => $project->_id ]) : null;
		if (!$f || ($f->metadata['aid'] ?? $f->aid) != $aid || !self::allowed($asUser, 'File::read', $f))
		    throw new \ErrorException("no file `{$id}` in this project");
		//a PDF or an Office document: its text (models\node\NodeAppAi::fileText: its own size limit)
		if ($f->extension() === 'pdf' || \util\OfficeText::isSupported($f->extension()))
		    return [ 'id' => (string)$f->_id, 'filename' => (string)$f->filename, 'content' => \models\node\NodeAppAi::fileText($f) ];
		if ((int)$f->length > self::MAX_FILE)
		    throw new \ErrorException("`{$f->filename}` is too large to read here (" . (int)$f->length . ' bytes, at most ' . self::MAX_FILE . ')');
		$content = $f->getContents();
		if (!mb_check_encoding($content, 'UTF-8') || preg_match('/[\x00-\x08\x0E-\x1F]/', $content))
		    throw new \ErrorException("`{$f->filename}` is not a text file");
		return [ 'id' => (string)$f->_id, 'filename' => (string)$f->filename, 'content' => $content ];

	    //the image itself goes as image content (IMAGES)
	    case 'read_image':
		$id = (string)($args['id'] ?? '');
		$f = \util\Validator::rule('oid', $id) ? $om->findOne('File', [ '_id' => $id, 'metadata.project' => $project->_id ]) : null;
		if (!$f || ($f->metadata['aid'] ?? $f->aid) != $aid || !self::allowed($asUser, 'File::read', $f))
		    throw new \ErrorException("no file `{$id}` in this project");
		return [ 'id' => (string)$f->_id, 'filename' => (string)$f->filename, self::IMAGES => [ \models\node\NodeAppAi::fileImage($f) ] ];

	    case 'list_variables':
		$list = [];
		//the credentials of type Variable, with Credential::read
		foreach($om->find('CredentialVariable', [ 'aid' => $aid, 'project' => $project->_id ], [ 'sort' => [ 'name' => 1 ] ]) as $v) {
		    if (self::allowed($asUser, 'Credential::read', $v))
			$list[] = [ 'name' => (string)$v->name, 'value' => $v->value, 'description' => (string)$v->description ];
		}
		return [ 'variables' => $list ];
	}
	throw new \ErrorException("unknown tool `{$name}`");
    }

    //the first variables of a run ($vars: { name: value }) checked; \ErrorException for a wrong name
    public static function checkVariables($vars) {
	if (!is_array($vars) || ($vars && array_is_list($vars)))
	    throw new \ErrorException('variables: an object { name: value }');
	foreach(array_keys($vars) as $v) {
	    if (!\util\Validator::isIdentifier((string)$v))
		throw new \ErrorException("variables: `{$v}` is not a valid name");
	    //the project variables' name
	    if ((string)$v === \models\credential\CredentialVariable::EXPRESSION_NAME)
		throw new \ErrorException('variables: `' . \models\credential\CredentialVariable::EXPRESSION_NAME . '` is the name of the project variables');
	}
    }

    //whether the call may use object $o with permission $permName: always without a user ($asUser false: an AI step, the workflow's own)
    private static function allowed($asUser, $permName, $o) {
	return !$asUser || \V::app()->user->can($permName, [ 'object' => $o ]);
    }

    //the data table named / with the id in $args['table'], if the user has $permName on it (fn($permName, $o) => self::allowed($asUser, $permName, $o), see call())
    private static function table(array $args, $project, $permName, \Closure $can) {
	//not of the project: one shared with it (by id, or its name when no table of the project has it); what the share's level does not give is refused also for an AI step ($can passes)
	try {
	    $t = self::findIn('DataTableDef', $args['table'] ?? '', $project, 'table');
	} catch (\ErrorException $e) {
	    $ref = trim((string)($args['table'] ?? ''));
	    $query = [ 'aid' => $project->aid, 'shares.project' => $project->_id ] + (\util\Validator::rule('oid', $ref) ? [ '_id' => $ref ] : [ 'name' => $ref ]);
	    $t = $ref === '' ? null : \V::app()->om->findOne('DataTableDef', $query);
	    if (!$t)
		throw $e;
	}
	if (!$can($permName, $t) || !$t->shareAllows($project->_id, $permName))
	    //DataTable::update: its structure
	    throw new \ErrorException('you may not ' . match($permName) { 'DataTable::readData' => "read the rows of table `{$t->name}`", 'DataTable::update' => "change table `{$t->name}`",
		default => "change the rows of table `{$t->name}`" }, 403);
	return $t;
    }

    //object $objectName of the project by id or name; \ErrorException naming $what when there is none
    private static function findIn($objectName, $ref, $project, $what) {
	$ref = trim((string)$ref);
	$query = [ 'aid' => $project->aid, 'project' => $project->_id ];
	$query += \util\Validator::rule('oid', $ref) ? [ '_id' => $ref ] : [ 'name' => $ref ];
	$o = $ref === '' ? null : \V::app()->om->findOne($objectName, $query);
	if (!$o)
	    throw new \ErrorException("no {$what} `{$ref}` in this project", 404);
	return $o;
    }

    //row $id of table $t
    private static function rowById($t, $id) {
	$id = trim((string)$id);
	$row = \util\Validator::rule('oid', $id) ? \V::app()->om->findOne($t->iname, [ '_id' => $id, 'aid' => $t->aid ]) : null;
	if (!$row)
	    throw new \ErrorException("no row `{$id}` in table `{$t->name}`", 404);
	return $row;
    }

    //$row (a new row when null) with the values of object $item, checked against the column rules
    private static function rowFrom($t, array $columns, $item, $row, $prefix) {
	if (!is_array($item) || ($item && array_is_list($item)))
	    throw new \ErrorException($prefix . 'an object { column: value }');
	foreach(array_keys($item) as $c) {
	    if (!isset($columns[$c]))
		throw new \ErrorException($prefix . "the table has no column `{$c}`");
	}
	$row = $row ?: \V::app()->om->create($t->iname, [ 'aid' => $t->aid ]);
	$row->assignValues($item, $prefix);
	return $row;
    }

    //a data table as list_tables gives it: { id, name, columns: [ { key, label, type, required, choices (select), points_to (object) } ] }
    private static function tableInfo($t) {
	$columns = [];
	foreach($t->columns() as $key => $f) {
	    $c = [ 'key' => $key, 'label' => (string)$f->label, 'type' => (string)$f->type, 'required' => !empty($f->required) ];
	    if ($f->type === 'select')
		$c['choices'] = array_values(array_map('strval', array_keys($f->choicesToArray())));
	    if ($f->type === 'object') {
		$target = \V::app()->om->findOne('DataTableDef', [ 'iname' => (string)$f->object, 'aid' => $t->aid ]);
		$c['points_to'] = $target ? (string)$target->name : (string)$f->object;
	    }
	    $columns[] = $c;
	}
	return [ 'id' => (string)$t->_id, 'name' => (string)$t->name, 'columns' => $columns ];
    }

    //the column `key` of table $t (its Field)
    private static function columnOf($t, $key) {
	$key = trim((string)$key);
	$field = $key === '' ? null : \V::app()->om->findOne('Field', [ 'objectName' => $t->iname, 'key' => $key ]);
	if (!$field)
	    throw new \ErrorException("table `{$t->name}` has no column `{$key}`");
	return $field;
    }

    //a new column of table $iname from $col ({ key, label, type, required, choices, points_to }), checked by the column designer's rules (models\datatable\FieldForm):
    //the form, ready to save (Field::create($form->data())); \ErrorException starting with $prefix when refused
    private static function columnForm($iname, $aid, $col, $project, $prefix) {
	if (!is_array($col) || ($col && array_is_list($col)))
	    throw new \ErrorException($prefix . 'an object { key, label, type, required, choices, points_to }');
	foreach(array_keys($col) as $k) {
	    if (!in_array($k, [ 'key', 'label', 'type', 'required', 'choices', 'points_to' ], true))
		throw new \ErrorException($prefix . "unknown setting `{$k}` (key, label, type, required, choices, points_to)");
	}
	$key = trim((string)($col['key'] ?? ''));
	if (in_array($key, self::KEYS_TAKEN, true))
	    throw new \ErrorException($prefix . "the key `{$key}` is taken (the row id)");
	$type = (string)($col['type'] ?? 'text');
	$values = [ 'key' => $key, 'label' => trim((string)($col['label'] ?? '')) ?: $key, 'type' => $type, 'required' => !empty($col['required']) ];
	if ($type === 'select' || array_key_exists('choices', $col))
	    $values['choices'] = self::choicesText($col['choices'] ?? [], $prefix . 'choices: ');
	if ($type === 'object' || array_key_exists('points_to', $col))
	    $values['object'] = self::linkTarget($col['points_to'] ?? '', $project, $prefix);
	$form = \models\datatable\FieldForm::create([ 'objectName' => $iname, 'aid' => $aid ]);
	$form->assign($values, true);
	if (!$form->validates())
	    throw new \ErrorException($prefix . self::messagesOf($form, true));
	return $form;
    }

    //choices as the column keeps them: one per line (a list, or text with one per line)
    private static function choicesText($choices, $prefix) {
	if (is_string($choices))
	    $choices = preg_split('/\R/', $choices);
	if (!is_array($choices))
	    throw new \ErrorException($prefix . 'a list of values');
	$list = [];
	foreach($choices as $c) {
	    if (is_array($c) || is_object($c))
		throw new \ErrorException($prefix . 'values as text');
	    $c = trim(str_replace([ "\r", "\n" ], ' ', (string)$c));
	    if ($c !== '' && !in_array($c, $list, true))
		$list[] = $c;
	}
	return implode("\n", $list);
    }

    //the objects (besides the data tables) a column may point to: [ objectName => label ]
    private static function linkTargets() {
	$om = \V::app()->om;
	$targets = [];
	foreach($om->getSelectableObjects() as $name => $label) {
	    $def = $om->getObjectDef($name);
	    if (empty($def['_id']))
		$targets[$name] = $label;
	}
	return $targets;
    }

    //what an object column points to: a data table of the project (name or id: its internal name), or one of linkTargets(); '' when not given (FieldForm refuses it)
    private static function linkTarget($ref, $project, $prefix) {
	$ref = trim((string)$ref);
	if ($ref === '')
	    return '';
	if (isset(self::linkTargets()[$ref]))
	    return $ref;
	$query = [ 'aid' => $project->aid, 'project' => $project->_id ];
	$query += \util\Validator::rule('oid', $ref) ? [ '_id' => $ref ] : [ 'name' => $ref ];
	$t = \V::app()->om->findOne('DataTableDef', $query);
	if (!$t)
	    throw new \ErrorException($prefix . "points_to: no data table `{$ref}` in this project" . (self::linkTargets() ? ' (or one of: ' . implode(', ', array_keys(self::linkTargets())) . ')' : ''));
	return (string)$t->iname;
    }

    //the validation messages of $model in one line ($labels: "<field label>: <message>")
    private static function messagesOf($model, $labels = false) {
	$messages = [];
	foreach((array)$model->errors() as $key => $list) {
	    foreach((array)$list as $m)
		$messages[] = ($labels && isset($model->schema[$key]) ? (string)$model->schema[$key]->label . ': ' : '') . (string)$m;
	}
	return implode('; ', $messages ?: [ 'refused' ]);
    }

    //$args[$key] as a list (missing: empty)
    private static function listArg(array $args, $key) {
	$v = $args[$key] ?? [];
	if (!is_array($v) || ($v && !array_is_list($v)))
	    throw new \ErrorException("{$key}: a list");
	return $v;
    }

    //a tool result split: [ the result without its images, the images: [ [ mimeType, data ] ] ]
    public static function images(array $result) {
	$images = (array)($result[self::IMAGES] ?? []);
	unset($result[self::IMAGES]);
	return [ $result, $images ];
    }
}
