<?php
//the numbers: util\Format::number
/*
    the Assistant's settings page (AssistantController::settings;
    Only the settings of the chosen provider are shown (all are saved)
    //bring your own key: System (the installation's server: nothing to set; offered only when there is one: $system), Claude, OpenAI, Gemini, Ollama, Lemonade
    //(the Server URL's placeholder is the provider's own): one server (Server URL, API key), then Connect (AssistantController::connect): when it answers, the models it lists
    //are offered in Model; Effort for Claude only. The saved model is shown until the next Connect (the page connects by itself when there is one).
    //The monthly budget (not for System) and this month's spending ($usage). The System part is the provider's ($systemHtml: util\AssistantSystem, e.g. the System AI of
    //plugins\MultiTenant: its credits left and the account's monthly limit for the Assistant)
*/
use models\assistant\AssistantSettings;

$this->pageTitle = \V::t('Assistant settings');

$model = (string)$settings->model;
//system (offered), urls (the providers' own), the connected model is the saved one only for the saved provider
$connectJs = \util\JSON::encode([ 'url' => \V::app()->createUrl('/assistant/connect'), 'auto' => $model !== '' && (string)$settings->provider !== 'system',
    'system' => $system !== null, 'urls' => \data\AiProviders::chatUrls() ]);
$budget = AssistantSettings::budgetOf($settings);
//this month's spending, in % of the budget
$pct = $budget ? min(100, round($usage->cost / $budget * 100)) : 0;
//\V::app()->html->escape() called directly

\V::app()->cs->addPageScript("+function(o) {
    const form = document.getElementById('assistant-settings');
    if (!form)
	return;
    const provider = form.querySelector('[name=provider]');
    const select = form.querySelector('#assistant-model');
    const btn = form.querySelector('.btn-assistant-connect');
    const status = form.querySelector('.assistant-connect-status');

    //the settings of the chosen provider only
    //data-assistant-provider: the providers it is for (space-separated); the Server URL shows the provider's own
    const urlInput = form.querySelector('[name=url]');
    const show = () => {
	form.querySelectorAll('[data-assistant-provider]').forEach((el) => el.classList.toggle('d-none', !el.dataset.assistantProvider.split(' ').includes(provider.value)));
	urlInput.placeholder = o.urls[provider.value] || '';
    };
    //System only when the installation provides a server
    const sysOption = provider.querySelector('option[value=system]');
    if (sysOption && !o.system) {
	sysOption.disabled = true;
	sysOption.textContent += ' (' + app.utils.t('not available') + ')';
    }

    const setStatus = (cls, html) => {
	status.className = 'assistant-connect-status small ' + cls;
	status.innerHTML = html;
    };

    //the models offered: the server's, the current one chosen when it is among them (else the first)
    const setModels = (models) => {
	const current = select.value;
	select.innerHTML = models.map((m) => `<option value=\"\${app.utils.escapeHtml(m.id)}\">\${app.utils.escapeHtml(m.label)}</option>`).join('');
	select.value = models.some((m) => m.id === current) ? current : models[0].id;
    };

    //another provider: the models listed no longer apply (saved so, the Assistant is off until a model is chosen)
    const disconnected = () => {
	select.innerHTML = '<option value=\"\">' + app.utils.t('Connect to list the models') + '</option>';
	setStatus('text-muted', app.utils.t('Not connected'));
    };

    const connect = () => {
	btn.disabled = true;
	setStatus('text-muted', '<span class=\"spinner-border spinner-border-sm me-1\"></span>' + app.utils.t('Connecting…'));
	$.ajax({
	    url: o.url,
	    method: 'POST',
	    dataType: 'json',
	    headers: { 'X-Csrf-Token': $('meta[name=csrf-token]').attr('content') },
	    data: { provider: provider.value, url: form.querySelector('[name=url]').value, api_key: form.querySelector('[name=api_key]').value },
	}).done((r) => {
	    setModels(r.models || []);
	    setStatus('text-success', '<i class=\"bi bi-check-circle me-1\"></i>' + app.utils.tn('Connected: {:n} model. Choose one, then Save.', 'Connected: {:n} models. Choose one, then Save.', (r.models || []).length));
	}).fail((x, s) => {
	    setStatus('text-danger', '<i class=\"bi bi-exclamation-triangle me-1\"></i>' + app.utils.escapeHtml((x.responseJSON && x.responseJSON.error) || app.utils.t('Could not connect ({:status})', { status: x.status || s })));
	}).always(() => {
	    btn.disabled = false;
	});
    };

    //the API key's \"Stored\" placeholder (sys\\fields\Field_password) only while the provider and the server are the saved ones: otherwise the saved key
    //is not kept (AssistantController::settings)
    const keyInput = form.querySelector('[name=api_key]');
    const storedHint = keyInput.placeholder;
    const saved = [ provider.value, urlInput.value.trim() ];
    const keyHint = () => {
	keyInput.placeholder = provider.value === saved[0] && urlInput.value.trim() === saved[1] ? storedHint : '';
    };
    provider.addEventListener('change', keyHint);
    urlInput.addEventListener('input', keyHint);
    provider.addEventListener('change', () => {
	show();
	disconnected();
	//the saved key is not kept for another provider (AssistantController::settings)
	form.querySelector('[name=api_key]').value = '';
    });
    form.querySelectorAll('[name=url], [name=api_key]').forEach((el) => el.addEventListener('input', () => setStatus('text-muted', app.utils.t('Changed: Connect again to check'))));
    btn.addEventListener('click', (e) => {
	e.preventDefault();
	connect();
    });
    show();
    if (o.auto)
	connect();
}({$connectJs});");
?>

<div class="main-header py-2 px-3">
    <?= (new \sys\html\BtnExpandSidebar())->render() ?>
    <?= (new \sys\html\Breadcrumbs([ 'items' => [
	[ 'label' => \V::t('Home'), 'href' => '/site/index' ],
	[ 'label' => \V::t('Assistant settings') ],
    ]]))->render() ?>
</div>

<div class="main-body p-4">
    <?= \V::app()->form->create($settings, [ 'id' => 'assistant-settings' ]) ?>
	<!-- header -->
	<div class="d-flex align-items-center w-100 align-items-top">
	    <div>
		<h5><?= \V::t('Assistant settings') ?></h5>
		<span class="text-muted"><?= \V::t('Who builds workflows from your descriptions in the workflow designer, for every project of the account') ?></span>
	    </div>
	    <div class="flex-fill"></div>
	</div>

	<?php //two columns, to fit one screen: the provider and its server on the left, the budget on the right ?>
	<div class="row gx-5 pt-4">
	<div class="col-xl-6">
	    <?= $settings->schema['provider']->input([ 'cols' => '3,9' ]) ?>

	    <?php //System: what the installation provides ?>
	    <?php //the provider's part ($systemHtml: util\AssistantSystem::settingsHtml, the plugin's view: the model, the credits, the monthly limit) ?>
	    <div data-assistant-provider="system">
		<?php if ($systemHtml !== null): ?>
		<?= $systemHtml ?>
		<?php else: ?>
		<div class="form-group row mb-2">
		    <div class="col-sm-9 offset-sm-3 small text-muted">
			<i class="bi bi-exclamation-triangle me-1"></i><?= \V::t('This installation provides no System AI: choose a provider and set your own key.') ?>
		    </div>
		</div>
		<?php endif; ?>
	    </div>

	    <?php //your own server and key: every provider but System ?>
	    <div data-assistant-provider="anthropic openai gemini mistral ollama lemonade lmstudio vllm litellm">
	    <?= $settings->schema['url']->input([ 'cols' => '3,9' ]) ?>
	    <?= $settings->schema['api_key']->input([ 'cols' => '3,9', 'input' => [ 'autocomplete' => 'new-password' ] ]) ?>

	    <?php //Connect: the server's models in Model ?>
	    <div class="form-group row mb-2">
		<div class="col-sm-9 offset-sm-3 d-flex align-items-center gap-2">
		    <?php //the button keeps its label on one line (text-nowrap) ?>
		    <button type="button" class="btn btn-sm btn-outline-primary btn-assistant-connect text-nowrap flex-shrink-0"><i class="bi bi-plug me-1"></i><?= \V::t('Connect') ?></button>
		    <span class="assistant-connect-status small text-muted"><?= $model !== '' ? \V::t('Saved model: {:model}', [ 'model' => \V::app()->html->escape($model) ]) : \V::t('Not connected') ?></span>
		</div>
	    </div>

	    <?= \V::app()->form->field('model', [
		'id' => 'assistant-model',
		'type' => 'select',
		'label' => \V::t('Model'),
		'help' => \V::t('The models the server lists (Connect)'),
		'list' => $model !== '' ? [ $model => $model ] : [ '' => \V::t('Connect to list the models') ],
		'value' => $model,
		'cols' => '3,9',
	    ]) ?>
	    </div>

	    <div data-assistant-provider="anthropic">
		<?= $settings->schema['effort']->input([ 'cols' => '3,9' ]) ?>
	    </div>
	    <div data-assistant-provider="openai gemini mistral ollama lemonade lmstudio vllm litellm">
		<div class="form-text"><?= \V::t('The Server URL is reached from this application\'s server, so localhost means that machine. A local model needs a large context (the step types alone take about 10,000 tokens) and good tool calling.') ?></div>
	    </div>

	</div>
	<div class="col-xl-6">
	    <?php //the monthly budget, this month's spending ?>
	    <?php //the budget is for your own key (System: credits, above) ?>
	    <div data-assistant-provider="anthropic openai gemini mistral ollama lemonade lmstudio vllm litellm">
	    <h6 class="mt-4 mt-xl-2"><?= \V::t('Budget') ?></h6>
	    <?= $settings->schema['budget']->input([ 'cols' => '3,9', 'input' => [ 'inputmode' => 'decimal', 'placeholder' => \V::t('No limit') ] ]) ?>
	    </div>
	    <?php //your own key's spending (System: the credits, above) ?>
	    <div class="form-group row mb-2" data-assistant-provider="anthropic openai gemini mistral ollama lemonade lmstudio vllm litellm">
		<label class="col-sm-3 col-form-label"><?= \V::t('This month') ?></label>
		<div class="col-sm-9 pt-2">
		    <div class="small"><?= sprintf('%.2f USD', $usage->cost) ?><?= $budget ? ' ' . \V::t('of {:budget}', [ 'budget' => sprintf('%.2f USD', $budget) ]) : '' ?>
			&middot; <?= \V::t('{:requests} request(s), {:input} input / {:output} output tokens', [ 'requests' => \util\Format::number((int)$usage->requests), 'input' => \util\Format::number((int)$usage->input_tokens), 'output' => \util\Format::number((int)$usage->output_tokens) ]) ?></div>
		    <?php if ($budget): ?>
		    <div class="progress mt-1" style="height: 6px" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100">
			<div class="progress-bar <?= $pct >= 100 ? 'bg-danger' : ($pct >= 80 ? 'bg-warning' : '') ?>" style="width: <?= $pct ?>%"></div>
		    </div>
		    <?php endif; ?>
		    <div class="form-text"><?= \V::t('Counted by the Assistant from the tokens and the provider\'s list prices; your provider\'s bill is what counts. Since {:date} (UTC).', [ 'date' => \util\Format::date(gmdate('Y-m-01')) ]) ?></div>
		</div>
	    </div>

	    <?php //what the Assistant may read (data_access), for every provider ?>
	    <h6 class="mt-4"><?= \V::t('Data access') ?></h6>
	    <?= $settings->schema['data_access']->input([ 'cols' => '3,9' ]) ?>
	    <div class="form-text">
		<?= \V::t('<strong>Structure only</strong>: the Assistant sees what the project is made of (data tables and their columns, workflows, step types, file names, variable names), and can build with it, but reads no rows, file contents, images, run results or variable values.') ?><br>
		<?= \V::t('<strong>Structure and data</strong>: it may also read and change rows, read files and images, and run workflows, with the rights of the person asking. What it reads is sent to the Assistant\'s AI provider. The <strong>Explain</strong> button of failed runs needs this one.') ?>
	    </div>
	</div>
	</div>

	<div class="pt-3">
	    <button type="submit" class="btn btn-primary"><?= \V::t('Save') ?></button>
	</div>
    <?= \V::app()->form->end() ?>
</div>
