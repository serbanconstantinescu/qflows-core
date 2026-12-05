<?php
/*
    the services' table: the Services page (index.php, with the MultiTenant plugin) and the account settings' tab (views/account/_services.php, without it):
    $services, each with its `status` (util\Services::withStatus); start / stop / restart (ServicesController::control)
*/
$csrf = '<input type="hidden" name="' . \V::app()->csrf->csrf_key . '" value="' . \V::app()->html->escape(\V::app()->csrf->getToken(false)) . '">';

//each service with its state's badge, its check ([ ok, text ]: 'check') and the actions its state allows (start when stopped, restart and stop when running)
$verbIcons = [ 'start' => 'bi-play-fill', 'restart' => 'bi-arrow-repeat', 'stop' => 'bi-stop-fill' ];
$rows = [];
foreach($services as $id => $s) {
    $st = $s['status'];
    $rows[$id] = $s + [
	'badge' => $st['running'] === true ? 'text-bg-success' : ($st['running'] === false ? 'text-bg-danger' : 'text-bg-secondary'),
	'check' => $st['health'] ?? [ null, '' ],
	'verbs' => array_filter($verbIcons, fn($verb) => $verb === 'start' ? !$st['running'] : (bool)$st['running'], ARRAY_FILTER_USE_KEY),
    ];
}
?>
<?php //in Docker (util\Services::docker): read-only, managed with docker compose on the host ?>
<?php if (\util\Services::docker()): ?>
    <p class="text-muted small mb-3">The background services of this installation run in Docker: their state is their check's. Start, stop and restart them on the host, with <code>docker compose</code> (e.g. <code>docker compose restart daemon</code>).</p>
<?php else: ?>
    <p class="text-muted small mb-3">The background services of this installation. Start, stop and restart need them installed as system services (as root: <code>scripts/setup_daemon.sh install</code>, <code>setup_haraka.sh install</code>, <code>setup_playwright.sh install</code>).</p>
<?php endif; ?>
    <div class="table-responsive mb-4">
	<table class="table table-sm align-middle small">
	    <thead><tr><th>Service</th><th>State</th><th>Check</th><th class="text-end">Actions</th></tr></thead>
	    <tbody>
	    <?php foreach($rows as $id => $s): ?>
		<tr>
		    <td>
			<div class="fw-semibold"><?= \V::app()->html->escape($s['label']) ?></div>
			<div class="text-muted"><?= \V::app()->html->escape($s['description'] ?? '') ?></div>
			<?php if (empty($s['status']['docker'])): ?>
			<div class="text-muted"><code><?= \V::app()->html->escape($s['unit'] ?? '') ?></code><?= $s['status']['unit'] ? '' : ' &middot; <span class="text-warning-emphasis">not a system service yet</span>' ?></div>
			<?php endif; ?>
		    </td>
		    <td class="text-nowrap">
			<span class="badge <?= $s['badge'] ?>"><?= \V::app()->html->escape($s['status']['running'] === true ? 'running' : ($s['status']['running'] === false ? 'stopped' : 'unknown')) ?></span>
			<div class="text-muted"><?= \V::app()->html->escape($s['status']['state']) ?><?= $s['status']['pid'] ? ' &middot; pid ' . (int)$s['status']['pid'] : '' ?><?= $s['status']['since'] ? ' &middot; up ' . \V::app()->html->escape(\util\Format::duration((time() - $s['status']['since']) * 1000)) : '' ?></div>
		    </td>
		    <td>
			<?php if ($s['check'][0] !== null): ?>
			<span class="<?= $s['check'][0] ? 'text-success' : 'text-danger' ?>"><i class="bi <?= $s['check'][0] ? 'bi-check-circle' : 'bi-x-circle' ?> me-1"></i><?= \V::app()->html->escape($s['check'][1]) ?></span>
			<?php endif; ?>
		    </td>
		    <td class="text-end text-nowrap">
			<?php if ($s['status']['unit']): ?>
			<?php foreach($s['verbs'] as $verb => $icon): ?>
			<form method="post" action="<?= \V::app()->createUrl('/services/control') ?>" class="d-inline" onsubmit="return <?= $verb === 'start' ? 'true' : "confirm('" . ucfirst($verb) . ' ' . \V::app()->html->escape($s['label']) . "?')" ?>">
			    <?= $csrf ?><input type="hidden" name="id" value="<?= \V::app()->html->escape($id) ?>"><input type="hidden" name="verb" value="<?= $verb ?>">
			    <button type="submit" class="btn btn-sm btn-outline-<?= $verb === 'stop' ? 'danger' : 'secondary' ?>"><i class="bi <?= $icon ?> me-1"></i><?= ucfirst($verb) ?></button>
			</form>
			<?php endforeach; ?>
			<?php elseif (!empty($s['status']['docker'])): ?>
			<code class="text-muted"><?= \V::app()->html->escape(\util\VString::insert('docker compose restart {:id}', [ 'id' => $id ])) ?></code>
			<?php else: ?>
			<span class="text-muted" title="Install it as a system service (its script in scripts/, as root) to manage it here">not a system service</span>
			<?php endif; ?>
		    </td>
		</tr>
	    <?php endforeach; ?>
	    </tbody>
	</table>
    </div>
