<?php

//register some js before hook-call
$js_assets = [
    //CLD: 2026-12-21T10:00:00+02:00: first: app.utils.t / tn, which the others may use as they load
    'app.utils.js',
    'app.formatter.js',
    'app.pjax.js',
    'app.fieldhelper.js',
    'app.exprinput.js',
    'app.codeeditor.js',
    'app.formdesigner.js',
    'app.emaildesigner.js',
    'app.pdfdesigner.js',
    'app.viewer.js',
    'app.overview.js',
    'app.smartform.js',
    'app.credentialdialog.js',
    'app.workflow.js',
    'app.wfexecutions.js',
    'app.wfdebug.js',
    'app.wfsteptools.js',
    //the designer's Tests panel
    'app.wftests.js',
    //the Assistant: its page and the designer's panel
    'app.assistant.js',
    'app.dataview.js',
    //a knowledge base's page
    'app.knowledgemanage.js',
    //the chat pages of the agents
    'app.agentchat.js',
    'app.live.js',
    //last
    'app.js',
];

//the browser's translations (window.app.i18n) before them; none in English
$tr = \V::app()->translate;
if ($tr->lang !== \sys\Translate::DEFAULT)
    \V::app()->cs->addPageScriptFile(\V::app()->createUrl('/lang/js', [ 'l' => $tr->lang, 'v' => $tr->jsVersion($tr->lang) ]), []);

foreach($js_assets as $asset) {
    $mtime = @filemtime(BASE . '/public_html/js/' . $asset);
    \V::app()->cs->addPageScriptFile('/js/' . $asset . '?' . $mtime, []);
}
