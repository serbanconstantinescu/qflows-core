<?php
//edit a user (UserController::update), a modal as create: name, email, role, state; Send sign-in link (UserController::send_link) for a
//user who signs in with a password here; CLD: 2026-12-13T12:00:00+02:00: Set temporary password (UserController::set_password) instead when the installation sends no email
$this->pageTitle = \V::t('Edit user');

$form_begin = \V::app()->form->create($user, [ 'action' => \V::app()->createUrl('/user/update', [ 'id' => $user->_id ]) ]);

$body = '';
foreach(['firstname', 'lastname', 'email', 'role', 'state'] as $f)
    $body .= $user->schema[$f]->input();

$form_end = \V::app()->form->end();

$sendLink = '';
if ($canSendLink)
    $sendLink = \V::app()->html->link(
	'<i class="bi bi-envelope"></i> Send sign-in link',
	\V::app()->createUrl('/user/send_link', [ 'id' => $user->_id ]),
	[ 'class' => 'btn btn-outline-secondary me-auto', 'escape' => false, 'data-method' => 'post',
	  'data-confirm' => \V::t('Email {:email} a link to choose a new password? It works once, for 7 days.', [ 'email' => (string)$user->email ]) ]
    );

$setPassword = '';
if ($canSetPassword)
    $setPassword = \V::app()->html->link(
	'<i class="bi bi-key"></i> Set temporary password',
	\V::app()->createUrl('/user/set_password', [ 'id' => $user->_id ]),
	[ 'class' => 'btn btn-outline-secondary me-auto', 'escape' => false, 'data-method' => 'post',
	  'data-confirm' => \V::t('Give {:user} a new temporary password? The current one stops working, the user is signed out and chooses a new one at the next sign-in.', [ 'user' => (string)$user ]) ]
    );

$footer = $sendLink . $setPassword . '
<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">' . \V::t('Cancel') . '</button>
<button type="submit" class="btn btn-primary">' . \V::t('Save') . '</button>
';

$modal = new \sys\html\Modal([
    'title' => \V::t('Edit user'),
    'body' => $body,
    'footer' => $footer,
    'beforeContent' => $form_begin,
    'afterContent' => $form_end,
]);
echo $modal->render();
