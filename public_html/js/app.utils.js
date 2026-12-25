if (!window.app)
    window.app = {};

/*
    CLD: 2026-12-25T08:23:33+02:00: the scripts' commons (app.utils), loaded first: the other scripts may use them, and translate, as they load.
    The browser's translations, as \V::t / \V::tn on the server (sys\Translate): the English text is the key; window.app.i18n { lang, messages }
    comes from /lang/js (LangController, loaded before the page's scripts: layouts/_scripts.php), none in English.
    app.utils.t(text, params) and app.utils.tn(one, many, n, params), the texts as literals (lang::check --group=js and the page's catalog find them by their text);
    {:key} replaced by params[key] (a missing one stays). Romanian plurals: 1 | 0, 2-19 (and x01-x19) | 20+ ("20 de ..."). app.utils.locale: the language for dates and numbers
*/
window.app.utils = (function() {
    var uidCounter = 0;

    const i18n = window.app.i18n || { lang: document.documentElement.lang || 'en', messages: {} };

    function insert(text, params) {
	return params ? String(text).replace(/\{:(\w+)\}/g, (m, key) => (key in params && params[key] !== null && params[key] !== undefined) ? String(params[key]) : m) : String(text);
    }

    function pluralForm(n) {
	n = Math.abs(n);
	if (i18n.lang === 'ro')
	    return n === 1 ? 0 : ((n === 0 || (n % 100 >= 1 && n % 100 <= 19)) ? 1 : 2);
	return n === 1 ? 0 : 1;
    }

    return {
	locale: i18n.lang,

	t: function(text, params) {
	    const tr = i18n.messages[text];
	    return insert(Array.isArray(tr) ? (tr[0] ?? text) : (tr ?? text), params);
	},

	tn: function(one, many, n, params) {
	    params = Object.assign({ n: n }, params || {});
	    let forms = i18n.messages[one] ?? [ one, many ];
	    if (!Array.isArray(forms))
		forms = [ forms ];
	    return insert(forms[Math.min(pluralForm(Number(n) || 0), forms.length - 1)], params);
	},

	uid: function(prefix) {
	    uidCounter++;
	    return (prefix || 'fld') + '-' + uidCounter;
	},

	//toast display utility
	toast: function(data) {
	    const defaults = {
		type: 'info',
		delay: 3000,
		title: '',
		body: '',
	    }

    	    data = $.extend({}, defaults, data);

	    //CLD: 2026-11-15T15:00:00+02:00: compact (.toast-compact, theme local/_toast.scss): one row, the type's icon and color (error: danger), the title in bold followed
	    //by the text, a small close button; errors are announced at once (role alert), the others politely (role status)
	    const kinds = {
		success: [ 'bi-check-circle-fill', 'text-success' ],
		error: [ 'bi-x-circle-fill', 'text-danger' ],
		warning: [ 'bi-exclamation-triangle-fill', 'text-warning' ],
		info: [ 'bi-info-circle-fill', 'text-info' ],
	    };
	    const [ icon, color ] = kinds[data.type] || kinds.info;
	    const live = data.type === 'error' ? 'role="alert" aria-live="assertive"' : 'role="status" aria-live="polite"';

	    var toast = $(`<div class="toast toast-compact" ${live} aria-atomic="true" data-bs-autohide="true" data-bs-delay="${data.delay}">
		<div class="toast-row">
		    <i class="bi ${icon} ${color} toast-icon" aria-hidden="true"></i>
		    <div class="toast-text">${data.title ? `<strong>${data.title}</strong>` : ''}${data.title && data.body ? ' ' : ''}${data.body ? `<span class="toast-msg">${data.body}</span>` : ''}</div>
		    <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="${app.utils.t('Close')}"></button>
		</div>
	    </div>`);
	    //removed once hidden: the stack keeps only the toasts on screen
	    toast[0].addEventListener('hidden.bs.toast', () => toast.remove());

	    $(toast).appendTo($('.toast-container'))
	    bootstrap.Toast.getOrCreateInstance(toast[0]).show();
	},

	//a toast of plain texts (escaped), shown 5 s: type error, warning, success, info
	toastText: function(type, title, body) {
	    this.toast({ type: type, title: this.escapeHtml(title), body: this.escapeHtml(body), delay: 5000 });
	},

	//the page's CSRF token (<meta name=csrf-token>), for the X-Csrf-Token header of a POST
	csrf: function() {
	    return document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
	},

	//CLD: 2026-11-28T16:00:00+02:00: a POST to the app as an ajax request (the CSRF token in the X-Csrf-Token header, with X-Requested-With: sys\BaseController::validateRequest),
	//its JSON answer. data: FormData, URLSearchParams or a string as they are, an object as a form (jQuery.param: nested values as a[b]=...); options: signal (an AbortController's).
	//Resolves with the answer ({} when empty); rejects with an Error whose message is the answer's `error` (else 'the server answered <status>'), with status and data (the
	//answer, {} when none) on it; an aborted one rejects with the AbortError
	post: async function(url, data, options) {
	    const headers = { 'X-Csrf-Token': app.utils.csrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' };
	    let body = data;
	    if (data && typeof data === 'object' && !(data instanceof FormData) && !(data instanceof URLSearchParams)) {
		body = $.param(data);
		headers['Content-Type'] = 'application/x-www-form-urlencoded; charset=UTF-8';
	    }
	    const res = await fetch(url, { method: 'POST', body: body, credentials: 'same-origin', signal: options && options.signal, headers: headers });
	    const text = await res.text();
	    let answer = null;
	    try {
		answer = text ? JSON.parse(text) : {};
	    } catch (e) {}
	    if (!res.ok || answer === null || typeof answer !== 'object') {
		const err = new Error((answer && answer.error) || (res.ok ? app.utils.t('the server did not answer JSON') : app.utils.t('the server answered {:status}', { status: res.status })));
		err.status = res.status;
		err.data = answer && typeof answer === 'object' ? answer : {};
		throw err;
	    }
	    return answer;
	},

	//a Bootstrap badge: <span class='badge text-bg-COLOR'>label</span>, the label escaped; color: success, danger, primary, info, warning, secondary
	badge: function(color, label) {
	    return `<span class='badge text-bg-${color}'>${this.escapeHtml(label)}</span>`;
	},

	//create a DOM element with given className and attributes
	el: function (tag, className, attrs) {
	    const n = document.createElement(tag);
	    if (className)
		n.className = className;
	    if (attrs) {
		for (const k in attrs)
		    n.setAttribute(k, attrs[k]);
	    }
	    return n;
	},

	//any value (null/undefined -> '', numbers -> text) and single quotes too, so the files' own esc() helpers could go
	escapeHtml: function(s) {
	    return String(s ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
	},
    };
})();
