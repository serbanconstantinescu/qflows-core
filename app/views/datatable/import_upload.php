<?php
//Import, step 1 (DatatableController::import): choose a CSV or Excel file (the limits: util\Format::bytes / plural); $error: why the last file was refused
$actionUrl = \V::app()->createUrl('/datatable/import');
$formId = 'dt-import-' . uniqid();

$bodyTpl = '
{:error}
<form id="{:formId}" method="post" action="{:action}" enctype="multipart/form-data">
    <label class="form-label" for="{:formId}-file">' . \V::t('File') . '</label>
    <input type="file" class="form-control" id="{:formId}-file" name="file" accept=".csv,.txt,.tsv,.xlsx" required>
    <div class="form-text">CSV or Excel (.xlsx), up to {:maxBytes} and {:maxRows}. The next step shows the columns found (names from the header row, if there is one; types from the values), to check before importing.</div>
</form>
';
$body = \util\VString::insert($bodyTpl, [
    'error' => $error ? \util\VString::insert('<div class="alert alert-danger py-2">{:error}</div>', [ 'error' => \V::app()->html->escape($error) ]) : '',
    'formId' => $formId,
    'action' => $actionUrl,
    'maxBytes' => \util\Format::bytes(\util\SpreadsheetReader::MAX_BYTES),
    'maxRows' => \V::tn('{:n} row', '{:n} rows', \util\TableImport::MAX_ROWS, [ 'n' => \util\Format::number(\util\TableImport::MAX_ROWS) ]),
]);

$footer = "
<button type='button' class='btn btn-secondary' data-bs-dismiss='modal'>Cancel</button>
<button type='submit' class='btn btn-primary' form='{$formId}'>Next</button>
";

$modal = new \sys\html\Modal([
    'title' => \V::t('Import a data table'),
    'body' => $body,
    'footer' => $footer,
]);
echo $modal->render();
