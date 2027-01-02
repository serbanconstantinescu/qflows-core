<?php

namespace controllers;

class DatatableController extends \sys\SignedInController {

    use DataTrait;

    protected function _init() {
	parent::_init();

	$this->project = $this->currentProjectOrError();
    }

    public function list($req, $resp) {
	if (!\V::app()->user->can('DataTable::list'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	//?shared=1: the tables other projects share with this one, those the user may read (the page's second list)
	$def = \models\datatable\DataTableDef::class;

	if (!empty($req->query['data']) && !empty($req->query['shared'])) {
	    $data = [];
	    foreach($this->sharedHere() as $t) {
		$level = (string)($t->shareOf($this->project->_id)['access'] ?? '');
		$data[] = [
		    '_id' => (string)$t->_id,
		    'name' => $t->name,
		    'project' => (string)\V::app()->om->findById('Project', $t->project),
		    'access' => $t::SHARE_LEVELS[$level] ?? $level,
		    'rows' => \V::app()->om->count($t->iname, [ 'aid' => $t->aid ]),
		];
	    }
	    $resp->sendJSON([ 'nRecords' => count($data), 'data' => $data ]);
	}

	if (!empty($req->query['data'])) {
	    //populate manually
	    $query = [
		'project' => $this->project->_id,
	    ];
	    $response = [
		'nRecords' => \V::app()->om->count('DataTableDef', $query),
		'data' => [],
	    ];

	    //CLD: 2026-11-21T11:00:00+02:00: `shares`: the names of the projects it is shared with; `confirm`: Delete's question (HTML, escaped: the confirmation shows it as HTML)
	    //with the rows and the workflows of the project whose steps use the table (util\Transfer::references, as Move's warning)
	    $projectNames = [];
	    foreach(\V::app()->om->find('Project', []) as $p)
		$projectNames[(string)$p->_id] = (string)$p->name;
	    $workflows = iterator_to_array(\V::app()->om->find('Workflow', [ 'project' => $this->project->_id ], [ 'sort' => [ 'name' => 1 ] ]), false);
	    $tables = \V::app()->om->find('DataTableDef', $query);
	    foreach($tables as $t) {
		$rows = \V::app()->om->count($t->iname);
		$users = array_map(fn($wf) => (string)$wf->name, array_filter($workflows, fn($wf) => \util\Transfer::references($wf, $t->_id)));
		$response['data'][] = [
		    '_id' => (string)$t->_id,
		    'name' => $t->name,
		    'rows' => $rows,
		    'cols' => \V::app()->om->count('Field', [ 'objectName' => $t->iname ]),
		    'shares' => implode(', ', array_map(fn($s) => $projectNames[(string)$s['project']] ?? '?', (array)$t->shares)),
		    'created_at' => $t->schema['created_at']->display(),
		    'confirm' => \V::app()->html->escape('Delete the data table ' . $t->name . ' and its ' . $rows . ' row' . ($rows == 1 ? '' : 's') . '?'
			. ($users ? ' These workflows use it: ' . implode(', ', $users) . '.' : '')),
		];
	    }

	    $resp->sendJSON($response);
	}

	$sharedCount = count($this->sharedHere());
	$canShare = !$this->project->personal && \V::app()->user->can('DataTable::share');
	$this->render('list', compact('sharedCount', 'canShare'));
    }

    //the data tables other projects share with the current one that the user may read, by name
    private function sharedHere() {
	return array_filter(iterator_to_array(\V::app()->om->find('DataTableDef', [ 'shares.project' => $this->project->_id ], [ 'sort' => [ 'name' => 1 ] ]), false),
	    fn($t) => \V::app()->user->can('DataTable::readData', [ 'object' => $t ]));
    }

    //CLD: 2026-11-21T11:00:00+02:00: GET: the name dialog (form, a free name suggested); POST `name`: the table is made, with a first column Name, and opened
    public function create($req, $resp) {
	if (!\V::app()->user->can('DataTable::create'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	//the tier's limit of data tables (util\Tiers)
	try {
	    \util\Tiers::check($this->account, 'datatables');
	} catch (\util\LimitException $e) {
	    $this->addToast('danger', \V::t('Limit reached'), $e->getMessage());
	    $this->redirect(\V::app()->createUrl('/datatable/list'));
	    return;
	}
	//a free internal name (as util\Transfer's import); the suggested name: data_table, data_table_2... the first not used in the project
	$n = \V::app()->om->count('DataTableDef');
	do {
	    $iname = 'data-table-' . ++$n . '-' . $this->project->_id;
	} while (\V::app()->om->count('DataTableDef', [ 'iname' => $iname ]) > 0);
	$name = 'data_table';
	for ($k = 2; \V::app()->om->count('DataTableDef', [ 'project' => $this->project->_id, 'name' => $name ]) > 0; $k++)
	    $name = 'data_table_' . $k;
	$dt = \V::app()->om->create('DataTableDef', [
	    'aid' => $this->account->_id,
	    'name' => $req->is('post') ? trim((string)($req->data['name'] ?? '')) : $name,
	    'iname' => $iname,
	    'project' => $this->project->_id,
	]);
	if (!$req->is('post') || !$dt->validates())
	    return $this->render('form', compact('dt'));

	$dt->save();

	//create a field
	//deletable from the grid like the columns made in the designer (Field defaults perm:delete to nobody)
	$f = \sys\fields\Field::create([
	    'type' => 'text',
	    'aid' => $this->account->_id,
	    'key' => 'name',
	    'label' => 'Name',
	    'objectName' => $dt->iname,
	    'perm:delete' => 'everybody',
	]);
	$f->save();

	$this->addToast('success', \V::t('OK'), \V::t('Datatable created!'));
	$this->redirect(\V::app()->createUrl('/datatable/manage', [ 'id' => $dt->_id ]));
    }

    //import a CSV / Excel (.xlsx) file as a new data table (DataTable::create). Steps (one dialog): upload (GET: the file form; POST with `file`),
    //preview (the guessed columns: header row or not, name, key, type, which to import; first rows; another sheet / header choice posts `step=preview`
    //again), import (POST `step=import`: the table, its columns and rows are created; values a column cannot read are left empty, rows that fail
    //the column rules are skipped; one audit entry `datatable.import`). The uploaded file: keepUpload
    public function import($req, $resp) {
	if (!\V::app()->user->can('DataTable::create'))
	    \V::app()->error(403, \V::t('Unauthorized'));

	$dir = $this->importDir();

	if (!$req->is('post')) {
	    $this->render('import_upload', [ 'error' => null ]);
	    return;
	}
	//the tier's limit of data tables (util\Tiers), before the file is uploaded
	try {
	    \util\Tiers::check($this->account, 'datatables');
	} catch (\util\LimitException $e) {
	    $this->render('import_upload', [ 'error' => $e->getMessage() ]);
	    return;
	}

	$data = is_array($req->data) ? $req->data : [];
	$step = (string)($data['step'] ?? '');

	//upload: keep the file, then the preview
	if ($step === '') {
	    $error = null;
	    $token = $this->keepUpload($req->files['file'] ?? null, $error);
	    if ($token === null) {
		$this->render('import_upload', compact('error'));
		return;
	    }
	    $data = [ 'token' => $token ];
	    $step = 'preview';
	}

	//the uploaded file of this user, read
	$token = (string)($data['token'] ?? '');
	$meta = $this->keptUpload($token);
	$error = null;
	$read = $meta ? $this->readUpload($token, $meta, $data, $error) : null;
	if ($read === null) {
	    $this->render('import_upload', [ 'error' => $error ?? 'The uploaded file is no longer available: upload it again' ]);
	    return;
	}
	[ $sheets, $sheet, $rows ] = $read;

	//header: guessed when the sheet is shown first, else as chosen
	$header = isset($data['header_set']) && ($data['sheet_shown'] ?? null) === $sheet ? !empty($data['header']) : \util\TableImport::hasHeader($rows);
	$guessed = \util\TableImport::guess($rows, $header);
	$dataRows = $header ? array_slice($rows, 1) : $rows;
	$name = trim((string)($data['name'] ?? ''));
	//from the file name, as a table name may be (letters, digits, underscore)
	if ($name === '')
	    $name = \util\TableImport::keyFor(pathinfo($meta['name'], PATHINFO_FILENAME), 0, []);

	//the columns as posted (import, or a preview that keeps them: same sheet and header), else as guessed
	$columns = $guessed;
	$posted = is_array($data['cols'] ?? null) ? $data['cols'] : null;
	if ($step === 'import' && $posted !== null) {
	    foreach($columns as $i => &$col) {
		$p = is_array($posted[$i] ?? null) ? $posted[$i] : [];
		$col['on'] = !empty($p['on']);
		$col['label'] = trim((string)($p['label'] ?? $col['label']));
		$col['key'] = trim((string)($p['key'] ?? $col['key']));
		if (($p['type'] ?? $col['type']) !== $col['type']) {
		    $col['type'] = (string)$p['type'];
		    $col['format'] = \util\TableImport::formatFor(array_column($dataRows, $i), $col['type']);
		}
	    }
	    unset($col);
	} else {
	    foreach($columns as &$col)
		$col['on'] = true;
	    unset($col);
	}

	$errors = [];
	if ($step === 'import') {
	    //the uploaded file is removed by importTable (its redirect ends the request)
	    $errors = $this->importTable($meta, $name, $columns, $dataRows, $header ? 2 : 1, [ "{$dir}/{$token}.{$meta['ext']}", "{$dir}/{$token}.json" ]);
	    if ($errors === null)
		return;
	}

	$types = \V::app()->om->getFieldTypes();
	unset($types['object']);
	$this->render('import_preview', compact('meta', 'token', 'sheets', 'sheet', 'header', 'name', 'columns', 'dataRows', 'types', 'errors'));
    }

    //CLD: 2026-11-21T13:00:00+02:00: the uploads of both imports (a new table: import; rows into a table: import_rows) wait in tmp/import/<token>.<ext> + <token>.json
    //(account, user, name, ext) until imported; files older than a day are removed. The folder, made when missing
    private function importDir() {
	$dir = BASE . '/tmp/import';
	if (!is_dir($dir))
	    mkdir($dir, 0700, true);
	foreach(glob($dir . '/*') ?: [] as $old) {
	    if (filemtime($old) < time() - 86400)
		@unlink($old);
	}
	return $dir;
    }

    //keeps uploaded $file (a $req->files entry) or pasted text ($text: tab-separated, as a spreadsheet copies rows); its token, or null with $error
    private function keepUpload($file, &$error, $text = null) {
	$dir = $this->importDir();
	$meta = [ 'aid' => (string)$this->account->_id, 'user' => (string)\V::app()->user->_id ];
	$token = bin2hex(random_bytes(16));
	if ($text !== null) {
	    if (strlen($text) > \util\SpreadsheetReader::MAX_BYTES) {
		$error = 'The pasted text is larger than ' . \util\Format::bytes(\util\SpreadsheetReader::MAX_BYTES);
		return null;
	    }
	    file_put_contents("{$dir}/{$token}.tsv", $text);
	    file_put_contents("{$dir}/{$token}.json", \util\JSON::encode($meta + [ 'name' => 'the pasted rows', 'ext' => 'tsv', 'pasted' => true ]));
	    return $token;
	}

	$ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
	if (empty($file) || ($file['error'] ?? 1) == UPLOAD_ERR_NO_FILE)
	    $error = 'Choose a file';
	elseif ($file['error'] > 0)
	    $error = 'The file could not be uploaded';
	elseif ($file['size'] > \util\SpreadsheetReader::MAX_BYTES)
	    //util\Format::bytes
	    $error = 'The file is larger than ' . \util\Format::bytes(\util\SpreadsheetReader::MAX_BYTES);
	elseif ($ext === 'xls')
	    $error = 'Old Excel files (.xls) cannot be read: save the file as .xlsx or CSV';
	elseif (!isset(\util\SpreadsheetReader::TYPES[$ext]))
	    $error = 'Choose a CSV or Excel (.xlsx) file';
	if ($error !== null)
	    return null;

	move_uploaded_file($file['tmp_name'], "{$dir}/{$token}.{$ext}");
	file_put_contents("{$dir}/{$token}.json", \util\JSON::encode($meta + [ 'name' => (string)$file['name'], 'ext' => $ext ]));
	return $token;
    }

    //the kept upload $token of this user (its meta), or null
    private function keptUpload($token) {
	$dir = $this->importDir();
	$meta = \util\Validator::rule('hex', (string)$token, 'any', [ 'length' => 32 ]) && is_file("{$dir}/{$token}.json") ? json_decode(file_get_contents("{$dir}/{$token}.json"), true) : null;
	if (empty($meta) || $meta['aid'] !== (string)$this->account->_id || $meta['user'] !== (string)\V::app()->user->_id || !is_file("{$dir}/{$token}.{$meta['ext']}"))
	    return null;
	return $meta;
    }

    //the kept upload read: [ sheets, the sheet chosen in $data (default the first), its rows ], or null with $error
    private function readUpload($token, array $meta, array $data, &$error) {
	try {
	    $reader = new \util\SpreadsheetReader($this->importDir() . "/{$token}.{$meta['ext']}", $meta['ext']);
	    $sheets = $reader->sheets();
	    $sheet = in_array($data['sheet'] ?? null, $sheets, true) ? $data['sheet'] : ($sheets[0] ?? null);
	    $rows = \util\TableImport::rows($reader, $sheet);
	} catch (\RuntimeException $e) {
	    $error = $e->getMessage();
	    return null;
	}
	if (empty($rows)) {
	    $error = (!empty($meta['pasted']) ? 'The pasted text has no data' : 'The file has no data') . ($sheet !== null ? " (sheet {$sheet})" : '');
	    return null;
	}
	return [ $sheets, $sheet, $rows ];
    }

    //creates the table, its columns and rows; null when done (toast + redirect to the table), else the errors [ 'name' | column index => [ messages ] ];
    //$firstRow: the file's row number of the first data row (skipped rows are reported by it); $files: the uploaded file's paths, removed once imported
    private function importTable(array $meta, $name, array $columns, array $dataRows, $firstRow, array $files) {
	$errors = [];

	//the table: the next free iname (as create())
	$n = \V::app()->om->count('DataTableDef');
	do {
	    $iname = 'data-table-' . ++$n . '-' . $this->project->_id;
	} while (\V::app()->om->count('DataTableDef', [ 'iname' => $iname ]) > 0);
	$dt = \V::app()->om->create('DataTableDef', [ 'aid' => $this->account->_id, 'name' => $name, 'iname' => $iname, 'project' => $this->project->_id ]);
	if (!$dt->validates())
	    $errors['name'] = array_merge(...array_values(array_map(fn($m) => (array)$m, (array)$dt->errors())));
	//the tier's limits (util\Tiers): one more table, and its rows (all the file's: some may be skipped)
	try {
	    \util\Tiers::check($this->account, 'datatables');
	    $limit = \util\Tiers::limit($this->account, 'datatable_records');
	    if ($limit !== null && count($dataRows) > $limit)
		//util\Format::plural
		throw new \util\LimitException(\util\Tiers::limitMessage($this->account, 'datatable_records') . ' The file has ' . \util\Format::plural(count($dataRows), 'row') . '.', 'datatable_records', $limit, 0);
	} catch (\util\LimitException $e) {
	    $errors['name'][] = $e->getMessage();
	}

	//the columns through the column form (models\datatable\FieldForm: key rules, types); select choices = the column's values
	$forms = [];
	$keys = [];
	foreach($columns as $i => $col) {
	    if (empty($col['on']))
		continue;
	    $values = [];
	    if ($col['type'] === 'select') {
		foreach(array_column($dataRows, $i) as $v) {
		    if (!\util\SpreadsheetReader::isBlank($v))
			$values[\util\TableImport::text($v)] = true;
		}
		if (count($values) > 100)
		    $errors[$i][] = 'Too many different values for a select (more than 100)';
	    }
	    $form = \models\datatable\FieldForm::create([ 'objectName' => $iname, 'aid' => $this->account->_id ]);
	    $form->assign([ 'label' => $col['label'], 'key' => $col['key'], 'type' => $col['type'], 'choices' => implode("\n", array_keys($values)) ], true);
	    if (!$form->validates()) {
		foreach((array)$form->errors() as $key => $messages) {
		    foreach((array)$messages as $m)
			$errors[$i][] = (string)$form->schema[$key]->label . ': ' . $m;
		}
	    }
	    if (isset($keys[$col['key']]))
		$errors[$i][] = 'Key: used by another column';
	    $keys[$col['key']] = true;
	    $forms[$i] = $form;
	}
	if (empty($forms))
	    $errors['name'][] = 'Choose at least one column to import';
	if ($errors)
	    return $errors;

	$dt->save();
	foreach($forms as $form)
	    \sys\fields\Field::create($form->data())->save();
	\V::app()->om->registerDataTables();

	//the rows: values the column cannot read are left empty; rows the column rules refuse are skipped
	//stored with om->insertMany in batches of 500
	$batch = [];
	$imported = 0;
	$unread = 0;
	$skipped = [];
	foreach($dataRows as $r => $raw) {
	    $values = [];
	    foreach($forms as $i => $form) {
		$col = $columns[$i];
		$v = \util\TableImport::normalize($raw[$i] ?? null, $col['type'], $col['format'] ?? null);
		if ($v === false && !in_array($col['type'], [ 'checkbox', 'switch' ], true)) {
		    $unread++;
		    $v = null;
		}
		if ($v !== null)
		    $values[$col['key']] = $v;
	    }
	    $row = \V::app()->om->create($iname, [ 'aid' => $this->account->_id ]);
	    $row->assign($values);
	    if (!$row->validates()) {
		$skipped[] = $r + $firstRow;
		continue;
	    }
	    $batch[] = $row;
	    if (count($batch) >= 500) {
		$imported += \V::app()->om->insertMany($iname, $batch);
		$batch = [];
	    }
	}
	if ($batch)
	    $imported += \V::app()->om->insertMany($iname, $batch);

	$details = "{$imported} rows from {$meta['name']}" . ($skipped ? ', ' . count($skipped) . ' skipped' : '') . ($unread ? ", {$unread} " . ($unread > 1 ? 'values' : 'value') . ' left empty' : '');
	\models\AuditLog::record('datatable.import', $dt, $details);
	foreach($files as $f)
	    @unlink($f);

	//CLD: 2026-12-20T14:00:00+02:00: the toast's parts translated whole (\V::tn); the audit entry above stays in English
	$parts = [ \V::tn('{:n} row imported', '{:n} rows imported', $imported) ];
	if ($skipped)
	    $parts[] = \V::tn('skipped (not valid): row {:rows}', 'skipped (not valid): rows {:rows}', count($skipped), [ 'rows' => implode(', ', array_slice($skipped, 0, 10)) . (count($skipped) > 10 ? '…' : '') ]);
	if ($unread)
	    $parts[] = \V::tn('{:n} value could not be read as the column type and was left empty', '{:n} values could not be read as the column type and were left empty', $unread);
	$message = implode('; ', $parts);
	$this->addToast($skipped || $unread ? 'warning' : 'success', \V::t('Imported'), $message);
	$this->redirect(\V::app()->createUrl('/datatable/manage', [ 'id' => $dt->_id ]));
	return null;
    }

    public function update($req, $resp) {
	//shared lookup + permission check
	$dt = $this->findTable('DataTable::update');

	if ($req->is('post')) {
	    //only the form's fields the user may update; `iname` is part of the data collection name and `project` must not move
	    $dt->assign($req->data, true);
	    if ($dt->validates()) {
		$dt->save();
		$this->addToast('success', \V::t('OK'), \V::t('Data Table saved!'));
		//CLD: 2026-11-21T11:00:00+02:00: `label`: the new name (escaped) for the table page's breadcrumb
		$this->addEvent('object::updated', [ 'object' => 'DataTableDef', 'oid' => (string)$dt->_id, 'label' => \V::app()->html->escape((string)$dt->name) ]);
		$this->sendEvents();
	    }
	}
	$this->render('form', compact('dt'));
    }

    public function delete($req, $resp) {
	//shared lookup + permission check
	$dt = $this->findTable('DataTable::delete');

	if ($req->is('post')) {
	    //not while it is shared: ending each share (the Share dialog) shows which workflows of the other project use it
	    if (!empty((array)$dt->shares)) {
		$this->addToast('error', \V::t('Not deleted'), \V::t('This table is shared with other projects: stop sharing it first'));
		$this->sendEvents();
	    }
	    $dt->delete();
	    $this->addToast('success', \V::t('OK'), \V::t('DataTable deleted!'));
	    $this->addEvent('object::deleted', [ 'object' => 'DataTableDef', 'oid' => null ]);
	    $this->sendEvents();
	}
    }

    //---------------------------------------------------------------------------------------------------------------
    //column designer: a column is a Field with objectName = the table's iname

    //the data table from `id`, within the current account, if the user has $permName on it (404/403 otherwise); columns are
    //the table's schema, so the column actions keep the DataTable::update default
    private function findTable($permName = 'DataTable::update') {
	$oid = $this->getOidOrError();

	$dt = \V::app()->om->findOne('DataTableDef', [ '_id' => $oid ]);
	if (empty($dt))
	    \V::app()->error(404, \V::t('Not found'));

	if (!\V::app()->user->can($permName, [ 'object' => $dt ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	return $dt;
    }

    //the column `key` of table $dt, or 404
    private function findColumnOrError($dt, $key) {
	$field = null;
	if (is_string($key) && $key !== '')
	    $field = \V::app()->om->findOne('Field', [ 'objectName' => $dt->iname, 'key' => $key ]);
	if (empty($field))
	    \V::app()->error(404, \V::t('Column not found'));
	return $field;
    }

    public function create_column($req, $resp) {
	$dt = $this->findTable();
	//FieldForm for this table; assign with permission check + the form's own validation rules
	$form = \models\datatable\FieldForm::create([ 'objectName' => $dt->iname, 'aid' => $this->account->_id ]);

	if ($req->is('post')) {
	    $form->assign(is_array($req->data) ? $req->data : [], true);

	    if ($form->validates()) {
		\sys\fields\Field::create($form->data())->save();

		$this->addToast('success', \V::t('OK'), \V::t('Column created!'));
		//CLD: 2026-12-06T12:00:00+02:00: the table's open pages load its columns again (views/datatable/manage.php: datatable::changed)
		\util\Daemon::push('datatable::changed', [ 'aid' => $dt->aid ], [ 'table' => (string)$dt->_id, 'columns' => true ]);
		$this->redirect(\V::app()->createUrl('/datatable/manage', [ 'id' => $dt->_id ]));
	    } else {
		\V::app()->log->debug('Column::errors: ' . print_r($form->errors(), true));
	    }
	}

	$this->render('column_form', compact('dt', 'form'));
    }

    public function update_column($req, $resp) {
	$dt = $this->findTable();
	$field = $this->findColumnOrError($dt, $req->query['key'] ?? null);

	//FieldForm::forField as an existing record: FieldForm::afterAttachSchema locks key/type/object, so assign(..., true) skips them; validates() runs the `update` rules
	$form = \models\datatable\FieldForm::create($field->data(), [ 'exists' => true ]);

	if ($req->is('post')) {
	    $form->assign(is_array($req->data) ? $req->data : [], true);

	    if ($form->validates()) {
		//fields are loaded without a schema (Field::_init: attachSchema false), so assign() skipped
		//every key and nothing was saved; attach it first
		$field->attachSchema();
		$field->assign($form->data());
		$field->save();

		$this->addToast('success', \V::t('OK'), \V::t('Column saved!'));
		//CLD: 2026-12-06T12:00:00+02:00: the table's open pages load its columns again (views/datatable/manage.php: datatable::changed)
		\util\Daemon::push('datatable::changed', [ 'aid' => $dt->aid ], [ 'table' => (string)$dt->_id, 'columns' => true ]);
		$this->redirect(\V::app()->createUrl('/datatable/manage', [ 'id' => $dt->_id ]));
	    }
	}

	$this->render('column_form', compact('dt', 'form', 'field'));
    }

    public function delete_column($req, $resp) {
	$dt = $this->findTable();
	$field = $this->findColumnOrError($dt, $req->query['key'] ?? null);

	if (!$req->is('post'))
	    \V::app()->error(400, \V::t('malformed request: POST required'));

	$key = $field->key;
	$field->delete();

	//remove the column's values from the rows
	//through ObjectManager (om->updateMany)
	if (\V::app()->om->isDefined($dt->iname))
	    \V::app()->om->updateMany($dt->iname, [], [ '$unset' => [ $key => '' ] ]);

	$this->addToast('success', \V::t('OK'), \V::t('Column deleted!'));
	//CLD: 2026-12-06T12:00:00+02:00: the table's open pages load its columns again (views/datatable/manage.php: datatable::changed)
	\util\Daemon::push('datatable::changed', [ 'aid' => $dt->aid ], [ 'table' => (string)$dt->_id, 'columns' => true ]);
	$this->redirect(\V::app()->createUrl('/datatable/manage', [ 'id' => $dt->_id ]));
    }

    //---------------------------------------------------------------------------------------------------------------
    //row editing: a row is an object of the table's iname (collection "<hostname>-<iname>"); DataTable::writeData required

    //the row `row` (query) of table $dt within the current account, or 400/404
    private function findRowOrError($dt) {
	$rowId = $this->getOidParam('row');
	if (empty($rowId))
	    \V::app()->error(400, \V::t('malformed request: row missing'));

	$row = \V::app()->om->findOne($dt->iname, [ '_id' => $rowId ]);
	if (empty($row))
	    \V::app()->error(404, \V::t('Row not found'));
	return $row;
    }

    public function create_row($req, $resp) {
	$dt = $this->findTable('DataTable::writeData');
	$row = \V::app()->om->create($dt->iname, [ 'aid' => $this->account->_id ]);

	if ($req->is('post')) {
	    $row->assign($req->data, true);
	    //the tier's limit of rows in a data table (util\Tiers)
	    $over = null;
	    try {
		\util\Tiers::check($this->account, 'datatable_records', 1, $dt->iname);
	    } catch (\util\LimitException $e) {
		$over = $e->getMessage();
		$this->addToast('danger', \V::t('Limit reached'), $over);
	    }
	    if ($over === null && $row->validates()) {
		$row->save();
		//CLD: 2026-12-27T12:00:00+02:00: here and below: a person's change starts the workflows with the Data table row trigger (util\RowEvents)
		\util\RowEvents::of($dt)?->saved([ $row->_id ]);
		$this->addToast('success', \V::t('OK'), \V::t('Row added!'));
		$this->addEvent('object::created', [ 'object' => $dt->iname, 'oid' => (string)$row->_id ]);
		$this->sendEvents();
	    }
	}
	$this->render('row_form', compact('dt', 'row'));
    }

    //the objects an object column can point to, searched as the user types (row form select with more than Field_object::CHOICES_MAX
    //targets; app.SelectPlus ajax): ?id=<table>&key=<column>&q=<text>&page=<n> -> { results: [ {id, text} ], pagination: { more } }. DataTable::writeData
    //on the table; a data table as target also needs DataTable::readData on it
    public function object_choices($req, $resp) {
	$dt = $this->findTable('DataTable::writeData');
	$row = \V::app()->om->create($dt->iname, [ 'aid' => $this->account->_id ]);
	$field = $row->schema[(string)($req->query['key'] ?? '')] ?? null;
	if (empty($field) || $field->type !== 'object')
	    \V::app()->error(404, \V::t('Column not found'));

	//CLD: 2026-12-05T14:00:00+02:00: a row of a data table as target: its table decides (DataTableRow::checkAccess)
	$target = \V::app()->om->getObjectDef((string)$field->object) ? \V::app()->om->create((string)$field->object, []) : null;
	if ($target instanceof \models\datatable\DataTableRow && !\V::app()->user->can('DataTable::readData', [ 'object' => $target ]))
	    \V::app()->error(403, \V::t('Unauthorized'));

	[ $results, $more ] = $field->searchChoices($req->query['q'] ?? '', $req->query['page'] ?? 1);
	//Response::sendJSON
	$resp->sendJSON([ 'results' => $results, 'pagination' => [ 'more' => $more ] ]);
    }

    public function update_row($req, $resp) {
	$dt = $this->findTable('DataTable::writeData');
	$row = $this->findRowOrError($dt);

	if ($req->is('post')) {
	    //with the permission check, as create_row (only the form's columns the user may update; without it any schema field could be
	    //posted, e.g. `aid`, `created_at`)
	    $row->assign($req->data, true);
	    if ($row->validates()) {
		$events = \util\RowEvents::of($dt);
		$events?->before([ '_id' => $row->_id ]);
		$row->save();
		$events?->saved([ $row->_id ]);
		$this->addToast('success', \V::t('OK'), \V::t('Row saved!'));
		$this->addEvent('object::updated', [ 'object' => $dt->iname, 'oid' => (string)$row->_id ]);
		$this->sendEvents();
	    }
	}
	$this->render('row_form', compact('dt', 'row'));
    }

    public function delete_row($req, $resp) {
	$dt = $this->findTable('DataTable::writeData');
	$row = $this->findRowOrError($dt);

	if (!$req->is('post'))
	    \V::app()->error(400, \V::t('malformed request: POST required'));

	$events = \util\RowEvents::of($dt);
	$events?->beforeDelete([ '_id' => $row->_id ]);
	$row->delete();
	$events?->deleted();
	$this->addToast('success', \V::t('OK'), \V::t('Row deleted!'));
	$this->addEvent('object::deleted', [ 'object' => $dt->iname, 'oid' => (string)$row->_id ]);
	$this->sendEvents();
    }

    //CLD: 2026-11-21T13:00:00+02:00: delete several rows (POST; DataTable::writeData): `rows` (ids, comma separated: those selected on the page) or `all=1` (every row the
    //grid finds: its __search / __filter, as the export). Without loading them (om->deleteMany: no audit entry per row), one audit entry `datatable.rows.delete`
    public function delete_rows($req, $resp) {
	$dt = $this->findTable('DataTable::writeData');
	if (!$req->is('post'))
	    \V::app()->error(400, \V::t('malformed request: POST required'));

	if (!empty($req->query['all'])) {
	    [ $query ] = $this->__listQuery(\V::app()->om->create($dt->iname, [ 'aid' => $this->account->_id ]));
	} else {
	    $ids = array_values(array_filter(explode(',', (string)($req->query['rows'] ?? '')), fn($id) => \util\Validator::rule('oid', $id)));
	    if (!$ids) {
		$this->addToast('error', \V::t('Not deleted'), \V::t('No rows selected'));
		$this->sendEvents();
	    }
	    $query = [ '_id' => [ '$in' => array_map(fn($id) => \V::app()->om->to_oid($id), $ids) ] ];
	}
	$events = \util\RowEvents::of($dt);
	$events?->beforeDelete($query);
	$n = \V::app()->om->deleteMany($dt->iname, $query + [ 'aid' => $this->account->_id ]);
	$events?->deleted();
	\models\AuditLog::record('datatable.rows.delete', $dt, \util\Format::plural($n, 'row') . ' deleted');
	$this->addToast('success', \V::t('OK'), \V::tn('{:n} row deleted', '{:n} rows deleted', $n, [ 'n' => \util\Format::number($n) ]));
	$this->addEvent('object::deleted', [ 'object' => $dt->iname, 'oid' => null ]);
	//CLD: 2026-12-06T12:00:00+02:00: the table's open pages load its rows again (views/datatable/manage.php: datatable::changed)
	\util\Daemon::push('datatable::changed', [ 'aid' => $dt->aid ], [ 'table' => (string)$dt->_id, 'columns' => false ]);
	$this->sendEvents();
    }

    //CLD: 2026-11-21T13:00:00+02:00: rows into table `id` (DataTable::writeData) from a CSV / Excel file or pasted from a spreadsheet. Steps, one dialog (as import): upload
    //(GET: the form; POST `file` or `paste`), preview (header row or not, the sheet; each file column paired with a table column or skipped, guessed by name, else by
    //position; `mode` add: all as new rows, or update: the row with the same value in column `match` is updated, the others added; another sheet / header choice posts
    //step=preview again), import (step=import). Values a column cannot read are left empty (and in an update leave the row's value as it is); rows the column rules
    //refuse are skipped; object columns are not offered (they hold ids). The tier's row limit counts the rows added. One audit entry `datatable.import`
    public function import_rows($req, $resp) {
	$dt = $this->findTable('DataTable::writeData');
	$uid = \V::app()->user->_id;
	$columns = array_filter($dt->columns(), fn($f) => $f->type !== 'object' && $f->checkAccess($uid, 'update'));

	if (!$req->is('post')) {
	    $this->render('import_rows_upload', [ 'dt' => $dt, 'error' => null ]);
	    return;
	}
	$data = is_array($req->data) ? $req->data : [];
	$step = (string)($data['step'] ?? '');

	if ($step === '') {
	    $error = null;
	    $paste = (string)($data['paste'] ?? '');
	    $hasFile = ($req->files['file']['error'] ?? UPLOAD_ERR_NO_FILE) != UPLOAD_ERR_NO_FILE;
	    $token = $hasFile || trim($paste) === '' ? $this->keepUpload($req->files['file'] ?? null, $error) : $this->keepUpload(null, $error, $paste);
	    if ($token === null) {
		$this->render('import_rows_upload', [ 'dt' => $dt, 'error' => $hasFile || trim($paste) !== '' ? $error : 'Choose a file or paste rows' ]);
		return;
	    }
	    $data = [ 'token' => $token ];
	    $step = 'preview';
	}

	$token = (string)($data['token'] ?? '');
	$meta = $this->keptUpload($token);
	$error = null;
	$read = $meta ? $this->readUpload($token, $meta, $data, $error) : null;
	if ($read === null) {
	    $this->render('import_rows_upload', [ 'dt' => $dt, 'error' => $error ?? 'The uploaded file is no longer available: upload it again' ]);
	    return;
	}
	[ $sheets, $sheet, $rows ] = $read;

	//header: guessed when the sheet is shown first, else as chosen (as import)
	$header = isset($data['header_set']) && ($data['sheet_shown'] ?? null) === $sheet ? !empty($data['header']) : \util\TableImport::hasHeader($rows);
	$dataRows = $header ? array_slice($rows, 1) : $rows;
	$width = count($rows[0]);
	$names = [];
	for ($c = 0; $c < $width; $c++)
	    $names[$c] = $header ? trim((string)$rows[0][$c]) : '';

	//the pairs [ file column => table column key | '' ]: as posted when the preview keeps them (same sheet and header), else guessed
	$norm = fn($t) => preg_replace('/[^a-z0-9]/', '', mb_strtolower((string)$t));
	$keep = $step === 'import' || (($data['sheet_shown'] ?? null) === $sheet && isset($data['header_set']) && (bool)($data['header_was'] ?? false) === $header);
	$map = [];
	$used = [];
	$keys = array_keys($columns);
	for ($c = 0; $c < $width; $c++) {
	    if ($keep && is_array($data['map'] ?? null)) {
		$k = (string)($data['map'][$c] ?? '');
		$map[$c] = isset($columns[$k]) ? $k : '';
		continue;
	    }
	    $k = '';
	    if ($header) {
		foreach($columns as $key => $f) {
		    if (!isset($used[$key]) && $names[$c] !== '' && ($norm($names[$c]) === $norm($key) || $norm($names[$c]) === $norm($f->label))) {
			$k = $key;
			break;
		    }
		}
	    } elseif (isset($keys[$c]))
		$k = $keys[$c];
	    if ($k !== '')
		$used[$k] = true;
	    $map[$c] = $k;
	}
	$mode = ($data['mode'] ?? 'add') === 'update' ? 'update' : 'add';
	$match = isset($columns[$data['match'] ?? '']) ? (string)$data['match'] : '';

	$errors = [];
	if ($step === 'import') {
	    $errors = $this->importRows($dt, $meta, $columns, $map, $mode, $match, $dataRows, $header ? 2 : 1, [ $this->importDir() . "/{$token}.{$meta['ext']}", $this->importDir() . "/{$token}.json" ]);
	    if ($errors === null)
		return;
	}
	$this->render('import_rows_preview', compact('dt', 'meta', 'token', 'sheets', 'sheet', 'header', 'names', 'columns', 'map', 'mode', 'match', 'dataRows', 'errors'));
    }

    //the rows of import_rows into $dt; null when done (toast + the table's page again), else the errors (texts)
    private function importRows($dt, array $meta, array $columns, array $map, $mode, $match, array $dataRows, $firstRow, array $files) {
	$pairs = array_filter($map, fn($k) => $k !== '');
	$errors = [];
	if (!$pairs)
	    $errors[] = 'Pair at least one file column with a column of the table';
	foreach(array_count_values($pairs) as $key => $n) {
	    if ($n > 1)
		$errors[] = 'The column ' . $columns[$key]->label . ' is paired with more than one file column';
	}
	if ($mode === 'update' && !in_array($match, $pairs, true))
	    $errors[] = 'Choose the column rows are matched by, and pair it with a file column';
	if ($errors)
	    return $errors;

	$iname = $dt->iname;
	$formats = [];
	foreach($pairs as $c => $key)
	    $formats[$c] = \util\TableImport::formatFor(array_column($dataRows, $c), $columns[$key]->type);

	//the rows to write: [ row, new ] (a value of `match` seen again in the file updates the same row); a row the column rules refuse: skipped
	$plan = [];
	$byMatch = [];
	$unread = 0;
	$skipped = [];
	foreach($dataRows as $r => $raw) {
	    $values = [];
	    foreach($pairs as $c => $key) {
		$type = $columns[$key]->type;
		$v = \util\TableImport::normalize($raw[$c] ?? null, $type, $formats[$c]);
		if ($v === false && !in_array($type, [ 'checkbox', 'switch' ], true)) {
		    $unread++;
		    $v = null;
		}
		if ($v !== null)
		    $values[$key] = $v;
	    }
	    //update: the row with the same value in `match` (cast as the column stores it; a date by its time), one already planned for an earlier line of the file first
	    $row = null;
	    $new = true;
	    $m = null;
	    if ($mode === 'update' && isset($values[$match])) {
		$cast = $columns[$match]->cast($values[$match]);
		$m = is_object($cast) ? get_class($cast) . ':' . (string)$cast : \util\JSON::encode($cast);
		if (isset($byMatch[$m]))
		    [ $row, $new ] = $plan[$byMatch[$m]];
		else {
		    $row = \V::app()->om->findOne($iname, [ 'aid' => $this->account->_id, $match => $cast ]);
		    $new = $row === null;
		}
	    }
	    $row = $row ?: \V::app()->om->create($iname, [ 'aid' => $this->account->_id ]);
	    $row->assign($values);
	    if (!$row->validates()) {
		$skipped[] = $r + $firstRow;
		continue;
	    }
	    if ($m !== null && isset($byMatch[$m]))
		continue;
	    if ($m !== null)
		$byMatch[$m] = count($plan);
	    $plan[] = [ $row, $new ];
	}

	$adding = count(array_filter($plan, fn($p) => $p[1]));
	try {
	    \util\Tiers::check($this->account, 'datatable_records', $adding, $iname);
	} catch (\util\LimitException $e) {
	    return [ $e->getMessage() . ' The import would add ' . \util\Format::plural($adding, 'row') . '.' ];
	}

	//new rows with om->insertMany in batches of 500, updated ones saved
	$added = 0;
	$updated = 0;
	$batch = [];
	$events = \util\RowEvents::of($dt);
	if ($events) {
	    //the new rows named beforehand: om->insertMany does not give their ids back
	    foreach($plan as [ $row, $new ])
		if ($new)
		    $row->_id = new \MongoDB\BSON\ObjectId();
	    $events->before([ '_id' => [ '$in' => array_values(array_map(fn($p) => $p[0]->_id, array_filter($plan, fn($p) => !$p[1]))) ] ]);
	}
	foreach($plan as [ $row, $new ]) {
	    if (!$new) {
		$row->save();
		$updated++;
		continue;
	    }
	    $batch[] = $row;
	    if (count($batch) >= 500) {
		$added += \V::app()->om->insertMany($iname, $batch);
		$batch = [];
	    }
	}
	if ($batch)
	    $added += \V::app()->om->insertMany($iname, $batch);
	$events?->saved(array_map(fn($p) => $p[0]->_id, $plan));

	$details = \util\Format::plural($added, 'row') . ' added' . ($mode === 'update' ? ', ' . \util\Format::plural($updated, 'row') . ' updated' : '') . ' from ' . $meta['name']
	    . ($skipped ? ', ' . count($skipped) . ' skipped' : '') . ($unread ? ", {$unread} " . ($unread > 1 ? 'values' : 'value') . ' left empty' : '');
	\models\AuditLog::record('datatable.import', $dt, $details);
	foreach($files as $f)
	    @unlink($f);

	//CLD: 2026-12-20T14:00:00+02:00: the toast's parts translated whole (\V::tn); the audit entry above stays in English
	$parts = [ \V::tn('{:n} row added from {:file}', '{:n} rows added from {:file}', $added, [ 'file' => $meta['name'] ]) ];
	if ($mode === 'update')
	    $parts[] = \V::tn('{:n} row updated', '{:n} rows updated', $updated);
	if ($unread)
	    $parts[] = \V::tn('{:n} value left empty', '{:n} values left empty', $unread);
	if ($skipped)
	    $parts[] = \V::tn('skipped (not valid): row {:rows}', 'skipped (not valid): rows {:rows}', count($skipped), [ 'rows' => implode(', ', array_slice($skipped, 0, 10)) . (count($skipped) > 10 ? '…' : '') ]);
	$message = implode('; ', $parts);
	//CLD: 2026-12-06T12:00:00+02:00: the table's open pages load its rows again (views/datatable/manage.php: datatable::changed)
	\util\Daemon::push('datatable::changed', [ 'aid' => $dt->aid ], [ 'table' => (string)$dt->_id, 'columns' => false ]);
	$this->addToast($skipped ? 'warning' : 'success', \V::t('Imported'), $message);
	$this->redirect(\V::app()->createUrl('/datatable/manage', [ 'id' => $dt->_id ]));
	return null;
    }

    //---------------------------------------------------------------------------------------------------------------
    //saved views (models\datatable\DataTableView: a named filter of the table), shared by the users with DataTable::readData on the table; JSON answers
    //for the grid's Filter (app.dataview.js), errors as { error }

    //a view as the grid uses it
    private function viewData($view) {
	return [ 'id' => (string)$view->_id, 'name' => (string)$view->name, 'filter' => array_values((array)$view->filter) ];
    }

    //?id=<table> -> { views: [ { id, name, filter } ] }, by name
    public function views($req, $resp) {
	$dt = $this->findTable('DataTable::readData');
	$views = [];
	foreach(\V::app()->om->find('DataTableView', [ 'table' => $dt->_id, 'aid' => $dt->aid ], [ 'sort' => [ 'name' => 1 ] ]) as $view)
	    $views[] = $this->viewData($view);
	$resp->sendJSON([ 'views' => $views ]);
    }

    //POST ?id=<table>, name, filter (JSON: [ { field, op, value } ]) -> { view }; the name unique within the table, the fields its filterable columns
    public function create_view($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$dt = $this->findTable('DataTable::readData');
	//the saved views are its own project's
	if (!\V::app()->om->findById('Project', $dt->project)?->checkAccess(\V::app()->user->_id, 'DataTable::readData'))
	    $resp->sendJSON([ 'error' => \V::t('This table is shared: its saved views are managed by its own project') ], true, 403);

	$name = trim((string)($req->data['name'] ?? ''));
	if ($name === '' || mb_strlen($name) > 64)
	    $resp->sendJSON([ 'error' => \V::t('A name is required (at most 64 characters)') ], true, 422);
	if (\V::app()->om->count('DataTableView', [ 'table' => $dt->_id, 'aid' => $dt->aid, 'name' => $name ]) > 0)
	    $resp->sendJSON([ 'error' => \V::t('A view named "{:name}" already exists', [ 'name' => $name ]) ], true, 422);

	$columns = $dt->columns();
	$filter = [];
	foreach((array)json_decode((string)($req->data['filter'] ?? ''), true) as $row) {
	    if (!is_array($row) || !is_string($row['field'] ?? null) || !isset($columns[$row['field']]) || !is_string($row['op'] ?? null))
		continue;
	    $filter[] = [ 'field' => $row['field'], 'op' => $row['op'], 'value' => is_scalar($row['value'] ?? null) ? (string)$row['value'] : '' ];
	}
	if (empty($filter))
	    $resp->sendJSON([ 'error' => \V::t('The filter is empty') ], true, 422);

	$view = \V::app()->om->create('DataTableView', [
	    'aid' => $dt->aid,
	    'table' => $dt->_id,
	    'name' => $name,
	    'filter' => $filter,
	    'user' => \V::app()->user->_id,
	]);
	if (!$view->validates())
	    $resp->sendJSON([ 'error' => \V::t('The view is not valid') ], true, 422);
	$view->save();
	$resp->sendJSON([ 'view' => $this->viewData($view) ]);
    }

    //POST ?id=<table>&view=<view> -> { deleted: <view id> }
    public function delete_view($req, $resp) {
	if (!$req->is('post'))
	    \V::app()->error(405, \V::t('Method not allowed'));
	$dt = $this->findTable('DataTable::readData');
	//the saved views are its own project's
	if (!\V::app()->om->findById('Project', $dt->project)?->checkAccess(\V::app()->user->_id, 'DataTable::readData'))
	    $resp->sendJSON([ 'error' => \V::t('This table is shared: its saved views are managed by its own project') ], true, 403);
	$viewId = $this->getOidParam('view');
	if (empty($viewId))
	    \V::app()->error(400, \V::t('malformed request: view missing'));

	$view = \V::app()->om->findOne('DataTableView', [ '_id' => $viewId, 'table' => $dt->_id, 'aid' => $dt->aid ]);
	if (empty($view))
	    $resp->sendJSON([ 'error' => \V::t('The view no longer exists') ], true, 404);
	$view->delete();
	$resp->sendJSON([ 'deleted' => $viewId ]);
    }

    public function manage($req, $resp) {
	//viewing the table and its rows needs DataTable::readData (also restricts to the current account); the view offers the column designer only with
	//DataTable::update and the row editing only with DataTable::writeData
	$dt = $this->findTable('DataTable::readData');

	if (!empty($req->query['data'])) {
	    $response = $this->__data($dt->iname);
	    //Response::sendJSON
	    $resp->sendJSON($response);
	}

	$this->render('manage', compact('dt'));
    }

    //the rows as an Excel (.xlsx) download: those the grid finds with its current search and filter (the same __search / __filter / sort parameters),
    //all pages; the columns the user may read, in the grid's order. DataTable::readData; one audit entry `datatable.export`
    public function export($req, $resp) {
	$dt = $this->findTable('DataTable::readData');

	$o = \V::app()->om->create($dt->iname, [ 'aid' => $this->account->_id ]);
	[ $query, $options ] = $this->__listQuery($o);
	unset($options['skip'], $options['limit']);

	$nRows = \V::app()->om->count($dt->iname, $query);
	if ($nRows >= \util\SpreadsheetWriter::MAX_ROWS)
	    \V::app()->error(422, \V::t('Too many rows for an Excel sheet ({:n}): filter the table first', [ 'n' => \util\Format::number($nRows) ]));

	$columns = [];
	foreach($o->schema as $key => $f) {
	    if (!in_array($key, [ '_id', 'aid' ], true) && $f->checkAccess(\V::app()->user->_id, 'read'))
		$columns[$key] = [ 'label' => (string)$f->label, 'format' => $f instanceof \sys\fields\Field_date ? 'date' : 'datetime' ];
	}

	//a long export is not cut by the time limit
	set_time_limit(0);
	$x = new \util\SpreadsheetWriter($dt->name, array_values($columns));
	//CLD: 2026-12-04T10:00:00Z: each cell is its field's export() (sys\fields\Field::__export); the object columns' labels looked up once for all rows
	$exportOptions = [ 'labels' => new \ArrayObject() ];
	foreach(\V::app()->om->find($dt->iname, $query, $options) as $row) {
	    $cells = [];
	    foreach($columns as $key => $c)
		$cells[] = $row->schema[$key]->export($exportOptions);
	    $x->addRow($cells);
	}
	$path = $x->finish();

	\models\AuditLog::record('datatable.export', $dt, \util\Format::plural($x->count(), 'row'));

	$name = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$dt->name) . '-' . date('Ymd-His') . '.xlsx';
	header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
	header('Content-Length: ' . filesize($path));
	header('Content-Disposition: attachment; filename="' . $name . '"');
	header('X-Content-Type-Options: nosniff');
	header('Cache-Control: no-store');
	readfile($path);
	@unlink($path);
	exit(0);
    }

}