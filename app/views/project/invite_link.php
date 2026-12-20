<?php
//CLD: 2026-12-13T12:00:00+02:00: an invitation's link (ProjectController::member_add, member_invite_resend) when the installation sends no email: shown once (modal),
//for the inviter to give to $email; Done goes back to the project's Members tab
$copyTpl = "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"navigator.clipboard.writeText(document.getElementById('{:id}').textContent); this.innerHTML='<i class=\\'bi bi-check2\\'></i>'\" title='" . \V::app()->html->escape(\V::t('Copy')) . "'><i class='bi bi-clipboard'></i></button>";

$bodyTpl = '
<div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle me-1"></i>This installation sends no email: give this link to {:email} yourself. Copy it now: it is not shown again.</div>
<label class="form-label mb-1">Link to join {:project}</label>
<div class="d-flex gap-2 align-items-center mb-3"><code id="invite-link-value" class="flex-fill p-2 border rounded text-break user-select-all">{:link}</code>{:copyLink}</div>
<p class="small text-muted mb-0">It works once, for {:days} days. Lost it? Make a new one with New link (Invited, not joined yet).</p>
';
$body = \util\VString::insert($bodyTpl, [
    'email' => \V::app()->html->escape($email),
    'project' => \V::app()->html->escape((string)$project->name),
    'link' => \V::app()->html->escape($link),
    'copyLink' => \util\VString::insert($copyTpl, [ 'id' => 'invite-link-value' ]),
    'days' => intdiv(\data\Constants::INVITE_VALID, 86400),
]);

$modal = new \sys\html\Modal([
    'title' => \V::t('Invitation link'),
    'body' => $body,
    'footer' => \V::app()->html->link('Done', \V::app()->createUrl('/project/settings', [ 'id' => $project->_id, '__tab' => 'members' ]), [ 'class' => 'btn btn-primary' ]),
    'size' => '',
]);
echo $modal->render();
