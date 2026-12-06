<?php
//the Assistant of the project (ConversationController::index): the person's conversations on the left, the conversation (js/app.assistant.js); not set up: a note, with the
//Assistant settings link for who may change the account

$this->pageTitle = 'Assistant';
$currentId = $current['id'] ?? null;
$rows = [];
foreach($conversations as $c)
    $rows[] = [
	'url' => \V::app()->createUrl('/conversation/index', [ 'conversation' => (string)$c['_id'] ]),
	'title' => (string)($c['title'] ?? '') !== '' ? (string)$c['title'] : 'A conversation',
	'at' => \util\Format::datetime($c['updated_at'] ?? null),
	'active' => (string)$c['_id'] === $currentId ? ' active' : '',
    ];
$newUrl = \V::app()->createUrl('/conversation/index');
$settingsUrl = \V::app()->createUrl('/assistant/settings');
//the page's script (js/app.assistant.js, on every page: layouts/_scripts.php) started
if ($ready)
    \V::app()->cs->addPageScript(\util\VString::insert('app.assistant.start({:options});', [
	'options' => \util\JSON::encode([
	    'root' => 'assistant-chat',
	    'list' => 'assistant-chat-list',
	    'base' => \V::app()->createUrl('/conversation'),
	    'pageUrl' => $newUrl,
	    'conversation' => $current,
	    'readsData' => $readsData,
	    'uid' => (string)\V::app()->user->_id,
	    'project' => (string)$project->name,
	]),
    ]));
?>
<div class="p-3 d-flex flex-column" style="height: calc(100vh - 3.5rem)">
    <div class="d-flex align-items-center mb-2">
	<h4 class="mb-0 flex-fill"><i class="bi bi-stars me-2"></i>Assistant <span class="text-muted fs-6">of <?= \V::app()->html->escape($project->name) ?></span></h4>
    </div>
    <?php if (!$ready): ?>
    <div class="alert alert-info">
	The Assistant is not set up yet: connect to a server and choose a model in Assistant settings.
	<?php if ($canSettings): ?>
	<a href="<?= \V::app()->html->escape($settingsUrl) ?>" class="alert-link">Assistant settings</a>
	<?php endif; ?>
    </div>
    <?php else: ?>
    <div class="row g-3 flex-fill min-height-0">
	<div class="col-md-3 d-none d-md-flex flex-column h-100 min-height-0">
	    <a class="btn btn-sm btn-outline-primary mb-2" href="<?= \V::app()->html->escape($newUrl) ?>"><i class="bi bi-plus-lg me-1"></i>New conversation</a>
	    <div id="assistant-chat-list" class="list-group overflow-y-auto">
		<?php foreach($rows as $r): ?>
		<a class="list-group-item list-group-item-action small text-truncate<?= $r['active'] ?>" href="<?= \V::app()->html->escape($r['url']) ?>"><?= \V::app()->html->escape($r['title']) ?><div class="text-muted" style="font-size: .75rem"><?= \V::app()->html->escape($r['at']) ?></div></a>
		<?php endforeach; ?>
	    </div>
	</div>
	<div class="col-md-9 d-flex flex-column h-100 min-height-0">
	    <div id="assistant-chat" class="card shadow-sm flex-fill d-flex flex-column min-height-0"></div>
	</div>
    </div>
    <?php endif; ?>
</div>
