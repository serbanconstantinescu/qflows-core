<?php

namespace controllers;

//CLD: 2026-12-21T10:00:00+02:00: the browser's translations (sys\Translate::jsCatalog): /lang/js?l=<lang>&v=<version> sets window.app.i18n (app.utils.js reads it), a year in the
//browser's cache (a new version, a new address: layouts/_scripts.php). Public: the sign-in pages use it too; a language not offered: none (English)
class LangController extends \sys\BaseController {

    public function js($req, $resp) {
	$tr = \V::app()->translate;
	$lang = (string)($req->query['l'] ?? '');
	if (!isset($tr->languages[$lang]))
	    $lang = \sys\Translate::DEFAULT;
	$i18n = [ 'lang' => $lang, 'messages' => (object)$tr->jsCatalog($lang) ];
	//the session's no-cache headers (PHP's session cache limiter) left out: this answer is the same for everyone
	foreach([ 'Cache-Control', 'Expires', 'Pragma' ] as $h)
	    header_remove($h);
	$resp->addHeader('Content-Type', 'text/javascript; charset=utf-8');
	$resp->addHeader('Cache-Control', 'public, max-age=31536000, immutable');
	$resp->write('window.app = window.app || {}; window.app.i18n = ' . json_encode($i18n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ";\n", true);
    }
}
