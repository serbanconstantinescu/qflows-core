<?php

/*
    CLD: 2026-12-26T12:00:00+02:00: a step for the check suites only (registered by suiteRuns, in no installation's palette): fails as many times as $fails says for its id, and lists each
    time it really ran in $ran
*/

namespace commands\tests;

class FlakyStep extends \models\wf\WfNode {
    public static $type = 'app';
    public static $name = 'check-flaky';
    public static $label = 'Check: flaky';
    public static $inputs = 1;
    public static $outputs = 1;
    public static $outPorts = [ 'field' => 'onError', 'values' => [ 'output' => [ 'success', 'error' ] ] ];

    //step id => the times it still fails; the ids of the steps run, in order
    public static $fails = [];
    public static $ran = [];

    public static function configSchema() {
	return [ [ 'key' => 'onError', 'type' => 'select', 'label' => 'On error', 'default' => 'fail', 'choices' => self::ON_ERROR ],
	    [ 'key' => 'variable', 'type' => 'text', 'label' => 'Variable', 'default' => '', 'ui' => [ 'variableName' => 'write' ] ] ];
    }

    public static function outputVariables($config) {
	$name = (string)($config['variable'] ?? '');
	return $name !== '' ? [ $name => [ 'type' => 'string' ] ] : [];
    }

    public function execute($edgeId = null) {
	self::$ran[] = (string)$this->wfid;
	if ((self::$fails[$this->wfid] ?? 0) > 0) {
	    self::$fails[$this->wfid]--;
	    if ($this->cfg('onError') === 'output')
		return [ 1 ];
	    throw new \ErrorException('flaky ' . $this->wfid);
	}
	if (!$this->cfgEmpty('variable'))
	    $this->exec->setVariable($this->cfg('variable'), 'real ' . $this->wfid);
	return [ 0 ];
    }
}
