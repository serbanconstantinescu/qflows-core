<?php
//CLD: 2026-12-27T17:00:00+02:00: a new credential of a type the installation has an app for (modal): Connect signs in at the provider and makes the credential
//(/credential/connect?type=), or one's own app (the form, ?own=1). $inline: from a step's dialog, whose script (app.credentialDialog) takes the two clicks: a popup, the form
$type = $cred->getObjectName();
$label = \V::t($cred::$label);

$body = \util\VString::insert('<p>{:text}</p><p class="small text-body-secondary">{:project}</p><div class="connect-note"></div>', [
    'text' => \V::app()->html->escape(\V::t('Sign in with your account and allow the access asked for. The credential is ready after that.')),
    'project' => \V::app()->html->escape(\V::t('The workflows of this project act in that account, with its rights.')),
]);

$footer = \util\VString::insert('<a href="{:own}" class="btn btn-link me-auto btn-own-app">{:ownText}</a>
<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{:cancel}</button>
<a href="{:connect}" class="btn btn-primary btn-connect-new" no-pjax><i class="bi {:icon} me-1"></i>{:connectText}</a>', [
    'own' => \V::app()->createUrl('/credential/create', [ 'type' => $type, 'own' => 1 ]),
    'ownText' => \V::app()->html->escape(\V::t('Use your own app')),
    'cancel' => \V::app()->html->escape(\V::t('Cancel')),
    'connect' => \V::app()->createUrl('/credential/connect', [ 'type' => $type ]),
    'icon' => $cred::$icon,
    'connectText' => \V::app()->html->escape(\V::t('Connect')),
]);

$modal = new \sys\html\Modal([
    'title' => \V::app()->html->escape(\V::t('New credential: {:type}', [ 'type' => $label ])),
    'body' => $body,
    'footer' => $footer,
]);
echo $modal->render();
