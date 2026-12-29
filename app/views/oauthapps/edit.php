<?php
//CLD: 2026-12-29T12:00:00+02:00: the OAuth app of a provider (modal, app.smartform, as credential/form.php): client id, secret, the provider's own settings; what to register there: the
//redirect URI, the scopes of each credential type. $provider (models\OAuthApp::providers), $providerId, $app, $settings, $connected (credentials signed in with it), $errors
$containerId = 'oauth-app-' . uniqid();
$formId = $containerId . '-form';

$fields = \util\SmartForm::modelFields($app);
$values = \util\SmartForm::modelValues($app);
foreach($provider['fields'] as $f) {
    $fields[] = [ 'key' => $f['key'], 'type' => 'text', 'label' => \V::t($f['label']), 'placeholder' => (string)($f['placeholder'] ?? ''), 'helpText' => \V::t((string)($f['help'] ?? '')) ];
    $values[$f['key']] = (string)($settings[$f['key']] ?? '');
}
$js = [
    'schema' => \util\JSON::encode([ 'id' => $formId, 'action' => \V::app()->createUrl('/oauthapps/edit', [ 'provider' => $providerId ]), 'method' => 'post', 'fields' => $fields ]),
    'values' => \util\JSON::encode($values),
    'errors' => \util\JSON::encode((object)$errors),
];

//the types with their scopes, without the address of the provider's own API (its console does not show it)
$own = array_map(fn($host) => "https://{$host}/", $provider['hosts']);
$types = '';
foreach($provider['types'] as $class) {
    $scopes = method_exists($class, 'serviceScope') ? preg_split('/\s+/', $class::serviceScope(), -1, PREG_SPLIT_NO_EMPTY) : [];
    $types .= \util\VString::insert('<tr><td class="text-nowrap">{:label}</td><td>{:scopes}</td></tr>', [
	'label' => \V::app()->html->escape(\V::t($class::$label)),
	'scopes' => implode(' ', array_map(fn($s) => '<code class="d-inline-block me-1">' . \V::app()->html->escape(str_replace($own, '', $s)) . '</code>', $scopes)),
    ]);
}

$body = \util\VString::insert('{:warning}<div id="{:container}"></div>
<h6 class="mt-3">{:atProvider}</h6>
<p class="small text-body-secondary mb-2">{:setup} {:docs}</p>
<label class="form-label mb-1">{:redirectLabel}</label>
<div class="d-flex gap-2 align-items-center mb-3"><code id="{:container}-uri" class="flex-fill p-2 border rounded text-break user-select-all">{:uri}</code><button type="button" class="btn btn-sm btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById(\'{:container}-uri\').textContent); this.innerHTML=\'<i class=&quot;bi bi-check2&quot;></i>\'" title="{:copy}"><i class="bi bi-clipboard"></i></button></div>
<div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr><th>{:type}</th><th>{:scopes}</th></tr></thead><tbody>{:types}</tbody></table></div>', [
    'warning' => !$connected ? '' : \util\VString::insert('<div class="alert alert-warning small py-2">{:text}</div>', [
	'text' => \V::app()->html->escape(\V::tn('{:n} credential is connected with this app: with another client ID it needs Connect again. A new secret changes nothing for it.',
	    '{:n} credentials are connected with this app: with another client ID they need Connect again. A new secret changes nothing for them.', $connected)),
    ]),
    'container' => $containerId,
    'atProvider' => \V::app()->html->escape(\V::t('At the provider')),
    'setup' => \V::app()->html->escape(\V::t($provider['setup'])),
    'docs' => $provider['docs'] === '' ? '' : \util\VString::insert('<a href="{:url}" target="_blank" no-pjax>{:text}</a>', [
	'url' => \V::app()->html->escape(\controllers\DocsController::pageUrl(...explode('/', $provider['docs']))),
	'text' => \V::app()->html->escape(\V::t('Step by step')),
    ]),
    'redirectLabel' => \V::app()->html->escape(\V::t('Redirect URI')),
    'uri' => \V::app()->html->escape(\models\credential\CredentialOAuth2::redirectUri()),
    'copy' => \V::app()->html->escape(\V::t('Copy')),
    'type' => \V::app()->html->escape(\V::t('Credential')),
    'scopes' => \V::app()->html->escape(\V::t('Permissions')),
    'types' => $types,
]);

$footer = \util\VString::insert('<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{:cancel}</button>
<button type="submit" form="{:form}" class="btn btn-primary">{:save}</button>', [
    'cancel' => \V::app()->html->escape(\V::t('Cancel')),
    'form' => $formId,
    'save' => \V::app()->html->escape(\V::t('Save')),
]);

$modal = new \sys\html\Modal([
    'title' => \V::app()->html->escape(\V::t('OAuth app: {:provider}', [ 'provider' => $provider['label'] ])),
    'body' => $body,
    'footer' => $footer,
]);
echo $modal->render();

\V::app()->cs->addPageScript("
+function() {
    const container = document.getElementById('{$containerId}');
    if (!container)
	return;

    const form = new app.smartform(container, {$js['schema']});
    form.render();
    form.setData({$js['values']});

    //errors returned by the server
    const errors = {$js['errors']};
    Object.keys(errors).forEach((key) => {
	const field = form.fields.find((f) => f.key === key);
	if (field)
	    field.setInvalid(errors[key]);
    });
}();
");
