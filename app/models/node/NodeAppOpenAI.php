<?php

/*
OpenAI - an AI step (NodeAppAi: prompt, tools, agent loop) on the OpenAI API or a compatible server (POST <base URL>/chat/completions)
    with an OpenAI API credential (models\credential\CredentialOpenAI):
    the model is one the server has (credential Test lists them); optional temperature.
    Tools are offered as functions (tool_calls, results as `tool` messages).
    JSON answers: a system prompt instruction (with the schema when given).
    Reasoning written by local models between <think> tags is left out of the answer
    //images (prompt, tool results) as image_url parts with data: URLs (the model must read images, e.g. a vision model); `tool` messages are text only, so
    the images of tool results follow them in a user message
    //files: images as image_url parts, PDFs as file parts (PDFs as Auto: documents on api.openai.com only), text files as text parts
*/

namespace models\node;

class NodeAppOpenAI extends NodeAppAi {
    public static $name = 'openai';
    public static $label = 'OpenAI';
    public static $icon = 'bi-openai';

    const CAPABILITY = 'openai';
    const PROVIDER = \data\AiProviders::DATA[self::CAPABILITY]['name'];
    //CLD: 2026-11-27T10:00:00Z: true: JSON answers also sent as response_format (json_schema with the schema, else json_object), so the server can only write valid JSON;
    //off here (compatible servers may reject it), on for Lemonade (llama.cpp). Not with tools: the model must still be able to call them
    const RESPONSE_FORMAT = false;
    //CLD: 2026-11-29T10:00:00Z: true: before each call the prompt (estimated, about 4 characters a token) and Max tokens are checked against the model's context
    //(GET <base URL>/models: context_length), and a request that does not fit fails with that, instead of the garbage a local model writes past its context; on for Lemonade
    const CONTEXT_CHECK = false;

    //the model's context in tokens (contextLength: null when the server does not say), asked once per run
    protected $context = [];

    protected static function providerSchema() {
	return [
	    [
		//under "Advanced…" (the designer's closed section of the technical settings); 4 wide, not on a new line
		'key' => 'temperature',
		'type' => 'text',
		'label' => 'Temperature',
		'default' => '',
		//3 wide on a new line
		'help' => '0 - 2; empty: the default',
		'validate' => [ [ 'regex', 'pattern' => '^(0(\.\d+)?|1(\.\d+)?|2(\.0+)?)$', 'skipEmpty' => true, 'message' => 'A number from 0 to 2' ] ],
		//placeholder: what an empty value means
		'ui' => [ 'advanced' => true, 'width' => 4, 'placeholder' => 'Provider default' ],
	    ],
	];
    }

    //the Model field (a select of the credential's recorded models) is NodeAppAi's configSchema()
    //$files: their parts before the prompt's text (filePart)
    protected function startConversation($cred, $system, $prompt, $schema, array $files = []) {
	if ($schema !== null)
	    $system = trim($system . "\n\n" . self::jsonInstruction($schema));
	$messages = [];
	if ($system !== '')
	    $messages[] = [ 'role' => 'system', 'content' => $system ];
	$content = $prompt;
	if ($files) {
	    $content = array_map([ self::class, 'filePart' ], $files);
	    $content[] = [ 'type' => 'text', 'text' => $prompt ];
	}
	$messages[] = [ 'role' => 'user', 'content' => $content ];
	return [ 'messages' => $messages ];
    }

    //PDFs as Auto: the PDF itself on OpenAI's API (api.openai.com); a compatible server (Lemonade, vLLM, ...) gets their text and images
    protected function pdfAsDocuments($cred) {
	return strtolower((string)parse_url((string)($cred->baseUrl ?? ''), PHP_URL_HOST)) === 'api.openai.com';
    }

    //a file part as a content part: an image (image_url), a PDF (file: its name and a data: URL), text
    protected static function filePart(array $part) {
	return match($part['type']) {
	    'image' => self::imagePart([ $part['mime'], $part['data'] ]),
	    'pdf' => [ 'type' => 'file', 'file' => [ 'filename' => (string)$part['name'], 'file_data' => 'data:application/pdf;base64,' . $part['data'] ] ],
	    default => [ 'type' => 'text', 'text' => self::fileAsText($part) ],
	};
    }

    //an image as a content part (data: URL)
    protected static function imagePart(array $image) {
	return [ 'type' => 'image_url', 'image_url' => [ 'url' => 'data:' . $image[0] . ';base64,' . $image[1] ] ];
    }

    protected function callModel($cred, array &$state, array $tools, $schema) {
	$model = trim((string)$this->cfg('model', ''));
	$body = [
	    'model' => $model,
	    'messages' => $state['messages'],
	    'max_tokens' => max(1, min(self::MAX_TOKENS, (int)$this->cfg('maxTokens', 16000))),
	];
	if (trim((string)$this->cfg('temperature', '')) !== '')
	    $body['temperature'] = (float)$this->cfg('temperature');
	//CLD: 2026-11-29T11:00:00Z: a server's own request fields (Lemonade: chat_template_kwargs for Thinking)
	$body += $this->serverFields();
	$context = static::CONTEXT_CHECK ? $this->contextLength($cred, $model) : null;
	if ($context) {
	    $estimate = self::promptTokens($state['messages']);
	    if ($estimate + $body['max_tokens'] > $context)
		throw new \ErrorException("the prompt (about {$estimate} tokens) and Max tokens ({$body['max_tokens']}) do not fit {$model}'s context ({$context} tokens): shorten the prompt or lower Max tokens");
	}
	if ($tools) {
	    $body['tools'] = [];
	    foreach($tools as $t)
		$body['tools'][] = [ 'type' => 'function', 'function' => [ 'name' => $t['name'], 'description' => mb_substr($t['description'], 0, 1000), 'parameters' => $t['schema'] ] ];
	} elseif ($schema !== null && static::RESPONSE_FORMAT) {
	    $body['response_format'] = is_object($schema) ? [ 'type' => 'json_schema', 'json_schema' => [ 'name' => 'answer', 'schema' => $schema ] ] : [ 'type' => 'json_object' ];
	}

	$r = $this->postJson(rtrim((string)$cred->baseUrl, '/') . '/chat/completions', $cred->httpAuth()['headers'], $body);
	$choice = is_array($r['choices'][0] ?? null) ? $r['choices'][0] : null;
	if (!$choice || !is_array($choice['message'] ?? null))
	    throw new \ErrorException('the server answered without a message');
	$msg = $choice['message'];
	$stop = (string)($choice['finish_reason'] ?? '');

	//the assistant turn back into the conversation (its tool calls with it)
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
	$state['messages'][] = $turn;

	if ($stop === 'length' && !$calls)
	    throw new \ErrorException('the answer was cut off at Max tokens (' . $body['max_tokens'] . '): raise it');
	$text = trim(preg_replace('~<think>.*?</think>~s', '', (string)($msg['content'] ?? '')));
	return [ 'text' => $text, 'calls' => $calls, 'stop_reason' => $stop, 'model' => (string)($r['model'] ?? $model),
	    'usage' => [ (int)($r['usage']['prompt_tokens'] ?? 0), (int)($r['usage']['completion_tokens'] ?? 0) ], 'continue' => false,
	    //for the "not JSON" error (NodeAppAi::loop): the response_format sent (null: none), the model's context when known
	    'jsonFormat' => $body['response_format']['type'] ?? null, 'context' => $context ];
    }

    //the request fields of a server's own settings (none here): added to the body by callModel
    protected function serverFields() {
	return [];
    }

    //the model's context_length in the server's model list (GET <base URL>/models) => tokens, null when not listed or the list cannot be read (the call then goes unchecked)
    protected function contextLength($cred, $model) {
	if (!array_key_exists($model, $this->context)) {
	    $r = \util\Http::json('GET', rtrim((string)$cred->baseUrl, '/') . '/models', \util\Http::aiGuard($this->installation) + [ 'headers' => $cred->httpAuth()['headers'], 'timeout' => 10 ]);
	    $this->context[$model] = null;
	    foreach((array)(is_array($r['data']) ? ($r['data']['data'] ?? []) : []) as $m)
		if (is_array($m) && (string)($m['id'] ?? '') === $model && (int)($m['context_length'] ?? 0) > 0)
		    $this->context[$model] = (int)$m['context_length'];
	}
	return $this->context[$model];
    }

    //the messages' text in tokens (estimated: AgentConversation::tokensOf); images and files as data: URLs are not counted
    protected static function promptTokens(array $messages) {
	$text = '';
	foreach($messages as $m) {
	    foreach(is_array($m['content'] ?? null) ? $m['content'] : [ [ 'text' => (string)($m['content'] ?? '') ] ] as $part)
		$text .= (string)($part['text'] ?? '');
	    foreach((array)($m['tool_calls'] ?? []) as $tc)
		$text .= is_string($tc['function']['arguments'] ?? null) ? $tc['function']['arguments'] : '';
	}
	return \models\agent\AgentConversation::tokensOf($text);
    }

    //one `tool` message per call
    //the images of the results: in one user message after them
    protected function addToolResults(array &$state, array $results) {
	$images = [];
	foreach($results as $r) {
	    [ $id, $text, $isError ] = $r;
	    $state['messages'][] = [ 'role' => 'tool', 'tool_call_id' => $id, 'content' => ($isError ? 'ERROR: ' : '') . ($text === '' ? '(empty)' : $text)
		. (!empty($r[3]) ? ' [' . count($r[3]) . ' image(s): in the next message]' : '') ];
	    foreach((array)($r[3] ?? []) as $image)
		$images[] = $image;
	}
	if ($images) {
	    $content = [ [ 'type' => 'text', 'text' => 'The images returned by the tools:' ] ];
	    foreach($images as $image)
		$content[] = self::imagePart($image);
	    $state['messages'][] = [ 'role' => 'user', 'content' => $content ];
	}
    }
}
