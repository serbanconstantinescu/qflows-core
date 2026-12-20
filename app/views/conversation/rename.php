<?php
//CLD: 2026-12-12T13:00:00+02:00: the title of a project's conversation (ConversationController::rename), opened from the Assistant page's breadcrumb and the sidebar's menu;
//submitted through app.pjax: saved, the dialog closes (the controller sends only events); refused, it comes back with the error

$tpl = '
<label class="form-label" for="{:id}">' . \V::t('Title') . '</label>
<input type="text" class="form-control{:invalid}" id="{:id}" name="title" value="{:title}" maxlength="{:max}" required>
{:error}
';
$body = \util\VString::insert($tpl, [
    'id' => $id = 'f-' . uniqid(),
    'title' => \V::app()->html->escape($title),
    'max' => \models\assistant\AssistantConversation::TITLE_MAX,
    'invalid' => $error !== '' ? ' is-invalid' : '',
    'error' => $error !== '' ? \util\VString::insert('<div class="invalid-feedback">{:e}</div>', [ 'e' => \V::app()->html->escape($error) ]) : '',
]);

$footer = '
<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">' . \V::t('Cancel') . '</button>
<button type="submit" class="btn btn-primary">' . \V::t('Rename') . '</button>
';

$modal = new \sys\html\Modal([
    'title' => \V::t('Rename conversation'),
    'body' => $body,
    'footer' => $footer,
    'beforeContent' => \V::app()->form->create(null, [ 'action' => \V::app()->createUrl('', [ 'conversation' => $conv['_id'] ]) ]),
    'afterContent' => \V::app()->form->end(),
    'size' => 'small',
]);
\V::app()->cs->addPageScript("setTimeout(() => { const i = document.getElementById('{$id}'); i?.focus(); i?.select(); }, 200);");
echo $modal->render();
