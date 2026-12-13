<?php
//CLD: 2026-12-13T12:00:00+02:00: the new password of a user signing in with a temporary one (SiteController::new_password): twice; then signed in
$this->pageTitle = \V::t('Choose your password');
?>

<main class="position-relative d-flex flex-column align-items-center h-100">
    <header class="pt-3">
        <h1><img src="/img/app-logo.svg" height="48" class="pe-2"><?=\V::app()->config('app.name')?></h1>
    </header>

    <div class="card w-100" style="max-width:420px">
	<div class="card-body p-4">
	    <?=\V::app()->form->create($form, [ 'action' => '/site/new_password' ])?>
	    <h5 class="mb-1 text-center"><?= \V::t('Choose your password') ?></h5>
	    <p class="text-center text-muted small mb-3"><?= \V::app()->html->escape((string)($user->username ?: $user->email)) ?></p>
	    <p class="small mb-3"><?= \V::t('You signed in with a temporary password. Choose your own to continue.') ?></p>
	    <?= \V::app()->form->field('new_password', [ 'dir' => 'v', 'type' => 'password', 'label' => \V::t('New password'), 'input' => [ 'autofocus' => 1, 'autocomplete' => 'new-password' ],
		'help' => \V::t('At least 8 characters, with lower and upper case letters, a digit and a symbol') ]) ?>
	    <?= \V::app()->form->field('cfm_password', [ 'dir' => 'v', 'type' => 'password', 'label' => \V::t('New password again'), 'input' => [ 'autocomplete' => 'new-password' ] ]) ?>
	    <div class="form-group mb-2 text-center pt-3">
		<button class="btn btn-primary" type="submit"><?= \V::t('Set the password') ?></button>
	    </div>
	    <?=\V::app()->form->end()?>
	</div>
    </div>

    <?=\V::app()->html->link(\V::t('Back to sign in'), \V::app()->user->getLoginUrl(), [ 'class' => 'pt-2' ])?>
</main>
