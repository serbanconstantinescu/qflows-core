<?php
//create an MCP server token (modal: its name and last day)
$form_begin = \V::app()->form->create($token, [ 'action' => \V::app()->createUrl('/token/create') ]);
$body = \util\VString::insert('{:name}{:expires}<div class="form-text">The token acts as you ({:user}), within your permissions, on this project only. It is shown once.</div>', [
    'name' => $token->schema['name']->input(),
    'expires' => $token->schema['expires_at']->input(),
    'user' => \V::app()->html->escape((string)\V::app()->user->name),
]);
$form_end = \V::app()->form->end();

$footer = "
<button type='button' class='btn btn-secondary' data-bs-dismiss='modal'>" . \V::t('Cancel') . "</button>
<button type='submit' class='btn btn-primary'>" . \V::t('Create') . "</button>
";

$modal = new \sys\html\Modal([
    'title' => \V::t('New MCP server token'),
    'body' => $body,
    'footer' => $footer,
    'beforeContent' => $form_begin,
    'afterContent' => $form_end,
]);
echo $modal->render();
