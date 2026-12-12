<?php
//CLD: 2026-12-12T12:00:00+02:00: the page heading as on the other pages (Overview, Data Tables): h5 without an icon, the body p-4

//every conversation of the account, for its owners (AgentController::conversations); the header: Expand sidebar (while it is collapsed), the breadcrumbs

$this->pageTitle = 'Conversations with agents';
$header = \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => 'Home', 'href' => '/site/index' ],
	[ 'label' => 'Agents', 'href' => '/agent/list' ],
	[ 'label' => 'Conversations' ],
    ]]))->render(),
]);
echo $header;
echo \util\VString::insert('
<div class="main-body p-4">
    <h5 class="mb-1">Conversations with agents</h5>
    <div class="small text-muted mb-3">{:retention}</div>
', [ 'retention' => \V::app()->html->escape($retention > 0 ? "Kept {$retention} days after their last message (Account settings: log retention)." : 'Kept until they are deleted (Account settings: log retention).') ]);
if (!$list) {
    echo "<div class='text-muted'>No conversations yet.</div></div>";
    return;
}
$rowTpl = '<tr><td><a href="/agent/conversations?id={:id}">{:title}</a></td><td>{:agent}</td><td>{:who}</td><td><span class="badge text-bg-light border">{:channel}</span></td><td class="text-end">{:turns}</td><td class="text-nowrap">{:at}</td></tr>';
echo '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Conversation</th><th>Agent</th><th>With</th><th>Channel</th><th class="text-end">Messages</th><th>Last message</th></tr></thead><tbody>';
foreach($list as $c)
    echo \util\VString::insert($rowTpl, [
	'id' => \V::app()->html->escape((string)$c['_id']),
	'title' => \V::app()->html->escape((string)($c['title'] ?: 'A conversation')),
	'agent' => \V::app()->html->escape((string)$c['agent']),
	'who' => \V::app()->html->escape((string)($c['user_name'] ?: $c['user_email'] ?: 'Guest')),
	'channel' => \V::app()->html->escape((string)$c['channel']),
	'turns' => (int)$c['turns'],
	'at' => \V::app()->html->escape(\util\Format::datetime($c['last_at'] ?? null)),
    ]);
echo '</tbody></table></div></div>';
