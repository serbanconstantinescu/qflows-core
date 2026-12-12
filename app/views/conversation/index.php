<?php
//the Assistant of the project (ConversationController::index): a conversation (js/app.assistant.js; the person's conversations are in the sidebar); not set up: a note, with the
//Assistant settings link for who may change the account; the header has Expand sidebar (shown while it is collapsed) and the breadcrumbs, as the other pages

//CLD: 2026-12-12T12:00:00+02:00: the heading as on the other pages: h5 without an icon, the project's name small, the body p-4
$this->pageTitle = 'Assistant';
$newUrl = \V::app()->createUrl('/conversation/index');
$settingsUrl = \V::app()->createUrl('/assistant/settings');
//the page's script (js/app.assistant.js, on every page: layouts/_scripts.php) started
if ($ready)
    \V::app()->cs->addPageScript(\util\VString::insert('app.assistant.start({:options});', [
	'options' => \util\JSON::encode([
	    'root' => 'assistant-chat',
	    'base' => \V::app()->createUrl('/conversation'),
	    'pageUrl' => $newUrl,
	    'conversation' => $current,
	    'readsData' => $readsData,
	    'uid' => (string)\V::app()->user->_id,
	    'project' => (string)$project->name,
	]),
    ]));
?>
<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => 'Home', 'href' => '/site/index' ],
	[ 'label' => 'Assistant' ],
    ]]))->render() ?>
</div>
<div class="p-4 d-flex flex-column flex-fill" style="min-height: 0">
    <div class="d-flex align-items-center mb-2">
	<h5 class="mb-0 flex-fill">Assistant <small class="text-muted">of <?= \V::app()->html->escape($project->name) ?></small></h5>
    </div>
    <?php if (!$ready): ?>
    <div class="alert alert-info">
	The Assistant is not set up yet: connect to a server and choose a model in Assistant settings.
	<?php if ($canSettings): ?>
	<a href="<?= \V::app()->html->escape($settingsUrl) ?>" class="alert-link">Assistant settings</a>
	<?php endif; ?>
    </div>
    <?php else: ?>
    <div id="assistant-chat" class="card shadow-sm flex-fill d-flex flex-column min-height-0"></div>
    <?php endif; ?>
</div>
