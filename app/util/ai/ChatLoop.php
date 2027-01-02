<?php

/*
    a conversation with the Assistant's model (the account's Assistant settings: models\assistant\AssistantSettings: provider, url, api_key, model, effort), with tools.
    The Assistant (util\assistant\Agent: its conversations, the designer's panel included), the judge of a workflow's tests (util\agent\TestRuns: complete()) and the plugins speak
    to the model through it: run() is the loop of turns, with the caller's options (what a tool call does, waiting for the person, stopping, sending the model back to work);
    what a tool does and what the answer becomes are the caller's.

    The provider (System: the installation's server, AssistantSettings::system; Claude, OpenAI, Gemini, Ollama, Lemonade, ...) is resolved to its server (resolve) and spoken
    to with its protocol (data\AiProviders: anthropic | openai), raw HTTP as models\node\NodeAppClaude / NodeAppOpenAI; no model in the settings (OpenAI-compatible): the first
    one the server lists. models(): the server's models (the settings page's Connect).

	run(&$messages, $tools, $system, $o) the turns until the model is done (or waits for the person, is stopped, spent the budget)
	turn(&$messages, $tools, $system)   one call to the model: its turn added to $messages as the provider wants it => { text, calls: [ [ id, name, args ] ], stop, usage }
	addResults(&$messages, $results)    the results of the calls of one turn ([ [ id, text, isError, images ] ]) added to $messages
	userMessage($text)                  a message of the person, as $messages hold it
	complete($system, $prompt)          one question without tools
    $messages are the provider's own (Anthropic content blocks, OpenAI chat messages): kept between turns of one request, or saved to go on later (a call waiting for the person).

    The cost of each turn is counted (AssistantSettings::pricesOf, or credits with $rates); the caller stops when $budget is spent (spent()).
    Spending: reserve() before a request (the monthly budget, System credits reserved), settle() after it (also after a failure: the tokens were spent).
*/

namespace util\ai;

use models\assistant\AssistantSettings;
use models\assistant\AssistantUsage;
use util\AssistantSystem;

class ChatLoop {
    const MAX_TOKENS = 32000;
    //most calls to the model per request (run(); each tool use is one more)
    const MAX_ROUNDS = 12;
    //per call to the model (s)
    const TIMEOUT = 600;
    //for listing the server's models (Connect, s)
    const MODELS_TIMEOUT = 20;
    //the largest answer read (bytes)
    const MAX_RESPONSE = 10 * 1024 * 1024;

    protected $aid;
    protected $cred;
    protected $model;
    protected $effort;
    protected $provider;
    //CLD: 2027-01-02T20:00:00+02:00: whether the server is the installation's (System), else the account's: public addresses only, or those the installation allows (util\Http::aiGuard)
    protected $installation = false;
    //the API the provider speaks: anthropic | openai; the prices [ input, output, cache read ] USD per 1M tokens (null: not known)
    protected $protocol;
    protected $prices;

    //what may still be spent by this request (null: no limit); what the turns since the last reset() spent: cost (USD), usage (tokens), set also when a request fails;
    //with $rates (System: the credits per 1M tokens, AssistantWallet::ratesOf) $budget is in credits, and $credits what was used
    public $budget = null;
    public $cost = 0.0;
    public $usage = [];
    public $rates = null;
    public $credits = 0.0;

    //CLD: 2027-01-03T00:30:00+02:00: keeps the credits reserved for this request while it runs (renewal()), after each turn and before the next round: fn() => those it still has, the new $budget; null: unchanged
    public $renew = null;

    //the call to the API: fn(array $headers, ?array $body (null: GET), string $path (/v1/messages, /chat/completions, /models)) => object (the decoded answer);
    //null = HTTP (the checks give their own)
    public $transport = null;

    //account $aid's Assistant ($settings: models\assistant\AssistantSettings, or an object with the same fields; default: the account's); the provider, the server and its key
    //are the settings' (credentialOf)
    public function __construct($aid, $settings = null) {
	$this->aid = $aid;
	$settings = $settings ?? \V::app()->om->findOne('AssistantSettings', [ 'aid' => $aid ]);
	//System: the installation's server
	$this->installation = self::providerOf($settings) === 'system';
	$settings = self::resolve($settings);

	$this->provider = self::providerOf($settings);
	$this->protocol = \data\AiProviders::DATA[$this->provider]['protocol'];
	$this->cred = self::credentialOf($settings);
	$this->prices = AssistantSettings::pricesOf($settings);
	$this->reset();
	//OpenAI-compatible: the model ('' = the server's first, see turn); effort is Claude's only
	if ($this->protocol === 'openai') {
	    $this->model = trim((string)($settings->model ?? ''));
	    return;
	}
	$model = trim((string)($settings->model ?? ''));
	$this->model = $model !== '' ? $model : \data\AiProviders::DEFAULT_MODEL;
	//an unknown effort is the default (the API refuses it)
	$effort = (string)($settings->effort ?? '');
	$this->effort = array_key_exists($effort, \data\AiProviders::EFFORT) ? $effort : \data\AiProviders::DEFAULT_EFFORT;
    }

    //the counters at zero (a new request)
    public function reset() {
	$this->usage = [ 'input_tokens' => 0, 'output_tokens' => 0, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0 ];
	$this->cost = 0.0;
	$this->credits = 0.0;
    }

    //whether $budget is spent (with credits: the credits reserved for the request)
    public function spent() {
	return $this->budget !== null && ($this->rates !== null ? $this->credits : $this->cost) >= $this->budget;
    }

    public function protocol() {
	return $this->protocol;
    }

    // ------------------------------------------------------------------------------------
    //the settings

    //the server of the Assistant's settings $settings (provider, url, api_key; System: the installation's server, resolve) as a credential: baseUrl,
    //httpAuth by the provider's protocol (Anthropic: x-api-key and anthropic-version, as models\credential\CredentialAnthropic; OpenAI-compatible: Bearer, when there is a key),
    //provides (the provider)
    public static function credentialOf($settings) {
	$settings = self::resolve($settings);
	$provider = self::providerOf($settings);
	$url = trim((string)($settings->url ?? ''));
	return new class($provider, $url !== '' ? $url : \data\AiProviders::chatUrls()[$provider], (string)($settings->api_key ?? '')) {
	    public function __construct(private $provider, public $baseUrl, private $apiKey) {}
	    public function httpAuth() {
		if (\data\AiProviders::DATA[$this->provider]['protocol'] === 'anthropic')
		    return [ 'headers' => [ 'x-api-key' => $this->apiKey, 'anthropic-version' => \data\AiProviders::DATA['anthropic']['api_version'] ], 'query' => [] ];
		return [ 'headers' => $this->apiKey !== '' ? [ 'Authorization' => 'Bearer ' . $this->apiKey ] : [], 'query' => [] ];
	    }
	    public function provides($capability) { return $capability === $this->provider; }
	};
    }

    //whether the Assistant can work with $settings: a model was chosen (after a Connect, on the settings page); System: when the installation provides a server
    public static function isReady($settings) {
	if (self::providerOf($settings) === 'system')
	    return AssistantSettings::systemAvailable();
	return trim((string)($settings->model ?? '')) !== '';
    }

    //$settings with the System provider replaced by the installation's server (AssistantSettings::system: its provider, URL, key, model, effort,
    //prices; the account's own fields are not used); others as they are. Fails when the installation provides none
    public static function resolve($settings) {
	if (self::providerOf($settings) !== 'system')
	    return $settings;
	$system = AssistantSettings::system();
	if ($system === null)
	    throw new \ErrorException('this installation provides no System AI: choose a provider and set your key in Assistant settings (Settings menu)');
	return $system;
    }

    //the models the server of $settings lists, by the provider's protocol (Anthropic: GET /v1/models, OpenAI-compatible: GET /models): [ { id, label } ], in the server's
    //order; Gemini's ids come as models/<id>: listed without the prefix (its chat completions take both). \ErrorException when it cannot be reached or refuses the key.
    //$transport: as the instances' (the checks)
    public static function models($settings, $transport = null) {
	$installation = self::providerOf($settings) === 'system';
	$settings = self::resolve($settings);
	$provider = self::providerOf($settings);
	$protocol = \data\AiProviders::DATA[$provider]['protocol'];
	$cred = self::credentialOf($settings);
	$path = $protocol === 'anthropic' ? '/v1/models?limit=1000' : '/models';
	$headers = $cred->httpAuth()['headers'];
	$r = $transport !== null ? $transport($headers, null, $path)
	    : self::http(rtrim((string)$cred->baseUrl, '/') . $path, $headers, null, self::nameOf($provider), self::MODELS_TIMEOUT, $installation);
	$r = json_decode(\util\JSON::encode($r), true);
	$models = [];
	foreach((array)($r['data'] ?? []) as $m) {
	    $id = is_array($m) ? trim((string)($m['id'] ?? '')) : '';
	    if ($provider === 'gemini')
		$id = preg_replace('~^models/~', '', $id);
	    if ($id === '' || isset($models[$id]))
		continue;
	    $name = trim((string)($m['display_name'] ?? ''));
	    $models[$id] = [ 'id' => $id, 'label' => $name !== '' && $name !== $id ? "{$name} ({$id})" : $id ];
	}
	return array_values($models);
    }

    //the provider of the Assistant's settings $settings (a missing or unknown value: the default)
    public static function providerOf($settings) {
	$p = (string)($settings->provider ?? '');
	return array_key_exists($p, AssistantSettings::providers()) ? $p : AssistantSettings::DEFAULT_PROVIDER;
    }

    //who answers, in messages
    protected static function nameOf($provider) {
	return \data\AiProviders::name($provider, 'The server');
    }

    // ------------------------------------------------------------------------------------
    //spending

    //before a request of account $aid with its Assistant's settings $settings: the monthly budget (AssistantSettings::budgetOf) refused once it is spent, else what is left
    //limits the request; System: paid in credits, the model's rates (AssistantWallet::ratesOf), then credits reserved (at most the installation's per-request limit, within the
    //account's monthly limit) limit it, settled after it (settle). => [ left (null: no limit), rates (null: not System), system (the provider; null), hold (null) ];
    //\ErrorException when the request cannot be made, its code the HTTP status that says why (400 not set up, 429 spent, 503 not priced / not reserved)
    public static function reserve($aid, $settings) {
	if (!$settings || !self::isReady($settings))
	    throw new \ErrorException('The Assistant is not set up: connect to a server and choose a model in Assistant settings (Settings menu)', 400);
	$budget = AssistantSettings::budgetOf($settings);
	$left = $budget !== null ? $budget - AssistantUsage::current($aid)->cost : null;
	if ($left !== null && $left <= 0)
	    throw new \ErrorException(sprintf('The Assistant\'s monthly budget (%.2f USD) is spent: it is available again next month, or raise the budget in Assistant settings (Settings menu)', $budget), 429);
	//the provider of a plugin (util\AssistantSystem: its rates, reserve, settle)
	$system = self::providerOf($settings) === 'system' ? AssistantSystem::provider() : null;
	if ($system === null)
	    return [ $left, null, null, null ];
	//System AI's credits (plugins\MultiTenant: SystemAiWallet, SystemAi::maxCreditsPerRequest)
	$rates = $system->rates(self::resolve($settings));
	if ($rates === null) {
	    \V::app()->log->error('Assistant: no credit rates for the System AI model (its plugin\'s credit rates)');
	    throw new \ErrorException('The Assistant of this installation is not priced yet: ask its administrator', 503);
	}
	try {
	    $hold = $system->reserve($aid, (int)$settings->credit_cap ?: null);
	} catch (\ErrorException $e) {
	    throw new \ErrorException($e->getMessage(), 503);
	}
	if ($hold === null)
	    throw new \ErrorException('The Assistant\'s credits are used up' . ((int)$settings->credit_cap ? ' (or the account\'s monthly limit is reached)' : '')
		. ': the monthly allowance comes back on the 1st; ask who manages the account for a top-up', 429);
	return [ $hold[1], $rates, $system, $hold ];
    }

    //CLD: 2027-01-03T00:30:00+02:00: $renew of $loop, whose request for $ref (as settle()) was reserved as $reserved (reserve()); null: no credits reserved, or a System provider that does not renew
    public static function renewal($aid, array $reserved, $loop, $ref = '') {
	[ , , $system, $hold ] = $reserved;
	return $hold !== null && $system !== null && method_exists($system, 'renew') ? fn() => $system->renew($aid, $hold, $loop, (string)$ref) : null;
    }

    //after a request of account $aid: what $loop spent (null: no model answered) added to the account's month (AssistantUsage), the reservation of $reserved (reserve())
    //settled for $ref (the workflow's id, '' for none) => [ credits charged, credits left (null: unknown) ]
    public static function settle($aid, array $reserved, $loop, $ref = '') {
	if ($loop !== null && array_sum($loop->usage)) {
	    try {
		AssistantUsage::add($aid, $loop->cost, $loop->usage);
	    } catch (\Exception $e) {
		\V::app()->log->error('Assistant: the usage was not recorded: ' . $e->getMessage());
	    }
	}
	[ , , $system, $hold ] = $reserved;
	if ($hold === null || $system === null)
	    return [ 0, null ];
	return $system->settle($aid, $hold, $loop, (string)$ref);
    }

    //the cost (USD) of $usage (tokens) at the prices; 0 when they are not known (the settings ask for them when there is a budget)
    protected function costOf(array $usage) {
	if ($this->prices === null)
	    return 0.0;
	[ $in, $out, $cacheRead ] = $this->prices;
	return ((int)($usage['input_tokens'] ?? 0) * $in + (int)($usage['output_tokens'] ?? 0) * $out
	    + (int)($usage['cache_read_input_tokens'] ?? 0) * $cacheRead + (int)($usage['cache_creation_input_tokens'] ?? 0) * $in * \util\AiPrices::CACHE_WRITE) / 1000000;
    }

    //$usage (a turn's tokens) added to the counters
    protected function count(array $usage) {
	foreach($usage as $k => $n)
	    $this->usage[$k] = ($this->usage[$k] ?? 0) + $n;
	$this->cost += $this->costOf($usage);
	if ($this->rates !== null)
	    //the System provider counts them (util\AssistantSystem)
	    $this->credits += AssistantSystem::provider()->credits($this->rates, $usage);
    }

    // ------------------------------------------------------------------------------------
    //the conversation

    //one question without tools (the judge of a test: util\agent\TestRuns): the answer's text. cost, usage, credits: of this call. \ErrorException when it fails
    public function complete($system, $prompt) {
	$this->reset();
	$usage = [];
	if ($this->protocol === 'openai') {
	    if ($this->model === '')
		$this->model = $this->serverModel();
	    $r = json_decode(\util\JSON::encode($this->request('/chat/completions', $this->cred->httpAuth()['headers'], [ 'model' => $this->model, 'messages' => [ [ 'role' => 'system', 'content' => $system ], [ 'role' => 'user', 'content' => $prompt ] ] ])), true);
	    if (!is_array($r['choices'][0]['message'] ?? null))
		throw new \ErrorException('the server answered without a message');
	    $text = trim(preg_replace('~<think>.*?</think>~s', '', (string)($r['choices'][0]['message']['content'] ?? '')));
	    $usage = [ 'input_tokens' => (int)($r['usage']['prompt_tokens'] ?? 0), 'output_tokens' => (int)($r['usage']['completion_tokens'] ?? 0) ];
	} else {
	    $r = $this->request('/v1/messages', $this->cred->httpAuth()['headers'], [ 'model' => $this->model, 'max_tokens' => self::MAX_TOKENS, 'system' => $system, 'messages' => [ [ 'role' => 'user', 'content' => $prompt ] ], 'output_config' => [ 'effort' => $this->effort ] ]);
	    foreach([ 'input_tokens', 'output_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens' ] as $k)
		$usage[$k] = (int)($r->usage->{$k} ?? 0);
	    if ((string)($r->stop_reason ?? '') === 'refusal')
		throw new \ErrorException('Claude declined the request');
	    $text = [];
	    foreach(is_array($r->content ?? null) ? $r->content : [] as $block)
		if ((string)($block->type ?? '') === 'text')
		    $text[] = (string)$block->text;
	    $text = trim(implode("\n", $text));
	}
	$this->count($usage);
	return $text;
    }

    //the turns until the model is done: a turn, its calls handled by the caller, their results added, again; the same loop for every conversation of the Assistant
    //(util\assistant\Agent::work). $o, how the caller wants it:
    //	calls    fn(array $calls, array $messages, int $round): the results of one turn's calls ([ [ id, text, isError, images ] ], one per call, in their order), or null:
    //	         the loop waits (a call waits for the person: the caller keeps $messages and goes on later, with round)
    //	text     fn(string $text): a turn's text, when it has one
    //	stop     fn(): bool, the person asked to stop (before each turn)
    //	more     fn(int $round): the model is done (no calls): a message sending it back to work (the canvas's reminders: util\assistant\Canvas), null: done
    //	round    the first round (default 1; going on after a wait: the round after the saved one); rounds: the most rounds (default MAX_ROUNDS)
    //	who, smaller   in the errors: who did not finish, what to ask for ('the assistant', 'a smaller change')
    //=> [ end: done | waiting | stopped | spent, round: the last round with a turn, why: spent, why (the budget or the credits) ];
    //\ErrorException: not done in `rounds` rounds, an answer cut off without calls
    public function run(array &$messages, array $tools, array $system, array $o) {
	$rounds = $o['rounds'] ?? self::MAX_ROUNDS;
	$smaller = $o['smaller'] ?? 'a smaller part of it';
	for($round = $o['round'] ?? 1; ; $round++) {
	    if (isset($o['stop']) && $o['stop']())
		return [ 'end' => 'stopped', 'round' => $round - 1 ];
	    if ($round > 1 && $this->renew !== null)
		$this->budget = ($this->renew)() ?? $this->budget;
	    //the budget (with credits: those reserved for the request) spent: no more turns (the last turn's calls ran)
	    if ($round > 1 && $this->spent())
		return [ 'end' => 'spent', 'round' => $round - 1,
		    'why' => $this->rates !== null ? 'the credits reserved for this request are used up' : 'the monthly budget of the Assistant is spent' ];
	    if ($round > $rounds)
		throw new \ErrorException(($o['who'] ?? 'the model') . " did not finish in {$rounds} rounds: ask for {$smaller}");
	    $turn = $this->turn($messages, $tools, $system);
	    //what it used is noted at once: charged also when the process is killed
	    if ($this->renew !== null)
		$this->budget = ($this->renew)() ?? $this->budget;
	    if ($turn['text'] !== '' && isset($o['text']))
		$o['text']($turn['text']);
	    if ($turn['stop'] === 'cut' && !$turn['calls'])
		throw new \ErrorException("the answer was cut off: ask for {$smaller}");
	    if ($turn['stop'] === 'pause')
		continue;
	    if (!$turn['calls']) {
		$more = isset($o['more']) && $round < $rounds ? $o['more']($round) : null;
		if ($more === null)
		    return [ 'end' => 'done', 'round' => $round ];
		$messages[] = $this->userMessage($more);
		continue;
	    }
	    $results = $o['calls']($turn['calls'], $messages, $round);
	    if ($results === null)
		return [ 'end' => 'waiting', 'round' => $round ];
	    $this->addResults($messages, $results);
	}
    }

    //a message of the person ($text) as $messages hold it
    public function userMessage($text) {
	return [ 'role' => 'user', 'content' => (string)$text ];
    }

    //one turn of the model on $messages (the provider's, ending with the person's message or tool results), with $tools ([ { name, description, input_schema } ]) and the
    //system prompt $system ([ [ text, cached ] ]: Anthropic caches up to the last cached part; OpenAI-compatible: one system message): the turn added to $messages, its usage counted
    //=> { text, calls: [ [ id, name, args (null: not JSON) ] ], stop: tool_use | end | pause | cut, usage }
    public function turn(array &$messages, array $tools, array $system) {
	$turn = $this->protocol === 'openai' ? $this->turnOpenAI($messages, $tools, $system) : $this->turnAnthropic($messages, $tools, $system);
	$this->count($turn['usage']);
	return $turn;
    }

    //one turn of Claude
    protected function turnAnthropic(array &$messages, array $tools, array $system) {
	$body = [
	    //the account's model and effort
	    'model' => $this->model,
	    'max_tokens' => self::MAX_TOKENS,
	    'system' => array_map(fn($s) => [ 'type' => 'text', 'text' => (string)$s[0] ] + (!empty($s[1]) ? [ 'cache_control' => [ 'type' => 'ephemeral' ] ] : []), $system),
	    'messages' => $messages,
	] + ($tools ? [ 'tools' => $tools ] : []) + [
	    'output_config' => [ 'effort' => $this->effort ],
	    //the conversation so far (rounds of this request) is cached too
	    'cache_control' => [ 'type' => 'ephemeral' ],
	];
	$headers = $this->cred->httpAuth()['headers'];
	//a declined request is retried on the model Anthropic recommends (as NodeAppClaude)
	if (preg_match(\data\AiProviders::DATA['anthropic']['fallback_models'], $this->model)) {
	    $body['fallbacks'] = 'default';
	    $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
	}
	$r = $this->request('/v1/messages', $headers, $body);

	$stop = (string)($r->stop_reason ?? '');
	if ($stop === 'refusal') {
	    $d = $r->stop_details ?? null;
	    throw new \ErrorException('Claude declined the request' . (!empty($d->explanation) ? ': ' . $d->explanation : ''));
	}
	$content = is_array($r->content ?? null) ? $r->content : [];
	//the whole turn goes back as it came (thinking blocks included)
	$messages[] = [ 'role' => 'assistant', 'content' => $content ];
	$text = [];
	$calls = [];
	foreach($content as $block) {
	    $type = (string)($block->type ?? '');
	    if ($type === 'text')
		$text[] = (string)$block->text;
	    elseif ($type === 'tool_use')
		$calls[] = [ (string)$block->id, (string)$block->name, is_object($block->input ?? null) ? json_decode(\util\JSON::encode($block->input), true) ?: [] : [] ];
	}
	$usage = [];
	foreach([ 'input_tokens', 'output_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens' ] as $k)
	    $usage[$k] = (int)($r->usage->{$k} ?? 0);
	return [ 'text' => trim(implode("\n", $text)), 'calls' => $calls, 'usage' => $usage,
	    'stop' => [ 'max_tokens' => 'cut', 'pause_turn' => 'pause', 'tool_use' => 'tool_use' ][$stop] ?? 'end' ];
    }

    //one turn of an OpenAI-compatible model (as turnAnthropic). No max_tokens: the server's own limit (local models have small contexts); reasoning
    //between <think> tags is left out of the answer (as NodeAppOpenAI)
    protected function turnOpenAI(array &$messages, array $tools, array $system) {
	if ($this->model === '')
	    $this->model = $this->serverModel();
	$systemText = implode("\n\n", array_map(fn($s) => (string)$s[0], $system));
	$body = [ 'model' => $this->model, 'messages' => $systemText !== '' ? array_merge([ [ 'role' => 'system', 'content' => $systemText ] ], $messages) : $messages, 'tools' => [] ];
	foreach($tools as $t)
	    $body['tools'][] = [ 'type' => 'function', 'function' => [ 'name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['input_schema'] ] ];
	if (!$body['tools'])
	    unset($body['tools']);
	$r = json_decode(\util\JSON::encode($this->request('/chat/completions', $this->cred->httpAuth()['headers'], $body)), true);

	$choice = is_array($r['choices'][0] ?? null) ? $r['choices'][0] : null;
	if (!$choice || !is_array($choice['message'] ?? null))
	    throw new \ErrorException('the server answered without a message');
	$msg = $choice['message'];
	//the assistant turn back into the conversation, its tool calls with it
	$turn = [ 'role' => 'assistant', 'content' => isset($msg['content']) ? (string)$msg['content'] : null ];
	$calls = [];
	if (!empty($msg['tool_calls']) && is_array($msg['tool_calls'])) {
	    $turn['tool_calls'] = $msg['tool_calls'];
	    foreach($msg['tool_calls'] as $i => $tc) {
		$args = $tc['function']['arguments'] ?? '';
		$args = is_array($args) ? $args : (trim((string)$args) === '' ? [] : json_decode((string)$args, true));
		$calls[] = [ (string)($tc['id'] ?? 'call_' . $i), (string)($tc['function']['name'] ?? ''), is_array($args) ? $args : null ];
	    }
	}
	$messages[] = $turn;
	$finish = (string)($choice['finish_reason'] ?? '');
	return [ 'text' => trim(preg_replace('~<think>.*?</think>~s', '', (string)($msg['content'] ?? ''))), 'calls' => $calls,
	    'usage' => [ 'input_tokens' => (int)($r['usage']['prompt_tokens'] ?? 0), 'output_tokens' => (int)($r['usage']['completion_tokens'] ?? 0) ],
	    'stop' => $calls ? 'tool_use' : ($finish === 'length' ? 'cut' : 'end') ];
    }

    //the results of the calls of one turn ($results: [ [ id, text, isError, images: [ [ mimeType, data (base64) ] ] ] ]) added to $messages: Anthropic, one user turn of tool_result
    //blocks (their images as image blocks in them); OpenAI, one `tool` message per call, then the images in one user message
    public function addResults(array &$messages, array $results) {
	if ($this->protocol === 'openai') {
	    $images = [];
	    foreach($results as [ $id, $text, $isError, $resultImages ]) {
		$messages[] = [ 'role' => 'tool', 'tool_call_id' => $id, 'content' => ($isError ? 'ERROR: ' : '') . $text . ($resultImages ? ' [' . count($resultImages) . ' image(s): in the next message]' : '') ];
		foreach($resultImages as $image)
		    $images[] = $image;
	    }
	    if ($images) {
		$content = [ [ 'type' => 'text', 'text' => 'The images returned by the tools:' ] ];
		foreach($images as $image)
		    $content[] = [ 'type' => 'image_url', 'image_url' => [ 'url' => 'data:' . $image[0] . ';base64,' . $image[1] ] ];
		$messages[] = [ 'role' => 'user', 'content' => $content ];
	    }
	    return;
	}
	$messages[] = [ 'role' => 'user', 'content' => array_map(function($r) {
	    $body = $r[1];
	    if ($r[3]) {
		$body = [ [ 'type' => 'text', 'text' => $r[1] ] ];
		foreach($r[3] as $image)
		    $body[] = [ 'type' => 'image', 'source' => [ 'type' => 'base64', 'media_type' => $image[0], 'data' => $image[1] ] ];
	    }
	    return [ 'type' => 'tool_result', 'tool_use_id' => $r[0], 'content' => $body, 'is_error' => $r[2] ];
	}, $results) ];
    }

    // ------------------------------------------------------------------------------------
    //the API

    //no model in the account settings: the first one the server lists (GET <base URL>/models)
    protected function serverModel() {
	$r = json_decode(\util\JSON::encode($this->request('/models', $this->cred->httpAuth()['headers'], null)), true);
	$id = is_array($r['data'][0] ?? null) ? trim((string)($r['data'][0]['id'] ?? '')) : '';
	if ($id === '')
	    throw new \ErrorException('the server lists no model: choose one in Assistant settings (Settings menu)');
	return $id;
    }

    //a call to the credential's API ($body null: GET): the decoded answer (objects)
    protected function request($path, array $headers, $body) {
	if ($this->transport !== null)
	    return ($this->transport)($headers, $body, $path);
	return self::http(rtrim((string)$this->cred->baseUrl, '/') . $path, $headers, $body, self::nameOf($this->provider), self::TIMEOUT, $this->installation);
    }

    //$body null: GET (the server's models); $name: who answers, in messages; $timeout (s); $installation: the installation's server
    protected static function http($url, array $headers, ?array $body, $name, $timeout = self::TIMEOUT, $installation = false) {
	$o = \util\Http::aiGuard($installation) + [ 'headers' => $headers + [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ], 'timeout' => $timeout, 'maxBytes' => self::MAX_RESPONSE ];
	if ($body !== null)
	    $o['json'] = $body;
	$r = \util\Http::request($body !== null ? 'POST' : 'GET', $url, $o);
	if ($r['tooLarge'])
	    throw new \ErrorException('the answer is too large');
	//the OpenAI-compatible servers' error shapes: { error: { message } }, { error: text }, { message }
	if ($r['error'] !== null)
	    throw new \ErrorException("no answer from " . \util\Http::shown($url) . ": {$r['error']}");
	$status = $r['status'];
	$data = json_decode($r['body']);
	if ($status >= 400) {
	    $m = is_object($data) ? ($data->error->message ?? (is_string($data->error ?? null) ? $data->error : ($data->message ?? null))) : null;
	    throw new \ErrorException("{$name} answered HTTP status {$status}" . (is_string($m) && $m !== '' ? ': ' . mb_substr($m, 0, 500) : ''));
	}
	if (!is_object($data))
	    throw new \ErrorException("{$name} did not answer JSON (is the Server URL in Assistant settings right?)");
	return $data;
    }
}
