<?php

/*
    the Assistant's panel on the right of the workflow designer, rendered by views/workflow/index.php; $wf, $viewVersion.
    The workflow's conversation (models\assistant\AssistantConversation: shared by the people who may change the workflow, the canvas in focus; js/app.assistant.js).
    Opened / closed by the top-bar button (views/workflow/index.php), as last time + a close button
*/
use util\ai\ChatLoop;
use models\assistant\AssistantConversation;

//the draft only, for people who may change it; the server, key and model of Assistant settings; not set up (no model): a link to the settings
$assistantOn = !$viewVersion && \V::app()->user->can('Workflow::update', [ 'object' => $wf ]);
$assistantReady = ChatLoop::isReady(\V::app()->om->findOne('AssistantSettings', [ 'aid' => $wf->aid ]));
$assistantChat = $assistantOn && $assistantReady;
$conversation = $assistantChat ? \V::app()->om->findOne('AssistantConversation', [ 'aid' => $wf->aid, 'wf' => $wf->_id ], [ 'arrays' => true ]) : null;
$assistantJs = \util\JSON::encode([
    'root' => 'wf-assistant-chat',
    'base' => \V::app()->createUrl('/conversation'),
    'wf' => (string)$wf->_id,
    'uid' => (string)\V::app()->user->_id,
    //the conversation as the page reads it (ConversationController::view: its access checks)
    'conversation' => $conversation ? [ 'id' => (string)$conversation['_id'], 'state' => 'idle', 'messages' => [] ] : null,
    'load' => (bool)$conversation,
    'readsData' => \models\assistant\AssistantSettings::readsData($wf->aid),
    'remove' => 'wf-assistant-new',
]);
$settingsUrl = \V::app()->createUrl('/assistant/settings');
$canSettings = \V::app()->user->can('Account::update');

//after the designer's own script (new app.Workflow): the panel as last time, then the conversation (read at once: view)
\V::app()->cs->addPageScript(\util\VString::insert('app.assistant.panel(document.getElementById("wf-assistant-panel"), {:options});', [
    'options' => $assistantChat ? $assistantJs : 'null',
]));
?>

<!-- ---------- Right panel: the Assistant ---------- -->
<div id="wf-assistant-panel" class="inspector border-start bg-white position-relative d-none" data-min-width="320" data-max-width="640" data-resize-direction="horizontal">
    <div class="inspector-resize-handle"></div>
    <?php //the conversation, the request. No `name` on its inputs: the panel is inside the canvas form ?>
    <div class="inspector-body p-0 d-flex flex-column">
	<div class="d-flex align-items-center gap-2 p-2 border-bottom">
	    <i class="bi bi-stars text-primary"></i>
	    <span class="fw-semibold me-auto">Assistant</span>
	    <?php //CLD: 2026-12-12T14:00:00+02:00: New conversation next to the close button (app.assistant.js: o.remove, shown while the conversation has messages) ?>
	    <?php if ($assistantChat): ?>
	    <button type="button" id="wf-assistant-new" class="btn btn-sm btn-icon d-none" title="New conversation (for everyone who may change this workflow)"><i class="bi bi-plus-lg"></i></button>
	    <?php endif; ?>
	    <button type="button" class="btn btn-sm btn-icon wfa-close" title="Close the Assistant"><i class="bi bi-x-lg"></i></button>
	</div>
	<?php if (!$assistantOn): ?>
	<div class="p-3 small text-muted">
	    <?= $viewVersion ? 'You are viewing a published version: the Assistant works on the draft (Back to the draft).' : 'You may not change this workflow, so the Assistant cannot build in it.' ?>
	</div>
	<?php elseif (!$assistantReady): ?>
	<div class="p-3 small text-muted">
	    <p class="mb-2">Describe the workflow you need in your own words, and the Assistant builds its steps and connections here.</p>
	    <p class="mb-0"><i class="bi bi-plug me-1"></i>It is not set up yet: in <?php if ($canSettings): ?><a href="<?= \V::app()->html->escape($settingsUrl) ?>">Assistant settings</a><?php else: ?>Assistant settings<?php endif; ?>, choose System, or a provider (Claude, OpenAI, Gemini, Mistral, Ollama, Lemonade, LM Studio, vLLM, LiteLLM) with your key, and a model<?= $canSettings ? '' : ' (ask who manages the account)' ?>, then reopen this workflow.</p>
	</div>
	<?php else: ?>
	<div id="wf-assistant-chat" class="d-flex flex-column flex-grow-1" style="min-height: 0"></div>
	<?php endif; ?>
    </div>
</div>
