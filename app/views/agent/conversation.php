<?php
//CLD: 2026-12-12T12:00:00+02:00: the page heading as on the other pages (Overview, Data Tables): h5 without an icon, the body p-4

//one conversation, read only, for the account's owners (AgentController::conversations): the messages, what the tools did on each turn, a link to each run; the header: Expand sidebar (while it is collapsed), the breadcrumbs

$this->pageTitle = (string)($conv['title'] ?: \V::t('A conversation'));
$toolsOf = [];
foreach($tools as $t)
    $toolsOf[(int)$t['seq']] = $t['tools'];
$rows = '';
foreach($turns as $m) {
    $rowTpl = '<div class="d-flex flex-column mb-2 {:side}"><div class="wfa-msg {:class} rounded-3 px-2 py-1 small">{:body}{:buttons}</div>{:tools}<div class="text-muted" style="font-size: .75rem">{:at}</div></div>';
    $user = $m['role'] === 'user';
    $list = $toolsOf[(int)$m['seq']] ?? [];
    $rows .= \util\VString::insert($rowTpl, [
	'side' => $user ? 'align-items-end' : 'align-items-start',
	'class' => $user ? 'wfa-user' : ($m['role'] === 'notice' ? 'text-danger-emphasis bg-danger-subtle' : 'wfa-bot'),
	'body' => $m['html'] !== '' ? $m['html'] : nl2br(\V::app()->html->escape($m['text']), false),
	'buttons' => $m['buttons'] ? \util\VString::insert('<div class="mt-1 text-muted">Buttons: {:v}</div>', [ 'v' => \V::app()->html->escape(implode(', ', array_column($m['buttons'], 'label'))) ]) : '',
	'tools' => $list ? \util\VString::insert('<div class="small text-muted mt-1"><i class="bi bi-tools me-1"></i>{:v}</div>', [ 'v' => \V::app()->html->escape(\models\agent\AgentConversation::toolsLine($list)) ]) : '',
	'at' => \V::app()->html->escape($m['at'] ? \util\Format::datetime(new \MongoDB\BSON\UTCDateTime(strtotime($m['at']) * 1000)) : ''),
    ]);
}
$header = \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Agents'), 'href' => '/agent/list' ],
	[ 'label' => \V::t('Conversations'), 'href' => '/agent/conversations' ],
	[ 'label' => \V::app()->html->escape($this->pageTitle) ],
    ]]))->render(),
]);
$tpl = '
{:header}
<div class="main-body">
<div class="p-4" style="max-width: 1000px">
    <div class="d-flex align-items-center mb-1">
	<h5 class="mb-0 flex-fill">{:title}</h5>
	<a href="/agent/conversations?id={:id}" data-method="post" data-confirm="' . \V::app()->html->escape(\V::t('Delete this conversation?')) . '" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>' . \V::t('Delete') . '</a>
    </div>
    <div class="small text-muted mb-3">{:agent} · {:who} · {:channel}</div>
    {:summary}
    <div class="wf-assistant">{:rows}</div>
</div>
</div>
';
echo \util\VString::insert($tpl, [
    'header' => $header,
    'title' => \V::app()->html->escape((string)($conv['title'] ?: 'A conversation')),
    'id' => \V::app()->html->escape((string)$conv['_id']),
    'agent' => \V::app()->html->escape($agent),
    'who' => \V::app()->html->escape((string)($conv['user_name'] ?: $conv['user_email'] ?: \V::t('Guest'))),
    'channel' => \V::app()->html->escape((string)$conv['channel']),
    'summary' => (string)($conv['summary'] ?? '') !== '' ? \util\VString::insert('<div class="alert alert-secondary small"><strong>' . \V::t('Summary of the older turns:') . '</strong> {:v}</div>', [ 'v' => \V::app()->html->escape((string)$conv['summary']) ]) : '',
    'rows' => $rows,
]);
