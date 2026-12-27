<?php
/*
    the SAML single sign-on settings page (SamlController::settings): the settings (app.smartform of plugins\Saml\models\SamlSettings, in sections; posted
    as one JSON value `settings_json`: the groups' rows are an edit grid), Import of the IdP's metadata into the form (SamlController::import: nothing saved), the details of
    this service provider for the IdP (entity ID, ACS URL, metadata, certificate: Renew), Test sign-in (saved settings), the SSO users of the account (Unlink)
*/
use plugins\Saml\models\SamlSettings;

$this->pageTitle = \V::t('SAML single sign-on');

$containerId = 'saml-settings-' . uniqid();
$formId = $containerId . '-form';

//the form's fields, with the section titles before their first field
$sections = [ 'idpMetadataUrl' => \V::t('Identity provider (IdP)'), 'spEntityId' => \V::t('This application (service provider)'), 'attrEmail' => \V::t('Attributes'),
    'groupMap' => \V::t('Groups and roles'), 'provision' => \V::t('Who signs in') ];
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
    'schema' => [ 'id' => $formId, 'action' => \V::app()->createUrl('/Saml/saml/settings'), 'method' => 'post', 'fields' => $fields ],
    'values' => \util\SmartForm::modelValues($settings),
    'errors' => (object)$errors,
    'importUrl' => \V::app()->createUrl('/Saml/saml/import'),
]);

//the SP's details for the IdP; the certificate's end is shown in the account's date format (util\Format::date)
$expires = $settings->spCertExpires();
$details = [
    'Entity ID (Identifier, Audience)' => $settings->spEntityId(),
    'ACS URL (Reply URL, single sign-on URL)' => $settings->acsUrl(),
    'Metadata URL' => $settings->metadataUrl(),
    //the link that starts a sign-in at the IdP (e.g. a bookmark of the account's people)
    'Sign-in link of the account' => \V::app()->createAbsoluteUrl('/sso/start/' . $settings->aid),
];

\V::app()->cs->addPageScript("+function(o) {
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
    document.querySelectorAll('[data-saml-save]').forEach((b) => b.addEventListener('click', (e) => {
	e.preventDefault();
	form.requestSubmit();
    }));

    //Import: the IdP's metadata (the URL of the form, or pasted) into the form's IdP fields
    const out = document.getElementById(o.containerId + '-result');
    document.getElementById(o.containerId + '-import').addEventListener('click', () => {
	out.className = 'mt-3 small text-muted';
	out.innerHTML = '<span class=\"spinner-border spinner-border-sm me-1\"></span>Reading&hellip;';
	$.ajax({
	    url: o.importUrl,
	    method: 'POST',
	    dataType: 'json',
	    headers: { 'X-Csrf-Token': $('meta[name=csrf-token]').attr('content') },
	    data: { url: sf.getData().idpMetadataUrl || '', xml: document.getElementById(o.containerId + '-xml').value },
	}).done((r) => {
	    if (r.ok)
		sf.setData(r.values);
	    out.className = 'mt-3 alert small ' + (r.ok ? 'alert-success' : 'alert-warning');
	    out.innerHTML = (r.lines || []).map((l) => `<div class=\"text-break\">\${app.utils.escapeHtml(l)}</div>`).join('');
	}).fail((x, s) => {
	    out.className = 'mt-3 alert alert-danger small';
	    out.textContent = (x.responseJSON && x.responseJSON.error) || app.utils.t('The import did not run ({:status})', { status: x.status || s });
	});
    });

    //copy a detail
    document.querySelectorAll('[data-saml-copy]').forEach((b) => b.addEventListener('click', () => {
	navigator.clipboard?.writeText(b.dataset.samlCopy).then(() => {
	    b.innerHTML = '<i class=\"bi bi-check2\"></i>';
	    setTimeout(() => { b.innerHTML = '<i class=\"bi bi-clipboard\"></i>'; }, 1500);
	});
    }));
}({$js});");
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('SAML single sign-on') ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <div class="d-flex align-items-center w-100 align-items-top">
	<div>
	    <h5><?= \V::t('SAML single sign-on') ?></h5>
	    <span class="text-muted"><?= \V::t('The people of the account sign in at your identity provider (Microsoft Entra ID, Okta, Google Workspace, ADFS, Keycloak, ...); their role comes from their groups') ?></span>
	</div>
	<div class="flex-fill"></div>
	<button type="button" class="btn btn-primary" data-saml-save><?= \V::t('Save') ?></button>
    </div>

    <div class="row pt-4 g-4">
	<div class="col-xl-8">
	    <div id="<?= $containerId ?>"></div>
	    <div class="pt-2">
		<button type="button" class="btn btn-primary" data-saml-save><?= \V::t('Save') ?></button>
	    </div>
	</div>

	<div class="col-xl-4">
	    <div class="card mb-4">
		<div class="card-body">
		    <h6 class="card-title"><?= \V::t('For the identity provider') ?></h6>
		    <p class="small text-muted"><?= \V::t('Register this application at the IdP with its metadata, or with these values.') ?></p>
		    <?php foreach($details as $label => $value): ?>
			<div class="small text-muted"><?= \V::app()->html->escape($label) ?></div>
			<div class="d-flex align-items-start gap-1 mb-2">
			    <code class="small text-break flex-fill"><?= \V::app()->html->escape($value) ?></code>
			    <button type="button" class="btn btn-sm btn-link p-0" title="<?= \V::app()->html->escape(\V::t('Copy')) ?>" data-saml-copy="<?= \V::app()->html->escape($value) ?>"><i class="bi bi-clipboard"></i></button>
			</div>
		    <?php endforeach; ?>
		    <div class="small text-muted"><?= \V::t('NameID format') ?></div>
		    <div class="small mb-3"><?= \V::app()->html->escape(SamlSettings::NAMEID_FORMATS[$settings->nameIdFormat] ?? $settings->nameIdFormat) ?></div>
		    <div class="small text-muted"><?= \V::t('Certificate (signing, encryption)') ?></div>
		    <div class="small mb-3"><?= \V::t('Valid until {:date}', [ 'date' => $expires ? \V::app()->html->escape(\util\Format::date($expires)) : '?' ]) ?></div>
		    <div class="d-flex flex-wrap gap-2">
			<a class="btn btn-sm btn-outline-primary" href="<?= \V::app()->html->escape($settings->metadataUrl() . '?download=1') ?>"><i class="bi bi-download me-1"></i><?= \V::t('Metadata') ?></a>
			<a class="btn btn-sm btn-outline-primary" href="<?= \V::app()->html->escape('data:application/x-pem-file;base64,' . base64_encode((string)$settings->spCert)) ?>" download="sp-certificate.pem"><i class="bi bi-file-earmark-lock me-1"></i><?= \V::t('Certificate') ?></a>
			<a class="btn btn-sm btn-outline-danger" href="<?= \V::app()->createUrl('/Saml/saml/renew') ?>" data-method="post"
			    data-confirm="<?= \V::app()->html->escape('Make a new certificate? Sign-ins fail until the IdP has the new metadata (or certificate) when it checks signed requests or encrypts the assertions') ?>"><i class="bi bi-arrow-repeat me-1"></i><?= \V::t('Renew') ?></a>
		    </div>
		</div>
	    </div>

	    <div class="card">
		<div class="card-body">
		    <h6 class="card-title"><?= \V::t('Import the IdP\'s metadata') ?></h6>
		    <p class="small text-muted"><?= \V::t('From the IdP metadata URL of the form, or pasted here. It fills the IdP fields; nothing is saved.') ?></p>
		    <textarea class="form-control form-control-sm mb-2 font-monospace" rows="3" id="<?= $containerId ?>-xml" placeholder="<?= \V::app()->html->escape(\V::t('<EntityDescriptor ...> (optional)')) ?>" spellcheck="false"></textarea>
		    <button type="button" class="btn btn-sm btn-outline-primary" id="<?= $containerId ?>-import"><i class="bi bi-cloud-download me-1"></i><?= \V::t('Import') ?></button>
		    <div id="<?= $containerId ?>-result"></div>
		    <hr>
		    <h6 class="card-title"><?= \V::t('Test the sign-in') ?></h6>
		    <p class="small text-muted"><?= \V::t('With the saved settings, on or off: you sign in at the IdP, and see what the sign-in would do here. Nobody is signed in, nothing is saved.') ?></p>
		    <a class="btn btn-sm btn-outline-primary" href="<?= \V::app()->createUrl('/Saml/saml/test') ?>" target="_blank" rel="noopener"><i class="bi bi-person-check me-1"></i><?= \V::t('Test sign-in') ?></a>
		</div>
	    </div>
	</div>
    </div>

    <div class="pt-4">
	<h6><?= \V::t('SSO users ({:n})', [ 'n' => count($links) ]) ?></h6>
	<?php if (!$links): ?>
	<p class="text-muted small"><?= \V::t('None yet: people become SSO users at their first single sign-on.') ?></p>
	<?php else: ?>
	<div class="table-responsive">
	    <table class="table table-sm align-middle small">
		<thead><tr><th><?= \V::t('User') ?></th><th><?= \V::t('Email') ?></th><th><?= \V::t('Subject (NameID)') ?></th><th><?= \V::t('Last sign-in') ?></th><th></th></tr></thead>
		<tbody>
		<?php foreach($links as [ 'user' => $u, 'link' => $l ]): ?>
		    <tr>
			<td><?= \V::app()->html->escape((string)$u) ?><?= $u->state !== 'active' ? ' <span class="badge text-bg-secondary">' . \V::app()->html->escape($u->state) . '</span>' : '' ?></td>
			<td><?= \V::app()->html->escape($u->email) ?></td>
			<td class="text-break"><?= \V::app()->html->escape($l->subject) ?></td>
			<td><?= $l->synced_at ? \V::app()->html->escape($l->schema['synced_at']->display()) : '' ?></td>
			<td class="text-end">
			    <a class="btn btn-sm btn-outline-danger" href="<?= \V::app()->createUrl('/Saml/saml/unlink', [ 'id' => $u->_id ]) ?>" data-method="post"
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
