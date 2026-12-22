<?php
//the Assistant of the project (ConversationController::index): a conversation (js/app.assistant.js; the conversations are in the sidebar; $shared: those of who may change the project's workflows, seen by all of them); not set up: a note, with the
//Assistant settings link for who may change the account; the header has Expand sidebar (shown while it is collapsed) and the breadcrumbs, as the other pages

//CLD: 2026-12-12T13:00:00+02:00: no box and no heading (as a workflow's page): the header has the conversation's title in the breadcrumbs (who may rename it: a link with a
//pencil on hover to the Rename dialog, ConversationController::rename; a new one: New chat, until its first message saves it) and Delete on the right; the conversation fills the
//rest, its messages full width; app.assistant.js keeps both current (crumb, remove)
$this->pageTitle = $current && $current['title'] !== '' ? $current['title'] : \V::t('Assistant');
$newUrl = \V::app()->createUrl('/conversation/index');
$settingsUrl = \V::app()->createUrl('/assistant/settings');
$crumb = $current
    ? \util\VString::insert('<a href="{:href}" class="crumb-edit text-reset text-decoration-none" title="' . \V::app()->html->escape(\V::t('Rename')) . '"><span class="as-crumb-title">{:title}</span><i class="bi bi-pencil crumb-edit-pencil ms-2"></i></a>', [
	'href' => \V::app()->html->escape(\V::app()->createUrl('/conversation/rename', [ 'conversation' => $current['id'] ])),
	'title' => \V::app()->html->escape($current['title'] !== '' ? $current['title'] : 'A conversation'),
    ])
    : \V::t('New chat');
//the page's script (js/app.assistant.js, on every page: layouts/_scripts.php) started
if ($ready)
    \V::app()->cs->addPageScript(\util\VString::insert('app.assistant.start({:options});', [
	'options' => \util\JSON::encode([
	    'root' => 'assistant-chat',
	    'base' => \V::app()->createUrl('/conversation'),
	    'pageUrl' => $newUrl,
	    'crumb' => 'assistant-crumb',
	    'remove' => 'assistant-remove',
	    'conversation' => $current,
	    'readsData' => $readsData,
	    'shared' => $shared,
	    'uid' => (string)\V::app()->user->_id,
	    'project' => (string)$project->name,
	]),
    ]));
?>
<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Assistant'), 'href' => $newUrl ],
	[ 'label' => \util\VString::insert('<span id="assistant-crumb">{:crumb}</span>', [ 'crumb' => $crumb ]) ],
    ]]))->render() ?>
    <div class="spacer"></div>
    <?php if ($ready): ?>
    <button type="button" id="assistant-remove" class="btn btn-sm btn-outline-danger py-0<?= $current && $current['canRemove'] ? '' : ' d-none' ?>" title="<?= \V::app()->html->escape(\V::t('Delete this conversation')) ?>"><i class="bi bi-trash me-1"></i><?= \V::t('Delete') ?></button>
    <?php endif; ?>
</div>
<?php if (!$ready): ?>
<div class="main-body p-4">
    <div class="alert alert-info">
	<?= \V::t('The Assistant is not set up yet: connect to a server and choose a model in Assistant settings.') ?>
	<?php if ($canSettings): ?>
	<a href="<?= \V::app()->html->escape($settingsUrl) ?>" class="alert-link"><?= \V::t('Assistant settings') ?></a>
	<?php endif; ?>
    </div>
</div>
<?php else: ?>
<div id="assistant-chat" class="d-flex flex-column flex-fill min-height-0"></div>
<?php endif; ?>
