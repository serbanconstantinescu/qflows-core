<?php

/*
    Lemonade AI - an AI step (NodeAppAi: prompt, tools, agent loop) on a Lemonade server (local models), through its OpenAI-compatible API: the
    OpenAI step's requests (NodeAppOpenAI: POST <base URL>/chat/completions, tools as functions, images as image_url parts, JSON by a system prompt instruction and response_format when no tools are offered, <think> reasoning
    left out of the answer; Thinking: chat_template_kwargs), with a Lemonade server credential (models\credential\CredentialLemonade, provides `lemonade`). The model is one the server has (Test on the
    credential lists them, e.g. Qwen3-8B-GGUF)
*/

namespace models\node;

class NodeAppLemonade extends NodeAppOpenAI {
    //the step picker: an advanced step (a self-hosted server)
    public static $audience = 'advanced';
    public static $name = 'lemonade';
    public static $label = 'Lemonade AI';
    public static $icon = 'bi-cup-straw';

    const CAPABILITY = 'lemonade';
    const PROVIDER = \data\AiProviders::DATA[self::CAPABILITY]['name'];
    //a local server: a long prompt on a local model can take minutes
    const DEFAULT_TIMEOUT = 900;
    const MAX_TIMEOUT = 900;
    //CLD: 2026-11-27T10:00:00Z: JSON answers constrained by the server (llama.cpp grammar), not only asked for in the prompt: local models drift out of JSON
    const RESPONSE_FORMAT = true;
    //CLD: 2026-11-29T10:00:00Z: a prompt past the model's context fails before the call (NodeAppOpenAI::CONTEXT_CHECK)
    const CONTEXT_CHECK = true;

    //CLD: 2026-11-29T11:00:00Z: Thinking: the model's default, on, off (chat_template_kwargs.enable_thinking, read by the model's chat template: Gemma 4, Qwen3); off for JSON answers on long
    //prompts: llama.cpp holds the JSON constraint until the thinking ends, and a model drifting while it thinks answers unconstrained
    const THINK = [ '' => 'The model\'s default', 'on' => 'On', 'off' => 'Off' ];

    protected static function providerSchema() {
	$fields = parent::providerSchema();
	$fields[] = [
	    //under "Advanced…" (the designer's closed section of the technical settings); 4 wide, next to Temperature
	    'key' => 'think',
	    'type' => 'select',
	    'label' => 'Thinking',
	    'default' => '',
	    'choices' => self::THINK,
	    'help' => 'Gemma 4, Qwen3; off for long JSON answers',
	    'ui' => [ 'advanced' => true, 'width' => 4 ],
	];
	return $fields;
    }

    protected function serverFields() {
	$think = (string)$this->cfg('think', '');
	return $think !== '' ? [ 'chat_template_kwargs' => [ 'enable_thinking' => $think === 'on' ] ] : [];
    }

    //the Model field (a select of the credential's recorded models) is NodeAppAi's configSchema()
}
