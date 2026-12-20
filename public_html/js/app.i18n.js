if (!window.app)
    window.app = {};

/*
    CLD: 2026-12-21T10:00:00+02:00: the browser's translations, as \V::t / \V::tn on the server (sys\Translate): the English text is the key; window.app.i18n { lang, messages }
    comes from /lang/js (LangController, loaded before the page's scripts: layouts/_scripts.php), none in English. Loaded first: the other scripts may translate as they load.
    app.utils.t(text, params) and app.utils.tn(one, many, n, params), the texts as literals (lang::check --group=js and the page's catalog find them by their text);
    {:key} replaced by params[key] (a missing one stays). Romanian plurals: 1 | 0, 2-19 (and x01-x19) | 20+ ("20 de ..."). app.utils.locale: the language for dates and numbers
*/
window.app.i18n = Object.assign({ lang: document.documentElement.lang || 'en', messages: {} }, window.app.i18n || {});

window.app.utils = Object.assign(window.app.utils || {}, (function() {
    const i18n = window.app.i18n;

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
    };
})());
