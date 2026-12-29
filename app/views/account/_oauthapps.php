<?php
/*
    CLD: 2026-12-29T12:00:00+02:00: the OAuth apps the account's credentials connect through, a tab of the account's settings without the MultiTenant plugin (for the owners;
    AccountController::settings: $providers, each with `app` and `connected`: [ credentials connected with it, with another one ]); Edit, Remove: OauthappsController
*/
$rows = [];
foreach($providers as $id => $p) {
    [ $with, $other ] = $p['connected'];
    $rows[] = [
	'label' => \V::app()->html->escape($p['label']),
	'icon' => \V::app()->html->escape($p['icon']),
	'set' => (bool)$p['app'],
	'clientId' => \V::app()->html->escape((string)($p['app']->clientId ?? '')),
	'connected' => $with,
	'again' => $other,
	'edit' => \V::app()->html->escape(\V::app()->createUrl('/oauthapps/edit', [ 'provider' => $id ])),
	'remove' => \V::app()->html->escape(\V::app()->createUrl('/oauthapps/remove', [ 'provider' => $id ])),
	'confirm' => \V::app()->html->escape(\V::t('Remove the {:provider} app? The credentials connected with it stop working.', [ 'provider' => \V::app()->html->escape($p['label']) ])),
    ];
}
?>
<div class="mt-3">
    <p class="text-muted small"><?= \V::t('The credentials of these providers connect through an app you register there, one for each provider. The people of the account then only sign in.') ?></p>
    <div class="table-responsive">
	<table class="table table-sm align-middle small">
	    <thead><tr><th><?= \V::t('Provider') ?></th><th><?= \V::t('Client ID') ?></th><th><?= \V::t('Connected credentials') ?></th><th class="text-end"><?= \V::t('Actions') ?></th></tr></thead>
	    <tbody>
	    <?php foreach($rows as $r): ?>
		<tr>
		    <td class="fw-semibold text-nowrap"><i class="bi <?= $r['icon'] ?> me-2"></i><?= $r['label'] ?></td>
		    <td class="text-break"><?php if ($r['set']): ?><code><?= $r['clientId'] ?></code><?php else: ?><span class="text-muted"><?= \V::t('Not set') ?></span><?php endif; ?></td>
		    <td><?= $r['connected'] ?><?php if ($r['again']): ?> <span class="text-warning-emphasis ms-2"><i class="bi bi-exclamation-triangle me-1"></i><?= \V::tn('{:n} needs Connect again', '{:n} need Connect again', $r['again']) ?></span><?php endif; ?></td>
		    <td class="text-end text-nowrap">
			<a href="<?= $r['edit'] ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil me-1"></i><?= $r['set'] ? \V::t('Edit') : \V::t('Set up') ?></a>
			<?php if ($r['set']): ?>
			<a href="<?= $r['remove'] ?>" class="btn btn-sm btn-outline-danger" data-method="post" data-confirm="<?= $r['confirm'] ?>"><i class="bi bi-trash me-1"></i><?= \V::t('Remove') ?></a>
			<?php endif; ?>
		    </td>
		</tr>
	    <?php endforeach; ?>
	    </tbody>
	</table>
    </div>
</div>
