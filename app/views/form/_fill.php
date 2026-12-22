<?php

/*
    a form to fill in (a Form trigger's page, a Human task):
	$form (util\FormSchema, normalized),
	$url (POST: JSON { answers }),
	$submitLabel;
    the server's answer: { ok, message, links } (the form gives way to the message; links: [ { label, url } ], optional: buttons below it, the first one the main one) or { error, errors: { key: message } } (shown at the fields)
*/

$id = 'qflows-fill-' . bin2hex(random_bytes(4));

$tpl = '
<div id="{:id}">
    <div class="qflows-fill-form"></div>
    <div class="d-flex gap-2 align-items-center mt-2">
	<button type="button" class="btn btn-primary qflows-fill-send"><i class="bi bi-send me-1"></i>{:submit}</button>
	<span class="small text-danger qflows-fill-msg"></span>
    </div>
</div>
';
echo \util\VString::insert($tpl, [
    'id' => $id,
    'submit' => \V::app()->html->escape($submitLabel),
]);

\V::app()->cs->addPageScript("(function() {
    const root = document.getElementById(" . \util\JSON::encode($id, JSON_UNESCAPED_UNICODE) . ");
    if (!root)
	return;

    const form = new app.smartform(root.querySelector('.qflows-fill-form'), Object.assign({}, " . \util\JSON::encode($form, JSON_UNESCAPED_UNICODE) . ", { method: 'post' }));
    form.render();
    const btn = root.querySelector('.qflows-fill-send');
    const msg = root.querySelector('.qflows-fill-msg');
    btn.addEventListener('click', async () => {
	msg.textContent = '';
	if (!form.validate()) {
	    msg.textContent = app.utils.t('Some fields need attention.');
	    return;
	}
	btn.disabled = true;
	try {
	    const res = await fetch(" . \util\JSON::encode($url, JSON_UNESCAPED_UNICODE) . ", {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
		    'X-Csrf-Token': document.querySelector('meta[name=csrf-token]')?.content || '' },
		body: JSON.stringify({ answers: form.getData() }),
	    });
	    const answer = await res.json().catch(() => ({ error: app.utils.t('The server did not answer as expected.') }));
	    if (answer.ok) {
		root.innerHTML = '';
		const done = document.createElement('div');
		done.className = 'alert alert-success mb-0';
		done.textContent = answer.message || app.utils.t('Sent.');
		root.appendChild(done);
		if (answer.links) {
		    const links = app.utils.el('div', 'd-flex flex-wrap gap-2 mt-3');
		    answer.links.forEach((l, i) => {
			const a = app.utils.el('a', 'btn text-truncate mw-100 ' + (i ? 'btn-secondary' : 'btn-primary'));
			a.href = l.url;
			a.textContent = l.label;
			links.appendChild(a);
		    });
		    root.appendChild(links);
		    links.firstChild.focus();
		}
		return;
	    }
	    Object.keys(answer.errors || {}).forEach((key) => {
		const field = form.fields.find((f) => f.key === key);
		if (field)
		    field.setInvalid(answer.errors[key]);
	    });
	    msg.textContent = answer.error || app.utils.t('Not sent ({:status})', { status: res.status });
	} catch (err) {
	    msg.textContent = app.utils.t('Not sent: {:error}', { error: err.message });
	}
	btn.disabled = false;
    });
})();");
