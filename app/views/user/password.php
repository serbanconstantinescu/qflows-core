<?php
//CLD: 2026-12-13T12:00:00+02:00: a temporary password just set (UserController::create, set_password; the installation sends no email), shown once (modal) with the
//sign-in page (absolute: V::createAbsoluteUrl, app.env BASE_URL) and the sign-in name; $created: a new user
$copyTpl = "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"navigator.clipboard.writeText(document.getElementById('{:id}').textContent); this.innerHTML='<i class=\\'bi bi-check2\\'></i>'\" title='" . \V::app()->html->escape(\V::t('Copy')) . "'><i class='bi bi-clipboard'></i></button>";

$bodyTpl = '
<div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle me-1"></i>Copy the password now: it is not shown again. This installation sends no email: give it to {:name} yourself.</div>
<label class="form-label mb-1">' . \V::t('Sign-in page') . '</label>
<div class="d-flex gap-2 align-items-center mb-3"><code id="user-pw-url" class="flex-fill p-2 border rounded text-break">{:url}</code>{:copyUrl}</div>
<label class="form-label mb-1">' . \V::t('Email') . '</label>
<div class="d-flex gap-2 align-items-center mb-3"><code id="user-pw-email" class="flex-fill p-2 border rounded text-break">{:email}</code>{:copyEmail}</div>
<label class="form-label mb-1">' . \V::t('Temporary password') . '</label>
<div class="d-flex gap-2 align-items-center mb-3"><code id="user-pw-value" class="flex-fill p-2 border rounded text-break user-select-all">{:password}</code>{:copyPassword}</div>
<p class="small text-muted mb-0">At the next sign-in {:name} chooses a new password before getting in.</p>
';
$body = \util\VString::insert($bodyTpl, [
    'name' => \V::app()->html->escape((string)$user),
    'url' => \V::app()->html->escape(\V::app()->createAbsoluteUrl('/site/login')),
    'copyUrl' => \util\VString::insert($copyTpl, [ 'id' => 'user-pw-url' ]),
    'email' => \V::app()->html->escape((string)$user->email),
    'copyEmail' => \util\VString::insert($copyTpl, [ 'id' => 'user-pw-email' ]),
    'password' => \V::app()->html->escape($password),
    'copyPassword' => \util\VString::insert($copyTpl, [ 'id' => 'user-pw-value' ]),
]);

$modal = new \sys\html\Modal([
    'title' => $created ? \V::t('User created') : \V::t('Temporary password set'),
    'body' => $body,
    'footer' => \V::app()->html->link('Done', \V::app()->createUrl('/user/list'), [ 'class' => 'btn btn-primary' ]),
    'size' => '',
]);
echo $modal->render();
