<?php

/*
    CLD: 2026-12-22T16:27:51+02:00: List credentials - the credentials of one type the workflow can use: the project's own and those shared with it, by name, optionally only
    the names matching a pattern (FGT-*, *-branch). For doing the same on many servers or devices: a Loop over {{ credentials.items }}, whose steps take {{ item.id }} as their
    credential (WfNode::usableCredential).
    The variable: { items: [ { id, name, type, shared } ], count }. Never a secret, nor an address or a user name: the names and ids only. Project variables are not listed
    ({{ vars.<name> }})
*/

namespace models\node;

class NodeAppCredentials extends \models\wf\WfNode {
    public static $type = 'app';
    public static $name = 'credentials';
    public static $label = 'List credentials';
    public static $icon = 'bi-key';
    //the step picker: in Flow, next to Loop
    public static $category = 'flow';
    public static $inputs = 1;
    public static $outputs = 1;

    //the types: [ object name => label ], by label
    private static function types() {
	$types = array_map(fn($class) => $class::$label, \V::app()->om->getVariants('Credential'));
	unset($types['CredentialVariable']);
	asort($types);
	return $types;
    }

    public static function configSchema() {
	return [
	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Result variable',
		'required' => true,
		'default' => 'credentials',
		'help' => '{ items: [ { id, name, type, shared } ], count }',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'variableName' => 'write' ],
	    ],
	    [
		'key' => 'credentialType',
		'type' => 'select',
		'label' => 'Credential type',
		'required' => true,
		'choices' => self::types(),
		'help' => 'The project\'s credentials of this type, and those shared with it',
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'names',
		'type' => 'text',
		'label' => 'Only the names',
		'default' => '',
		'help' => 'Patterns separated by commas, e.g. FGT-*, *-branch; empty: all',
		'ui' => [ 'width' => 6, 'expression' => 'text', 'placeholder' => 'FGT-*' ],
	    ],
	];
    }

    public static function outputVariables($config) {
	$name = is_array($config) ? (string)($config['variable'] ?? 'credentials') : 'credentials';
	return \util\Validator::isIdentifier($name) ? [ $name => [ 'type' => 'object', 'info' => 'the credentials found: { items, count }', 'fields' => [
	    'items' => [ 'type' => 'array', 'info' => 'by name', 'items' => [ 'type' => 'object', 'fields' => [
		'id' => [ 'type' => 'string', 'info' => 'for the Credential of a step: {{ item.id }}' ],
		'name' => [ 'type' => 'string' ],
		'type' => [ 'type' => 'string', 'info' => 'e.g. FortiGate' ],
		'shared' => [ 'type' => 'boolean', 'info' => 'of another project, shared with this one' ],
	    ] ] ],
	    'count' => [ 'type' => 'number' ],
	] ] ] : [];
    }

    public function execute($edgeId = null) {
	$types = self::types();
	$type = (string)$this->cfg('credentialType', '');
	if (!isset($types[$type]))
	    throw new \ErrorException("List credentials: unknown credential type `{$type}`");
	$names = trim(\util\Expression::toText($this->expr('names', '')));

	$items = [];
	foreach(\V::app()->om->find('Credential', [ 'aid' => $this->exec->aid, '__variant' => $type ] + \models\Credential::visibleInQuery($this->exec->project),
		[ 'arrays' => true, 'projection' => [ 'name' => 1, 'project' => 1 ] ]) as $c) {
	    if (self::globMatches((string)$c['name'], $names))
		$items[] = [ 'id' => (string)$c['_id'], 'name' => (string)$c['name'], 'type' => $types[$type], 'shared' => (string)$c['project'] !== (string)$this->exec->project ];
	}
	usort($items, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));

	$this->exec->setVariable((string)$this->cfg('variable', 'credentials'), [ 'items' => $items, 'count' => count($items) ]);
	$this->exec->log($this->wfid, "List credentials: {$types[$type]}" . ($names !== '' ? " ({$names})" : '') . ': ' . \util\Format::plural(count($items), 'credential'));
	return [ 0 ];
    }
}
