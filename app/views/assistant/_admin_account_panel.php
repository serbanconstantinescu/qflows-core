<?php
/*
    the account's Assistant in the administration (hook admin:account-panels; its System credits: plugins\MultiTenant's panel): $settings
    (AssistantSettings|null), $usage (AssistantUsage::current: this month on its own key)
*/
use models\assistant\AssistantSettings;

$provider = (string)($settings->provider ?? '');
?>
<h6><?= \V::t('Assistant') ?></h6>
<div class="small text-muted mb-4">
    <?= \V::t('Provider: {:provider}', [ 'provider' => \V::app()->html->escape($provider !== '' ? (AssistantSettings::providers()[$provider] ?? $provider) : \V::t('not set up')) ]) ?>
    <?php if ($provider !== '' && $provider !== 'system'): ?> &middot; <?= \V::t('this month {:cost}, {:n} request(s) on its own key', [ 'cost' => sprintf('%.2f USD', $usage->cost), 'n' => \util\Format::number((int)$usage->requests) ]) ?><?php endif; ?>
</div>
