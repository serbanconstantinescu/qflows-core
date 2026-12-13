<?php
    $this->pageTitle = \V::t('Login');
    //CLD: 2026-12-13T12:00:00+02:00: no "forgot" link when the installation sends no email (an administrator sets a temporary password)
    $canMail = \util\EmailSend::installationServer() !== null;
?>

<main class="position-relative d-flex flex-column align-items-center h-100">
    <header class="pt-3">
        <h1><img src="/img/app-logo.svg" height="48" class="pe-2"><?=\V::app()->config('app.name')?></h1>
    </header>

    <div class="card w-100" style="max-width:420px">
	<div class="card-body p-4">

	    <?=\V::app()->form->create($form)?>

	    <h5 class='mb-3 text-center'><?=\V::t('Sign in')?></h5>

	    <?= \V::app()->form->field('username', [
		'type' => 'text',
		'label' => false,
		'input' => [ 'placeholder' => \V::t('username'), 'class' => 'form-control form-control-lg mt-2', 'autofocus' => 1 ],
		'bare' => true,
	    ]) ?>
	    <?= \V::app()->form->field('password', [
		'type' => 'password',
		'label' => false,
		'input' => [ 'placeholder' => \V::t('password'), 'class' => 'form-control form-control-lg mt-2' ],
		'bare' => true,
	    ]) ?>
	    <?php //"remember me" selects a persistent session ?>
	    <?= \V::app()->form->field('rememberme', [
		'type' => 'checkbox',
		'label' => \V::t('Remember me'),
		'hidden' => false,
		'bare' => true,
	    ]) ?>

	    <div class='form-group mb-2 text-center pt-4'>
		<button class='btn btn-primary' type='submit'><?= \V::t('Login') ?></button>
	    </div>

	    <?=\V::app()->form->end()?>

	</div>
    </div>

    <?php if ($canMail): ?>
    <?=\V::app()->html->link(\V::t('Forgot username or password?'), '/site/forgot', [ 'class' => 'pt-2' ])?>
    <?php endif; ?>
    <?php if (\util\saml\Auth::anyEnabled()): ?>
    <?=\V::app()->html->link(\V::t('Sign in with SSO'), '/sso/login', [ 'class' => 'pt-1' ])?>
    <?php endif; ?>
    <?php \V::app()->hooks->applyHook('site:login-links'); ?>
</main>