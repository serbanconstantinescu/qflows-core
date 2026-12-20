<?php
/*
    an MCP server's form (McpserversController::edit): $values (id, label, description, url, headers and tools as lines, maxSessions,
    maxSessionsPerAccount), $isNew; two columns, as the other settings forms (one screen)
*/
$this->pageTitle = $isNew ? \V::t('Add an MCP server') : \V::t('MCP server: {:name}', [ 'name' => $values['label'] ]);
$back = \util\Services::adminPlugin() ? [ 'label' => \V::t('MCP servers'), 'href' => '/mcpservers/index' ] : [ 'label' => \V::t('Account settings'), 'href' => '/account/settings?__tab=mcpservers' ];
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [ [ 'label' => \V::t('Home'), 'href' => '/site/index' ], $back, [ 'label' => $isNew ? \V::t('Add an MCP server') : $values['label'] ] ] ]))->render() ?>
</div>

<div class="main-body p-4">
    <h5 class="mb-3"><i class="bi bi-plug"></i> <?= $isNew ? \V::t('Add an MCP server') : \V::app()->html->escape($values['label']) ?></h5>
    <form method="post" action="<?= \V::app()->createUrl('/mcpservers/edit') ?>">
	<input type="hidden" name="<?= \V::app()->csrf->csrf_key ?>" value="<?= \V::app()->html->escape(\V::app()->csrf->getToken(false)) ?>">
	<?php if (!$isNew): ?><input type="hidden" name="existing" value="1"><?php endif; ?>
	<div class="row g-4">
	    <div class="col-xl-6">
		<div class="row g-3">
		    <div class="col-md-4">
			<label class="form-label" for="ts-id"><?= \V::t('Id') ?></label>
			<input type="text" class="form-control" id="ts-id" name="id" value="<?= \V::app()->html->escape((string)$values['id']) ?>" required pattern="[a-z][a-z0-9_]{0,30}" maxlength="31"<?= $isNew ? '' : ' readonly' ?>>
			<div class="form-text"><?= \V::t('Lowercase, e.g. <code>search</code>: the tools are named <code>&lt;id&gt;_&lt;tool&gt;</code>.') ?></div>
		    </div>
		    <div class="col-md-8">
			<label class="form-label" for="ts-label"><?= \V::t('Label') ?></label>
			<input type="text" class="form-control" id="ts-label" name="label" value="<?= \V::app()->html->escape((string)$values['label']) ?>" required maxlength="80">
		    </div>
		    <div class="col-12">
			<label class="form-label" for="ts-description"><?= \V::t('Description') ?></label>
			<input type="text" class="form-control" id="ts-description" name="description" value="<?= \V::app()->html->escape((string)$values['description']) ?>">
			<div class="form-text"><?= \V::t('Shown in the AI step, and to the model with its tools.') ?></div>
		    </div>
		    <div class="col-12">
			<label class="form-label" for="ts-url"><?= \V::t('URL') ?></label>
			<input type="url" class="form-control font-monospace" id="ts-url" name="url" value="<?= \V::app()->html->escape((string)$values['url']) ?>" required placeholder="<?= \V::app()->html->escape(\V::t('http://localhost:8000/mcp')) ?>">
			<div class="form-text"><?= \V::t('The server\'s MCP endpoint (Streamable HTTP). It is called from this server, so it may be on this machine or its network.') ?></div>
		    </div>
		    <div class="col-12">
			<label class="form-label" for="ts-headers"><?= \V::t('Headers') ?></label>
			<textarea class="form-control font-monospace" id="ts-headers" name="headers" rows="3" placeholder="<?= \V::app()->html->escape(\V::t('Authorization: Bearer ...')) ?>"><?= \V::app()->html->escape((string)$values['headers']) ?></textarea>
			<div class="form-text"><?= \V::t('One per line, <code>Name: value</code>; sent with each request.') ?></div>
		    </div>
		</div>
	    </div>
	    <div class="col-xl-6">
		<div class="row g-3">
		    <div class="col-12">
			<label class="form-label" for="ts-tools"><?= \V::t('Tools the model may use') ?></label>
			<textarea class="form-control font-monospace" id="ts-tools" name="tools" rows="7"><?= \V::app()->html->escape((string)$values['tools']) ?></textarea>
			<div class="form-text"><?= \V::t('One per line. Empty: all the tools the server lists. Test shows them.') ?></div>
		    </div>
		    <div class="col-md-6">
			<label class="form-label" for="ts-max"><?= \V::t('Sessions at once') ?></label>
			<input type="number" class="form-control" id="ts-max" name="maxSessions" value="<?= \V::app()->html->escape((string)$values['maxSessions']) ?>" min="1" max="100" required>
			<div class="form-text"><?= \V::t('On the whole installation.') ?></div>
		    </div>
		    <div class="col-md-6">
			<label class="form-label" for="ts-per"><?= \V::t('Per account') ?></label>
			<input type="number" class="form-control" id="ts-per" name="maxSessionsPerAccount" value="<?= \V::app()->html->escape((string)$values['maxSessionsPerAccount']) ?>" min="1" max="100" required>
		    </div>
		</div>
	    </div>
	</div>
	<div class="pt-4">
	    <button type="submit" class="btn btn-primary"><?= \V::t('Save') ?></button>
	    <a href="<?= \V::app()->html->escape($back['href']) ?>" class="btn btn-outline-secondary"><?= \V::t('Cancel') ?></a>
	</div>
    </form>
</div>
