<?php
/*
    the LDAP sign-in settings page (LdapController::settings): the settings (app.smartform of models\LdapSettings, in sections; posted as one JSON
    value `settings_json`: the groups' rows are an edit grid), Test connection and Try a sign-in (LdapController::test, with the form's values: nothing saved), the LDAP users
    of the account (Unlink). The empty attribute / filter fields show the chosen directory's usual values
*/
use models\LdapSettings;

$this->pageTitle = \V::t('LDAP sign-in');

$containerId = 'ldap-settings-' . uniqid();
$formId = $containerId . '-form';

//the form's fields, with the section titles before their first field
$sections = [ 'directory' => \V::t('Server'), 'userFilter' => \V::t('People'), 'groupSource' => \V::t('Groups'), 'provision' => \V::t('Who signs in') ];
$fields = [];
foreach(\util\SmartForm::modelFields($settings) as $f) {
    if (isset($sections[$f['key']])) {
	$fields[] = [ 'type' => 'divider' ];
	$fields[] = [ 'type' => 'title', 'text' => $sections[$f['key']] ];
    }
    $fields[] = $f;
}

$errors = [];
foreach((array)$settings->errors() as $key => $messages)
    $errors[strtok((string)$key, '.')] = is_array($messages) ? (string)reset($messages) : (string)$messages;

$js = \util\JSON::encode([
    'containerId' => $containerId,
    'schema' => [ 'id' => $formId, 'action' => \V::app()->createUrl('/ldap/settings'), 'method' => 'post', 'fields' => $fields ],
    'values' => \util\SmartForm::modelValues($settings),
    'errors' => (object)$errors,
    'defaults' => LdapSettings::DEFAULTS,
    'testUrl' => \V::app()->createUrl('/ldap/test'),
]);

//nowdoc: the script's text as is
\V::app()->cs->addPageScript("+function(o) {" . <<<'JS'
    const container = document.getElementById(o.containerId);
    if (!container)
	return;
    const sf = new app.smartform(container, o.schema);
    sf.render();
    sf.setData(o.values);
    Object.keys(o.errors).forEach((key) => {
	const field = sf.fields.find((f) => f.key === key);
	if (field)
	    field.setInvalid(o.errors[key]);
    });
    const form = container.querySelector('form');

    //the whole form as one JSON value (the edit grid's rows are not inputs of the form)
    const hidden = document.createElement('input');
    hidden.type = 'hidden';
    hidden.name = 'settings_json';
    form.appendChild(hidden);
    form.addEventListener('submit', () => {
	hidden.value = JSON.stringify(sf.getData());
    });
    document.querySelectorAll('[data-ldap-save]').forEach((b) => b.addEventListener('click', (e) => {
	e.preventDefault();
	form.requestSubmit();
    }));

    //the empty fields show the directory's usual values
    const placeholders = () => {
	const d = o.defaults[(form.querySelector('[name=directory]') || {}).value === 'ad' ? 'ad' : 'openldap'];
	Object.keys(d).forEach((key) => {
	    const input = form.querySelector(`[name=${key}]`);
	    if (input)
		input.placeholder = d[key];
	});
    };
    form.querySelector('[name=directory]')?.addEventListener('change', placeholders);
    placeholders();

    //Test connection / Try a sign-in: the form's values (not saved)
    const out = document.getElementById(o.containerId + '-result');
    const test = (mode) => {
	out.className = 'mt-3 small text-muted';
	out.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Trying&hellip;';
	$.ajax({
	    url: o.testUrl,
	    method: 'POST',
	    dataType: 'json',
	    headers: { 'X-Csrf-Token': $('meta[name=csrf-token]').attr('content') },
	    data: { mode, settings_json: JSON.stringify(sf.getData()), login: document.getElementById(o.containerId + '-login').value,
		password: document.getElementById(o.containerId + '-password').value },
	}).done((r) => {
	    out.className = 'mt-3 alert small ' + (r.ok ? 'alert-success' : 'alert-warning');
	    out.innerHTML = (r.lines || []).map((l) => `<div>${app.utils.escapeHtml(l)}</div>`).join('');
	}).fail((x, s) => {
	    out.className = 'mt-3 alert alert-danger small';
	    out.textContent = (x.responseJSON && x.responseJSON.error) || app.utils.t('The test did not run ({:status})', { status: x.status || s });
	});
    };
    document.getElementById(o.containerId + '-test').addEventListener('click', () => test('connection'));
    document.getElementById(o.containerId + '-try').addEventListener('click', () => test('signin'));
JS . "}({$js});");
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('LDAP sign-in') ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <div class="d-flex align-items-center w-100 align-items-top">
	<div>
	    <h5><?= \V::t('LDAP sign-in') ?></h5>
	    <span class="text-muted"><?= \V::t('The people of the account sign in with their directory (Active Directory, OpenLDAP, ...) name and password; their role comes from their groups') ?></span>
	</div>
	<div class="flex-fill"></div>
	<button type="button" class="btn btn-primary" data-ldap-save><?= \V::t('Save') ?></button>
    </div>

    <div class="row pt-4 g-4">
	<div class="col-xl-8">
	    <div id="<?= $containerId ?>"></div>
	    <div class="pt-2">
		<button type="button" class="btn btn-primary" data-ldap-save><?= \V::t('Save') ?></button>
	    </div>
	</div>

	<div class="col-xl-4">
	    <div class="card">
		<div class="card-body">
		    <h6 class="card-title"><?= \V::t('Try the settings') ?></h6>
		    <p class="small text-muted"><?= \V::t('With the values of the form, saved or not. Trying a sign-in signs nobody in and saves nothing.') ?></p>
		    <button type="button" class="btn btn-sm btn-outline-primary" id="<?= $containerId ?>-test"><i class="bi bi-plug me-1"></i><?= \V::t('Test connection') ?></button>
		    <hr>
		    <input type="text" class="form-control form-control-sm mb-2" id="<?= $containerId ?>-login" placeholder="<?= \V::app()->html->escape(\V::t('name (as typed at sign-in)')) ?>" autocomplete="off">
		    <input type="password" class="form-control form-control-sm mb-2" id="<?= $containerId ?>-password" placeholder="<?= \V::app()->html->escape(\V::t('password')) ?>" autocomplete="new-password">
		    <button type="button" class="btn btn-sm btn-outline-primary" id="<?= $containerId ?>-try"><i class="bi bi-person-check me-1"></i><?= \V::t('Try a sign-in') ?></button>
		    <div id="<?= $containerId ?>-result"></div>
		    <p class="small text-muted mt-3 mb-0"><?= \util\ldap\Client::autoDriver() === 'ext' ? \V::t('Connection: PHP\'s ldap extension') : \V::t('Connection: built-in client (PHP\'s ldap extension is not loaded)') ?></p>
		</div>
	    </div>
	</div>
    </div>

    <div class="pt-4">
	<h6><?= \V::t('LDAP users ({:n})', [ 'n' => count($links) ]) ?></h6>
	<?php if (!$links): ?>
	<p class="text-muted small"><?= \V::t('None yet: people become LDAP users at their first LDAP sign-in.') ?></p>
	<?php else: ?>
	<div class="table-responsive">
	    <table class="table table-sm align-middle small">
		<thead><tr><th><?= \V::t('User') ?></th><th><?= \V::t('Email') ?></th><th><?= \V::t('Directory name') ?></th><th><?= \V::t('DN') ?></th><th><?= \V::t('Last sign-in') ?></th><th></th></tr></thead>
		<tbody>
		<?php foreach($links as [ 'user' => $u, 'link' => $l ]): ?>
		    <tr>
			<td><?= \V::app()->html->escape($u) ?><?= $u->state !== 'active' ? ' <span class="badge text-bg-secondary">' . \V::app()->html->escape($u->state) . '</span>' : '' ?></td>
			<td><?= \V::app()->html->escape($u->email) ?></td>
			<td><?= \V::app()->html->escape($l->login) ?></td>
			<td class="text-break"><?= \V::app()->html->escape($l->dn) ?></td>
			<td><?= $l->synced_at ? \V::app()->html->escape($l->schema['synced_at']->display()) : '' ?></td>
			<td class="text-end">
			    <a class="btn btn-sm btn-outline-danger" href="<?= \V::app()->createUrl('/ldap/unlink', [ 'id' => $u->_id ]) ?>" data-method="post"
				data-confirm="<?= \V::app()->html->escape('Unlink ' . \V::app()->html->escape($u) . '? The user then signs in with a password of this application (set with "Forgot username or password?")') ?>"><i class="bi bi-link-45deg me-1"></i><?= \V::t('Unlink') ?></a>
			</td>
		    </tr>
		<?php endforeach; ?>
		</tbody>
	    </table>
	</div>
	<?php endif; ?>
    </div>
</div>
