<?php
//the initial setup is done (SetupController::account): a link to sign in (the next request
//runs with the app.env just written); $user: the owner
$this->pageTitle = \V::t('Setup');
?>

<main class="position-relative d-flex flex-column align-items-center h-100 pb-5 overflow-auto">
    <header class="pt-3">
        <h1><img src="/img/app-logo.svg" height="48" class="pe-2"><?= \V::app()->html->escape(\V::app()->config('app.name')) ?></h1>
    </header>

    <div class="card w-100" style="max-width:720px">
	<div class="card-body p-4">
	    <?= $this->renderFile('setup/_steps', [ 'crt' => 'done' ]) ?>
	    <h5 class="mb-3 text-center"><i class="bi bi-check-circle text-success me-1"></i><?= \V::t('Setup complete') ?></h5>
	    <p class="mb-2"><?php //CLD: 2026-12-20T14:00:00+02:00: whole sentences with their values ({:key}), translated whole ?><?= \V::t('The account and its owner were created, and the settings were saved in {:file}.', [ 'file' => '<code>' . \V::app()->html->escape(\V::configDir() . '/app.env') . '</code>' ]) ?></p>
	    <p class="text-muted small mb-3"><?= \V::t('Sign in as {:username} (or with {:email}).', [ 'username' => '<strong>' . \V::app()->html->escape($user->username) . '</strong>', 'email' => \V::app()->html->escape($user->email) ]) ?>
		<?= \V::t('Start the daemon (app/v daemon) so scheduled and queued work runs.') ?></p>
	    <div class="text-center"><a class="btn btn-primary" href="/site/login"><?= \V::t('Sign in') ?></a></div>
	</div>
    </div>
</main>
