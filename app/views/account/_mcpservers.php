<?php
/*
    the installation's MCP servers, a tab of the account's settings without the MultiTenant plugin (for the owners; AccountController::settings:
    $servers, $open, $enabled: the account's switches)
*/
?>
<div class="mt-3">
    <?php require(dirname(__DIR__) . '/mcpservers/_table.php'); ?>
</div>
