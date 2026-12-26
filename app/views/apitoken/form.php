<?php
//CLD: 2026-12-26T23:30:00+02:00: create a REST API token (modal: its name, scopes and last day)
$form_begin = \V::app()->form->create($token, [ 'action' => \V::app()->createUrl('/apitoken/create') ]);
$body = \util\VString::insert('{:name}{:scopes}{:expires}<div class="form-text">{:note}</div>', [
    'name' => $token->schema['name']->input(),
    'scopes' => $token->schema['scopes']->input(),
    'expires' => $token->schema['expires_at']->input(),
    'note' => \V::t('The token acts as you ({:user}), within your permissions, on this project only. It is shown once.', [ 'user' => \V::app()->html->escape((string)\V::app()->user->name) ]),
]);
$form_end = \V::app()->form->end();

$footer = "
<button type='button' class='btn btn-secondary' data-bs-dismiss='modal'>" . \V::t('Cancel') . "</button>
<button type='submit' class='btn btn-primary'>" . \V::t('Create') . "</button>
";

$modal = new \sys\html\Modal([
    'title' => \V::t('New REST API token'),
    'body' => $body,
    'footer' => $footer,
    'beforeContent' => $form_begin,
    'afterContent' => $form_end,
]);
echo $modal->render();
