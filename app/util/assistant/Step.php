<?php

/*
    what util\agent\Tools takes for an AI step, for the Assistant's integrations (util\assistant\Tools): the settings (cfg: <family>Credential, <family>Tools, <family>ApprovalMode: none,
    the Assistant asks itself), the execution the steps run in and its workflow (kept in memory, never saved), the step's id and title in their log lines
*/

namespace util\assistant;

class Step {
    public $wfid = 'assistant';
    public $title = 'Assistant';

    public function __construct(public $exec, public $workflow, private array $config) {}

    public function cfg($key, $default = null) {
	return array_key_exists($key, $this->config) ? $this->config[$key] : $default;
    }
}
