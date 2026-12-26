<?php
//CLD: 2026-12-26T23:30:00+02:00: the token just made, shown once (modal), with the API's address (V::createAbsoluteUrl) and a first call to copy
$url = \V::app()->createAbsoluteUrl('/api/v1');
$config = "curl -H 'Authorization: Bearer {$secret}' " . $url . '/workflows';
//the copy button of element {:id}
$copyTpl = "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"navigator.clipboard.writeText(document.getElementById('{:id}').textContent); this.innerHTML='<i class=\\'bi bi-check2\\'></i>'\" title='" . \V::app()->html->escape(\V::t('Copy')) . "'><i class='bi bi-clipboard'></i></button>";

$bodyTpl = '
<div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle me-1"></i>' . \V::t('Copy the token now: it is not shown again.') . '</div>
<label class="form-label mb-1">' . \V::t('Token') . ' <span class="text-muted">({:name})</span></label>
<div class="d-flex gap-2 align-items-center mb-3"><code id="api-token-value" class="flex-fill p-2 border rounded text-break user-select-all">{:secret}</code>{:copySecret}</div>
<label class="form-label mb-1">' . \V::t('Address') . '</label>
<div class="d-flex gap-2 align-items-center mb-3"><code id="api-token-url" class="flex-fill p-2 border rounded">{:url}</code>{:copyUrl}</div>
<label class="form-label mb-1">' . \V::t('Try it') . '</label>
<div class="d-flex gap-2 align-items-start"><pre id="api-token-config" class="flex-fill p-2 border rounded mb-0 small" style="white-space: pre-wrap; word-break: break-all">{:config}</pre>{:copyConfig}</div>
';
$body = \util\VString::insert($bodyTpl, [
    'name' => \V::app()->html->escape($token->name),
    'secret' => \V::app()->html->escape($secret),
    'copySecret' => \util\VString::insert($copyTpl, [ 'id' => 'api-token-value' ]),
    'url' => \V::app()->html->escape($url),
    'copyUrl' => \util\VString::insert($copyTpl, [ 'id' => 'api-token-url' ]),
    'config' => \V::app()->html->escape($config),
    'copyConfig' => \util\VString::insert($copyTpl, [ 'id' => 'api-token-config' ]),
]);

$modal = new \sys\html\Modal([
    'title' => \V::t('Token created'),
    'body' => $body,
    'footer' => "<button type='button' class='btn btn-primary' data-bs-dismiss='modal'>" . \V::t('Done') . "</button>",
]);
echo $modal->render();
