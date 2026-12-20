<?php
//CLD: 2026-12-12T12:00:00+02:00: the page heading as on the other pages (Overview, Data Tables): h5 without an icon, the body p-4

//every conversation of the account, for its owners (AgentController::conversations); the header: Expand sidebar (while it is collapsed), the breadcrumbs

$this->pageTitle = \V::t('Conversations with agents');
$header = \util\VString::insert('<div class="main-header py-2 px-3">{:expand}{:crumbs}</div>', [
    'expand' => (new \sys\html\BtnExpandSidebar())->render(),
    'crumbs' => (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Agents'), 'href' => '/agent/list' ],
	[ 'label' => \V::t('Conversations') ],
    ]]))->render(),
]);
echo $header;
echo \util\VString::insert('
<div class="main-body p-4">
    <h5 class="mb-1">{:title}</h5>
    <div class="small text-muted mb-3">{:retention}</div>
', [ 'title' => \V::t('Conversations with agents'), 'retention' => \V::app()->html->escape($retention > 0 ? \V::t('Kept {:n} days after their last message (Account settings: log retention).', [ 'n' => $retention ]) : \V::t('Kept until they are deleted (Account settings: log retention).')) ]);
if (!$list) {
    echo "<div class='text-muted'>" . \V::t('No conversations yet.') . "</div></div>";
    return;
}
$rowTpl = '<tr><td><a href="/agent/conversations?id={:id}">{:title}</a></td><td>{:agent}</td><td>{:who}</td><td><span class="badge text-bg-light border">{:channel}</span></td><td class="text-end">{:turns}</td><td class="text-nowrap">{:at}</td></tr>';
echo '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>' . \V::t('Conversation') . '</th><th>' . \V::t('Agent') . '</th><th>' . \V::t('With') . '</th><th>' . \V::t('Channel') . '</th><th class="text-end">' . \V::t('Messages') . '</th><th>' . \V::t('Last message') . '</th></tr></thead><tbody>';
foreach($list as $c)
    echo \util\VString::insert($rowTpl, [
	'id' => \V::app()->html->escape((string)$c['_id']),
	'title' => \V::app()->html->escape((string)($c['title'] ?: 'A conversation')),
	'agent' => \V::app()->html->escape((string)$c['agent']),
	'who' => \V::app()->html->escape((string)($c['user_name'] ?: $c['user_email'] ?: \V::t('Guest'))),
	'channel' => \V::app()->html->escape((string)$c['channel']),
	'turns' => (int)$c['turns'],
	'at' => \V::app()->html->escape(\util\Format::datetime($c['last_at'] ?? null)),
    ]);
echo '</tbody></table></div></div>';
