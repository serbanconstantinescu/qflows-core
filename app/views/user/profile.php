<?php
$this->pageTitle = \V::t('Profile');

$roleName = (string)\V::app()->om->findById('Role', \V::app()->user->role)->name;
//the account enforces MFA (sys\Boot::enforce_mfa sends the user here until 2FA is set up)
$mfaEnforced = !empty(\V::app()->config('rt.account')->enforce_mfa);
//a password kept elsewhere (e.g. an LDAP user's) is changed there
$pwSource = \sys\Identity::passwordSource($user);
$tfaActive = !empty($user->tfa_secret);
$tfaUrl = \V::app()->createUrl($tfaActive ? '/user/tfa_deactivate' : '/user/tfa_activate');
$tfaLabel = $tfaActive ? \V::t('Deactivate') : \V::t('Activate');
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Profile') ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">

    <?= \V::app()->form->create($user) ?>
	<!-- header -->
	<div class="d-flex align-items-center w-100 align-items-top">
	    <div>
		<h5><?= \V::t('Personal settings') ?></h5>
		<span class="text-muted"><?= \V::t('Modify your personal settings and setup MFA') ?></span>
	    </div>
	    <div class="flex-fill"></div>
	    <div class="flex-shrink-0 d-flex align-items-center gap-2">
		<div class="avatar avatar-lg">
		    <?= \V::app()->user->avatar('lg') ?>
		</div>
		<div class="flex-grow-1" style="min-width:0;">
		    <?php //escape user-editable user and role names ?>
		    <div class="text-truncate"><?= \V::app()->html->escape((string)\V::app()->user->name) ?></div>
		    <div class="text-muted small"><?= \V::app()->html->escape($roleName) ?></div>
		</div>
	    </div>
	</div>

	<div class="pt-4 w-50">
	    <h6><?= \V::t('Basic information') ?></h6>
	    <?= $user->schema['firstname']->input([ 'cols' => '3,9']) ?>
	    <?= $user->schema['lastname']->input([ 'cols' => '3,9']) ?>
	    <?= $user->schema['email']->input([ 'cols' => '3,9']) ?>
	    <?= $user->schema['language']->input([ 'cols' => '3,9']) ?>
	</div>

	<div class="pt-4 w-50">
	    <h6><?= \V::t('Security') ?></h6>

	    <?php if ($mfaEnforced && !$tfaActive): ?>
	    <div class="alert alert-warning"><i class="bi bi-shield-lock me-1"></i><?= \V::t('Your account requires two-factor authentication: activate it below to continue.') ?></div>
	    <?php endif; ?>

	    <div class="form-group row mb-2">
		<label for="field-password" class="col-sm-3 col-form-label"><?= \V::t('Password') ?></label>
		<div class="col-sm-9">
		    <?php if ($pwSource !== null): ?>
		    <div class="form-control-plaintext text-muted"><i class="bi bi-diagram-3 me-1"></i><?= \V::t('Your {:source} password: change it in your directory', [ 'source' => \V::app()->html->escape($pwSource) ]) ?></div>
		    <?php else: ?>
		    <a class="btn btn-outline-info" href="<?= \V::app()->createUrl('/user/self_change_password') ?>"><?= \V::t('Change') ?></a>
		    <?php endif; ?>
		</div>
	    </div>

	    <div class="form-group row mb-2">
		<label for="field-2fa" class="col-sm-3 col-form-label"><?= \V::t('Two factor Auth') ?></label>
		<div class="col-sm-9">
		    <?php //no Deactivate while the account enforces MFA ?>
		    <?php if ($mfaEnforced && $tfaActive): ?>
		    <div class="form-control-plaintext text-muted"><i class="bi bi-shield-check me-1"></i><?= \V::t('Active (required by your account)') ?></div>
		    <?php else: ?>
		    <a class="btn btn-outline-info" href="<?= $tfaUrl ?>"><?= $tfaLabel ?></a>
		    <?php endif; ?>
		</div>
	    </div>

	</div>

	<div class="pt-4">
	    <button type="submit" class="btn btn-primary"><?= \V::t('Save') ?></button>
	</div>

    <?= \V::app()->form->end() ?>
</div>