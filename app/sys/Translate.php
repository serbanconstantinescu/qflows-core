<?php

namespace sys;

/*
    CLD: 2026-12-20T14:00:00+02:00: the translations (\V::t, \V::tn): the English text is the key, a language's catalog gives its translation; a text missing from it stays in English.
    Catalogs: app/data/lang/<lang>.php and each enabled plugin's plugins/<P>/lang/<lang>.php, PHP files returning [ english => translation ] (a plural: [ english singular =>
    [ its forms, by the language's plural rule ] ]); read once per language and request (a plugin's entry wins over the core's).
    The language: the signed-in user's (User language), else the account's (Account language): sys\Boot::after_user_login; before signing in, and on public pages, the
    browser's (Accept-Language); outside the web (daemon, console) English unless the code chooses one (with(): e.g. an email in its recipient's language).
    The languages offered: app.languages (code => name in that language). The execution log and the audit log are written in English
    CLD: 2026-12-21T10:00:00+02:00: the browser's texts (app.utils.t / tn in public_html/js, app.utils.js): the same catalogs; the page loads the entries its scripts use from
    LangController::js (jsCatalog), cached by the browser under jsVersion
*/
class Translate {
    const DEFAULT = 'en';

    //the language in use
    public $lang = self::DEFAULT;
    //code => name, in that language
    public $languages = [ self::DEFAULT => 'English' ];

    //lang => [ english => translation ], read on first use
    private $catalogs = [];

    public function __construct($config = []) {
	if (!empty(\V::app()->config('app.languages')))
	    $this->languages = \V::app()->config('app.languages');
	if (\V::app()->config('app.mode') === 'web')
	    $this->use($this->fromBrowser((string)(\V::app()->request->headers['accept-language'] ?? '')));
    }

    //$lang in use from now on; one not offered: English
    public function use($lang) {
	$this->lang = isset($this->languages[(string)$lang]) ? (string)$lang : self::DEFAULT;
    }

    //$fn run in language $lang (e.g. an email to someone else), the language in use restored after; returns what $fn returns
    public function with($lang, callable $fn) {
	$prev = $this->lang;
	$this->use($lang);
	try {
	    return $fn();
	} finally {
	    $this->lang = $prev;
	}
    }

    //the first offered language of an Accept-Language header, by its q values (e.g. "ro-RO,ro;q=0.9,en;q=0.8"); none: English
    public function fromBrowser($header) {
	$best = [ self::DEFAULT, -1.0 ];
	foreach(explode(',', $header) as $i => $part) {
	    $p = array_map('trim', explode(';', $part));
	    $code = strtolower(explode('-', $p[0])[0]);
	    $q = 1.0;
	    foreach(array_slice($p, 1) as $param)
		if (str_starts_with($param, 'q='))
		    $q = (float)substr($param, 2);
	    //the earlier one wins at equal q
	    if (isset($this->languages[$code]) && $q > $best[1])
		$best = [ $code, $q ];
	}
	return $best[0];
    }

    public function t($message, $params = []) {
	$tr = $this->catalog($this->lang)[$message] ?? $message;
	return \util\VString::insert(is_array($tr) ? (string)($tr[0] ?? $message) : (string)$tr, $params);
    }

    //$one or $many by $n (also given to the text as {:n}); a translation's forms by the language's plural rule
    public function tn($one, $many, $n, $params = []) {
	$params += [ 'n' => $n ];
	$forms = $this->catalog($this->lang)[$one] ?? [ $one, $many ];
	if (!is_array($forms))
	    $forms = [ $forms ];
	$i = min(static::pluralForm($this->lang, (int)$n), count($forms) - 1);
	return \util\VString::insert((string)$forms[$i], $params);
    }

    //the index of the plural form for $n: English 1 | other; Romanian 1 | 0, 2-19 (and x01-x19) | other ("20 de ...")
    public static function pluralForm($lang, $n) {
	$n = abs($n);
	if ($lang === 'ro')
	    return $n == 1 ? 0 : (($n == 0 || ($n % 100 >= 1 && $n % 100 <= 19)) ? 1 : 2);
	return $n == 1 ? 0 : 1;
    }

    //the catalog of $lang: the core's, then the enabled plugins'; English: none
    public function catalog($lang) {
	if ($lang === self::DEFAULT)
	    return [];
	if (isset($this->catalogs[$lang]))
	    return $this->catalogs[$lang];

	$files = [ BASE . "/app/data/lang/$lang.php" ];
	foreach((array)\V::app()->config('modules') as $m)
	    $files[] = BASE . "/app/plugins/$m/lang/$lang.php";
	$catalog = [];
	foreach($files as $f)
	    if (is_file($f) && is_array($c = require $f))
		$catalog = $c + $catalog;
	return $this->catalogs[$lang] = $catalog;
    }

    //the scripts whose app.utils.t / tn texts the browser gets (jsCatalog, lang::check --group=js): public_html/js/app*.js and the enabled plugins' js/*.js
    //CLD: 2026-12-21T10:00:00+02:00: and the views and layouts (their page scripts call app.utils.t too)
    public static function jsFiles() {
	$files = glob(BASE . '/public_html/js/app*.js') ?: [];
	$dirs = [ BASE . '/app/views', BASE . '/app/layouts' ];
	foreach((array)\V::app()->config('modules') as $m) {
	    $files = array_merge($files, glob(BASE . "/app/plugins/$m/js/*.js") ?: []);
	    $dirs[] = BASE . "/app/plugins/$m/views";
	}
	foreach($dirs as $dir)
	    if (is_dir($dir))
		foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f)
		    if (str_ends_with($f->getFilename(), '.php'))
			$files[] = $f->getPathname();
	return $files;
    }

    //the texts of $source's app.utils.t('…') and app.utils.tn('…', '…', n) calls (literals only: a text made at run time is not found) -> [ text => line ]
    public static function jsTexts($source) {
	$lit = '\s*(\'(?:\\\\.|[^\'\\\\\n])*\'|"(?:\\\\.|[^"\\\\\n])*")';
	preg_match_all("/app\\.utils\\.tn?\\($lit(?:\\s*,$lit)?/", $source, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
	$out = [];
	foreach($m as $call) {
	    //tn: the singular is the key, its plural is in the catalog's entry
	    $q = $call[1][0];
	    $text = json_decode($q[0] === '"' ? $q : '"' . preg_replace([ "/\\\\'/", '/(?<!\\\\)"/' ], [ "'", '\\"' ], substr($q, 1, -1)) . '"');
	    if (is_string($text))
		$out[$text] ??= substr_count(substr($source, 0, $call[0][1]), "\n") + 1;
	}
	return $out;
    }

    //the entries of $lang's catalog the scripts use (jsFiles)
    public function jsCatalog($lang) {
	$texts = [];
	foreach(static::jsFiles() as $f)
	    $texts += static::jsTexts((string)file_get_contents($f));
	return array_intersect_key($this->catalog($lang), $texts);
    }

    //changes with the catalogs and the scripts: the address of LangController::js, which the browser keeps a year
    public function jsVersion($lang) {
	$files = array_merge([ BASE . "/app/data/lang/$lang.php" ], static::jsFiles());
	foreach((array)\V::app()->config('modules') as $m)
	    $files[] = BASE . "/app/plugins/$m/lang/$lang.php";
	return substr(md5($lang . implode(',', array_map(fn($f) => $f . @filemtime($f), $files))), 0, 12);
    }
}
