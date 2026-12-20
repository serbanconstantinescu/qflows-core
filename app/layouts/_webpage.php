<?php
    $icon = base64_encode(file_get_contents(BASE . '/public_html/img/app-logo-512.png'));
    //CLD: 2026-12-20T14:00:00+02:00: <html lang> is the language the page is in (sys\Translate)
?>

<!DOCTYPE html>
<html lang="<?= \V::app()->translate->lang ?>" data-date-format="<?= \V::app()->html->escape(\V::app()->config('rt.account')?->date_format ?? \V::app()->config('app.format.date')) ?>" data-datetime-format="<?= \V::app()->html->escape(\V::app()->config('rt.account')?->datetime_format ?? \V::app()->config('app.format.datetime')) ?>">
    <head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

	<title><?= \V::app()->html->escape((string)$this->pageTitle) ?></title>
	<meta property="og:title" content="<?= \V::app()->html->escape((string)$this->pageTitle) ?>">
	<meta name="author" content="<?= \V::app()->config('app.author') ?>">
	<meta property="og:locale" content="<?= \V::app()->config('app.language') ?>">

	<meta name="csrf-param" content="<?= \V::app()->csrf->getKey() ?>">
	<meta name="csrf-token" content="<?= \V::app()->csrf->getToken() ?>">
	<meta name="login-url" content="<?= \V::app()->html->escape((string)\V::app()->user->getLoginUrl()) ?>">
	
	<?php //light / dark / auto (the system's), chosen per browser (localStorage qflows.theme: app.theme in app.js; default app.color-scheme), set on <html> before
	//the styles load (no flash of the other theme) ?>
	<meta name="color-scheme" content="light dark">
	<script>
	(function() {
	    var choice = '<?= \V::app()->config('app.color-scheme') ?? 'auto' ?>';
	    try {
		var stored = localStorage.getItem('qflows.theme');
		if (stored === 'light' || stored === 'dark' || stored === 'auto')
		    choice = stored;
	    } catch (e) {}
	    var dark = choice === 'dark' || (choice === 'auto' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
	    document.documentElement.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
	    document.documentElement.setAttribute('data-theme-choice', choice);
	})();
	</script>

	<link href="data:image/png;base64,<?= $icon ?>" rel="icon" type="image/png" />

	<?php //with its modification time (a new build is loaded at once) ?>
	<link rel="stylesheet" href="/css/theme.css?<?= @filemtime(BASE . '/public_html/css/theme.css') ?>">
	<link rel="stylesheet" href="/css/bootstrap-icons.css">
	<link rel="stylesheet" href="/js/vendor/summernote-0.9.1/summernote-bs5.min.css">
    </head>

    <body>
	<?= $content ?>

	<script src="/js/vendor/popper-2.11.8/popper-2.11.8.min.js"></script>
	<script src="/js/vendor/jquery-4.0.0/jquery-4.0.0.min.js"></script>
	<script src="/js/vendor/bootstrap-5.3.8/bootstrap-5.3.8.min.js"></script>
	<?php //Summernote 0.9.1 -> jQuery.fn.summernote (after jQuery and Bootstrap); it asks for jQuery 3 and calls jQuery.now, removed in jQuery 4: added back
	//(the only one it uses; its build script warns when an upgrade uses others). Editors start after DOMContentLoaded (Bootstrap adds its jQuery plugins then: Summernote's tooltips, dropdowns) ?>
	<script>if (window.jQuery && !jQuery.now) jQuery.now = Date.now;</script>
	<script src="/js/vendor/summernote-0.9.1/summernote-bs5.min.js"></script>
	<script src="/js/vendor/sheetjs/xlsx.full.min.js"></script>
	<script src="/js/vendor/jszip/jszip.min.js"></script>
	<script src="/js/vendor/docx-preview/docx-preview.min.js"></script>
	<script src="/js/vendor/chartjs-4.5.1/chart.umd.min.js"></script>
	<script type="module" src="/js/vendor/pdfjs/pdf.mjs"></script>
	<script type="module" src="/js/vendor/codemirror-6/codemirror.mjs"></script>

	<?= \V::app()->cs->renderPageScriptFiles() ?>
	<?= \V::app()->cs->renderPageScripts() ?>
    </body>
</html>