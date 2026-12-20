<?php
$this->pageTitle = \V::t('New user');

$form_begin = \V::app()->form->create($user, [ 'action' => \V::app()->createUrl('') ]);

$body = '';
foreach(['firstname', 'lastname', 'email', 'role'] as $f)
    $body .= $user->schema[$f]->input();
//CLD: 2026-12-13T12:00:00+02:00: the installation sends no email: the new user's first password is a temporary one shown after Create (UserController::create)
if (\util\EmailSend::installationServer() === null)
    $body .= '<div class="alert alert-info small py-2 mb-0"><i class="bi bi-info-circle me-1"></i>' . \V::t('This installation sends no email: after Create you get a temporary password to give the user, changed at the first sign-in.') . '</div>';

$form_end = \V::app()->form->end();

$footer = '
<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">' . \V::t('Cancel') . '</button>
<button type="submit" class="btn btn-primary">' . \V::t('Create') . '</button>
';

$modal = new \sys\html\Modal([
    'title' => \V::t('Create a new user'),
    'body' => $body,
    'footer' => $footer,
    'beforeContent' => $form_begin,
    'afterContent' => $form_end,
]);
echo $modal->render();
