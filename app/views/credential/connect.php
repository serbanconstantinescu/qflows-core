<?php
//CLD: 2026-12-27T20:36:04+02:00: a new credential that signs in through the installation's app (modal): Connect signs in at the provider and makes the credential (/credential/connect?type=);
//without the app's settings in app.env: what is missing. $inline: from a step's dialog, whose script (app.credentialDialog) takes the click: a popup
$type = $cred->getObjectName();
$label = \V::t($cred::$label);

if ($cred::installationApp()) {
    $body = \util\VString::insert('<p>{:text}</p><p class="small text-body-secondary">{:project}</p><div class="connect-note"></div>', [
	'text' => \V::app()->html->escape(\V::t('Sign in with your account and allow the access asked for. The credential is ready after that.')),
	'project' => \V::app()->html->escape(\V::t('The workflows of this project act in that account, with its rights.')),
    ]);
    $footer = \util\VString::insert('<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{:cancel}</button>
<a href="{:connect}" class="btn btn-primary btn-connect-new" no-pjax><i class="bi {:icon} me-1"></i>{:connectText}</a>', [
	'cancel' => \V::app()->html->escape(\V::t('Cancel')),
	'connect' => \V::app()->createUrl('/credential/connect', [ 'type' => $type ]),
	'icon' => $cred::$icon,
	'connectText' => \V::app()->html->escape(\V::t('Connect')),
    ]);
} else {
    $body = \util\VString::insert('<div class="alert alert-warning">{:text}</div><p class="mb-1">{:settings}</p><p class="mb-3"><code>{:names}</code></p><p class="mb-1">{:redirect}</p><p class="mb-0"><code>{:uri}</code></p>', [
	'text' => \V::app()->html->escape(\V::t('This installation is not set up for this type yet: ask its administrator.')),
	'settings' => \V::app()->html->escape(\V::t('The settings missing in app.env:')),
	'names' => \V::app()->html->escape(implode(', ', $cred::appSettings())),
	'redirect' => \V::app()->html->escape(\V::t('The redirect URI to add to the app at the provider:')),
	'uri' => \V::app()->html->escape($cred::redirectUri()),
    ]);
    $footer = \util\VString::insert('<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{:close}</button>', [ 'close' => \V::app()->html->escape(\V::t('Close')) ]);
}

$modal = new \sys\html\Modal([
    'title' => \V::app()->html->escape(\V::t('New credential: {:type}', [ 'type' => $label ])),
    'body' => $body,
    'footer' => $footer,
]);
echo $modal->render();
