<?php

namespace commands;

/*
    CLD: 2026-12-20T14:00:00+02:00: the translations' catalogs (sys\Translate) against the code. Run as the app's user, in app/commands (or app/v from the app's folder).

	../v lang::check [--lang=ro] [--plugin=<P>|--core] [--group=ui|schemas|js|emails] [--missing] [--unused] [--stub]
	    the texts the code gives to translate, by where they are, against the catalog of --lang (default: every language offered but English):
		ui        \V::t('…') and \V::tn('…', '…'): a literal text as the first argument (tn: the singular, its entry holds every form), not built by concatenation
		schemas   the forms' texts (the steps, triggers, credentials and the other models): what each registered model's schema shows, built here as for
			  nobody signed in (a step's config form, a nested field's fields): label, help, the choices' labels (Field_select::choiceLabels), ui's
			  placeholder / addLabel / emptyText / group / title / section, the rules' messages, the filters' operators; a step's and a credential's
			  name and group; and the 'label' / 'help' / 'placeholder' / 'message' => '…' literals in models/ (forms built from the database)
		js        app.utils.t('…') and app.utils.tn('…', '…') in the browser's scripts (sys\Translate::jsTexts): the core's public_html/js/app*.js,
			  a plugin's js/*.js, and the views' and layouts' page scripts
		emails    the system emails (data\SysEmails, util\EmailSend::system): each one's subject, preheader and the paragraphs of its html; the core's as
			  data\SysEmails declares them, a plugin's those its Plugin.php adds (CLD: 2026-12-21T12:00:00+02:00)
	    --group: only those texts (--unused still compares the catalog with every group);
	    the core (app/, its catalog data/lang/<lang>.php) and each enabled plugin (plugins/<P>/, its catalog plugins/<P>/lang/<lang>.php: its texts that the core's
	    catalog does not have);
	    --missing lists the texts without a translation; --unused the catalog's entries the code no longer has; --stub prints the missing ones as entries to add to
	    the catalog (PHP, the translation empty). Exits with 1 when a text has no translation (--missing, --stub) or an entry is unused (--unused)

    The texts the code builds (a variable, concatenation) are not found: write them as \V::t('… {:name} …', [ 'name' => … ])
*/
class LangCommand extends \sys\BaseController {

    public function check($req = null, $resp = null) {
	$params = $req->params ?? [];
	$offered = array_diff(array_keys((array)\V::app()->config('app.languages')), [ \sys\Translate::DEFAULT ]);
	$langs = isset($params['lang']) ? [ (string)$params['lang'] ] : $offered;
	foreach($langs as $l)
	    if (!in_array($l, $offered, true)) {
		echo "not a language offered (app.languages): {$l}\n";
		exit(1);
	    }

	//where: name => [ folder, catalog folder ]; the core's folder without the plugins
	$parts = [];
	if (!isset($params['plugin']))
	    $parts['core'] = [ BASE . '/app', BASE . '/app/data/lang' ];
	if (!isset($params['core']))
	    foreach((array)\V::app()->config('modules') as $m)
		if (!isset($params['plugin']) || $params['plugin'] === $m)
		    $parts[$m] = [ BASE . "/app/plugins/$m", BASE . "/app/plugins/$m/lang" ];
	if (empty($parts)) {
	    echo "no such plugin enabled: {$params['plugin']}\n";
	    exit(1);
	}

	//the forms' texts by part (built once, in English); the system emails' texts by part
	$schemas = $this->schemaTexts();
	$emails = $this->emailTexts();

	$failed = false;
	foreach($langs as $lang) {
	    $core = is_file($f = BASE . "/app/data/lang/$lang.php") ? (array)require $f : [];
	    foreach($parts as $name => [ $dir, $catDir ]) {
		$catalog = is_file($f = "$catDir/$lang.php") ? (array)require $f : [];
		//a plugin's texts: its own catalog, else the core's
		$known = $name === 'core' ? $catalog : $catalog + $core;
		$texts = $this->texts($dir, $name === 'core');
		$texts['schemas'] = ($schemas[$name] ?? []) + $texts['schemas'];
		$texts['emails'] = $emails[$name] ?? [];
		//the core's texts are not a plugin's
		if ($name !== 'core')
		    $texts['schemas'] = array_diff_key($texts['schemas'], $schemas['core'] ?? []);
		ksort($texts['schemas']);

		$found = [];
		$missing = [];
		foreach($texts as $group => $list) {
		    foreach(array_keys($list) as $text)
			$found[$text] = true;
		    if (isset($params['group']) && $params['group'] !== $group)
			continue;
		    $done = 0;
		    foreach($list as $text => $where) {
			if (isset($known[$text]) && $known[$text] !== '' && $known[$text] !== [])
			    $done++;
			else
			    $missing[$text] = $where;
		    }
		    printf("%-4s %-16s %-8s %5d texts, %5d translated, %5d missing\n", $lang, $name, $group, count($list), $done, count($list) - $done);
		}

		if (isset($params['missing']) && $missing) {
		    $failed = true;
		    foreach($missing as $text => $where)
			echo "  missing: " . json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "  ($where)\n";
		}
		if (isset($params['stub']) && $missing) {
		    $failed = true;
		    echo "  // " . str_replace(BASE . '/', '', "$catDir/$lang.php") . "\n";
		    foreach(array_keys($missing) as $text)
			echo "    " . var_export((string)$text, true) . " => '',\n";
		}
		if (isset($params['unused'])) {
		    $unused = array_diff_key($catalog, $found);
		    foreach(array_keys($unused) as $text)
			echo "  unused: " . json_encode((string)$text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
		    $failed = $failed || $unused;
		}
	    }
	}
	exit($failed ? 1 : 0);
    }

    //the texts to translate in the PHP files under $dir: [ 'ui' => [ text => first place (file:line) ], 'schemas' => [ … ], 'js' => [ … ] ]; the core: without plugins/, pkgs/
    //and the tests (commands/tests, a plugin's tests/)
    private function texts($dir, $core) {
	$skip = $core ? [ "$dir/plugins/", "$dir/pkgs/", "$dir/commands/tests/" ] : [ "$dir/tests/" ];
	$out = [ 'ui' => [], 'schemas' => [], 'js' => [] ];
	foreach(glob($core ? BASE . '/public_html/js/app*.js' : "$dir/js/*.js") ?: [] as $path)
	    foreach(\sys\Translate::jsTexts((string)file_get_contents($path)) as $text => $line)
		$out['js'][$text] ??= str_replace(BASE . '/', '', $path) . ":$line";
	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
	foreach($it as $file) {
	    $path = $file->getPathname();
	    if (!str_ends_with($path, '.php') || array_filter($skip, fn($s) => str_starts_with($path, $s)))
		continue;
	    $rel = str_replace(BASE . '/app/', '', $path);
	    $inModels = str_contains($rel, 'models/');
	    $source = (string)file_get_contents($path);
	    //CLD: 2026-12-21T10:00:00+02:00: the page scripts of the views and layouts call app.utils.t too (as Translate::jsFiles)
	    if (preg_match('#(^|/)(views|layouts)/#', $rel))
		foreach(\sys\Translate::jsTexts($source) as $text => $line)
		    $out['js'][$text] ??= "$rel:$line";
	    $tokens = array_values(array_filter(token_get_all($source),
		fn($t) => !is_array($t) || !in_array($t[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true)));
	    $n = count($tokens);
	    for ($i = 0; $i < $n; $i++) {
		$t = $tokens[$i];
		if (!is_array($t))
		    continue;
		//V::t( '…' [,)]   V::tn( '…' , '…' [,)]
		if ($t[0] === T_STRING && in_array($t[1], [ 't', 'tn' ], true) && $i >= 2 && is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_DOUBLE_COLON
		    && is_array($tokens[$i - 2]) && ltrim($tokens[$i - 2][1], '\\') === 'V' && ($tokens[$i + 1] ?? null) === '(') {
		    //tn: the singular is the key (its catalog entry holds every form)
		    $s = $this->literal($tokens[$i + 2] ?? null);
		    if ($s !== null && in_array($tokens[$i + 3] ?? null, [ ',', ')' ], true))
			$out['ui'][$s] ??= "$rel:{$tokens[$i + 2][2]}";
		    continue;
		}
		//'label' / 'help' / 'placeholder' / 'message' / 'setup' (CredentialOAuth2::$oauthApp) => '…' [,\]] in models
		if ($inModels && $t[0] === T_CONSTANT_ENCAPSED_STRING && in_array($t[1], [ "'label'", "'help'", "'placeholder'", "'message'", "'setup'" ], true)
		    && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_DOUBLE_ARROW) {
		    $s = $this->literal($tokens[$i + 2] ?? null);
		    if ($s !== null && $s !== '' && in_array($tokens[$i + 3] ?? null, [ ',', ']' ], true))
			$out['schemas'][$s] ??= "$rel:{$t[2]}";
		}
	    }
	}
	foreach($out as &$list)
	    ksort($list);
	return $out;
    }

    //the system emails' texts: [ part => [ text => where (the email) ] ]; the core's: data\SysEmails as declared (its default value), the others: by the plugin
    //whose Plugin.php names the email
    private function emailTexts() {
	$declared = (new \ReflectionProperty(\data\SysEmails::class, 'data'))->getDefaultValue();
	$out = [];
	foreach(\data\SysEmails::$data as $name => $template) {
	    $part = isset($declared[$name]) ? 'core' : null;
	    foreach($part ? [] : (array)\V::app()->config('modules') as $m)
		if (str_contains((string)@file_get_contents(BASE . "/app/plugins/$m/Plugin.php"), "'$name' =>"))
		    $part = $m;
	    $texts = [ $template['subject'] ?? '', $template['email']['preheader'] ?? '' ];
	    foreach($template['email']['blocks'] ?? [] as $b)
		$texts = array_merge($texts, is_array($b['html'] ?? null) ? $b['html'] : []);
	    foreach(array_filter($texts, fn($t) => is_string($t) && $t !== '') as $t)
		$out[$part ?? 'core'][$t] ??= "email $name";
	}
	foreach($out as &$list)
	    ksort($list);
	return $out;
    }

    //the forms' texts: [ part (core or a plugin's name) => [ text => where (the class) ] ], the part by the file of the model's class; built in English, as for
    //nobody signed in (no database choices: WfNode::withCanvasHints does the same)
    private function schemaTexts() {
	\V::app()->translate->use(\sys\Translate::DEFAULT);
	$user = \V::app()->user;
	$isGuest = $user->isGuest;
	$user->isGuest = true;
	$out = [];
	$plugins = BASE . '/app/plugins/';
	try {
	    foreach(\V::app()->om->registry as $objectName => $def) {
		$class = $def['class'] ?? null;
		if (!is_string($class) || !class_exists($class))
		    continue;
		$file = (string)(new \ReflectionClass($class))->getFileName();
		$part = str_starts_with($file, $plugins) ? explode('/', substr($file, strlen($plugins)))[0] : 'core';
		$where = str_replace(BASE . '/app/', '', $file);
		$add = function($text) use (&$out, $part, $where) {
		    if (is_string($text) && trim($text) !== '' && preg_match('/[A-Za-z]{2}/', $text))
			$out[$part][$text] ??= $where;
		};
		try {
		    if (is_subclass_of($class, \models\wf\WfNode::class)) {
			$add($class::$label);
			$model = $class::configForm();
		    } else {
			$model = \V::app()->om->create($objectName, []);
		    }
		    if (is_subclass_of($class, \models\Credential::class)) {
			$add($class::$label);
			$add($class::$group);
		    }
		    $this->fieldTexts($model, $add);
		} catch (\Throwable $e) {
		    //a model that cannot be built here (it needs an account, a request): its literals are still found (texts)
		}
	    }
	} finally {
	    $user->isGuest = $isGuest;
	}
	foreach(\models\wf\WfNode::CATEGORIES as $label)
	    $out['core'][$label] ??= 'models/wf/WfNode.php';
	return $out;
    }

    //the texts of $model's fields (the nested ones' too) to $add
    private function fieldTexts($model, $add, $depth = 0) {
	if (!is_object($model) || !isset($model->schema) || $depth > 5)
	    return;
	foreach($model->schema as $f) {
	    if (!is_object($f) || $f->{'translate'} === false)
		continue;
	    $add($f->label);
	    $add($f->help);
	    foreach((array)($f->ops['eval'] ?? []) as $label)
		$add($label);
	    if ($f instanceof \sys\fields\Field_select && !is_callable($f->choices))
		foreach($f->choicesToArray() as $value => $label)
		    if (is_string($label) && $label !== (string)$value && !preg_match('/^[0-9a-f]{24}$/', (string)$value))
			$add($label);
	    if (is_array($f->ui)) {
		foreach([ 'label', 'placeholder', 'addLabel', 'emptyText', 'group', 'title', 'section' ] as $k)
		    $add($f->ui[$k] ?? null);
		foreach([ 'label', 'group' ] as $k)
		    $add($f->ui['tools'][$k] ?? null);
	    }
	    foreach((array)($f->validate ?? []) as $rule)
		if (is_array($rule))
		    $add($rule['message'] ?? null);
	    if ($f instanceof \sys\fields\Field_nested)
		$this->fieldTexts($f->nestedObject(), $add, $depth + 1);
	}
    }

    //the text of a PHP string literal token; null when it is not one (a variable inside double quotes is a T_ENCAPSED string: not one)
    private function literal($t) {
	if (!is_array($t) || $t[0] !== T_CONSTANT_ENCAPSED_STRING)
	    return null;
	$q = $t[1][0];
	$body = substr($t[1], 1, -1);
	return $q === "'" ? strtr($body, [ '\\\\' => '\\', "\\'" => "'" ]) : stripcslashes($body);
    }
}
