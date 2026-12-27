<?php

/*
    Format - CLD: 2026-12-27T14:00:00+02:00: converts a text, a number or a date without writing an expression for it (util\Reformat: the operations and their rules); of a
    list, every item. No credential, nothing outside the run is read or changed.
    The variable (default `formatted`) gets the converted value itself; null when it cannot be converted and On error continues.
*/

namespace models\node;

use \util\Reformat;

class NodeAppFormat extends \models\wf\WfNode {
    public static $type = 'app';
    public static $name = 'format';
    public static $label = 'Format';
    public static $icon = 'bi-magic';
    //the step picker: a basic step, in Data
    public static $audience = 'basic';
    public static $inputs = 1;
    public static $outputs = 1;
    public static $outPorts = [ 'field' => 'onError', 'values' => [ 'output' => [ 'success', 'error' ] ] ];

    const DATES = [ 'date_format', 'date_add', 'date_diff' ];
    //what the result is, for the designer's suggestions (text otherwise)
    const TYPES = [ 'number_parse' => 'number', 'number_round' => 'number', 'date_diff' => 'number', 'text_default' => 'any' ];

    //a setting of the operations $ops
    private static function field($key, $label, array $ops, array $more = []) {
	$ui = ($more['ui'] ?? []) + [ 'showIf' => static::operationIn($ops) ];
	return [ 'key' => $key, 'label' => $label, 'ui' => $ui ] + $more + [ 'type' => 'text', 'default' => '' ];
    }

    //a choice of the operations $ops
    private static function choice($key, $label, array $ops, array $choices, $default, array $more = []) {
	return self::field($key, $label, $ops, [ 'type' => 'select', 'choices' => $choices, 'default' => $default, 'requiredIf' => [ 'if' => 'operation', 'in' => $ops ] ] + $more);
    }

    public static function configSchema() {
	return [
	    [
		'key' => 'operation',
		'type' => 'select',
		'label' => 'Operation',
		'required' => true,
		'default' => 'text_case',
		'choices' => Reformat::OPERATIONS,
		'ui' => [ 'width' => 6 ],
	    ],
	    [
		'key' => 'value',
		'type' => 'textarea',
		'label' => 'Value',
		'default' => '',
		'help' => 'Of a list, every item is converted',
		'ui' => [ 'rows' => 2, 'expression' => true, 'newRow' => true, 'placeholder' => '{{ form.name }}' ],
	    ],

	    //texts
	    self::choice('case', 'Case', [ 'text_case' ], Reformat::CASES, 'upper', [ 'ui' => [ 'width' => 6 ] ]),
	    self::field('find', 'Find', [ 'text_replace' ], [ 'requiredIf' => [ 'if' => 'operation', 'in' => [ 'text_replace' ] ], 'help' => '\s: a space, \n: a new line, \t: a tab', 'ui' => [ 'width' => 6, 'expression' => true ] ]),
	    self::field('replaceWith', 'Replace with', [ 'text_replace' ], [ 'help' => 'Empty: it is removed; \s: a space', 'ui' => [ 'width' => 6, 'expression' => true ] ]),
	    self::field('matchCase', 'Match upper and lower case', [ 'text_replace' ], [ 'type' => 'switch', 'default' => false, 'ui' => [ 'width' => 6 ] ]),
	    self::field('separator', 'Separator', [ 'text_split' ], [ 'default' => ',', 'help' => 'Empty: spaces and new lines; \n: a new line, \t: a tab', 'ui' => [ 'width' => 4 ] ]),
	    self::choice('piece', 'Give', [ 'text_split' ], Reformat::PIECES, 'all', [ 'ui' => [ 'width' => 4 ] ]),
	    self::field('pieceNumber', 'Piece number', [ 'text_split' ], [ 'type' => 'number', 'default' => 1, 'help' => 'From 1',
		'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => 100000, 'skipEmpty' => true, 'message' => 'from 1 to 100000' ] ],
		'ui' => [ 'width' => 4, 'step' => 1, 'showIf' => "data.operation === 'text_split' && data.piece === 'number'" ] ]),
	    self::choice('kind', 'Look for', [ 'text_extract' ], Reformat::KINDS, 'email', [ 'ui' => [ 'width' => 6 ] ]),
	    self::choice('found', 'Give', [ 'text_extract' ], Reformat::FOUND, 'first', [ 'ui' => [ 'width' => 6 ] ]),
	    self::field('length', 'At most (characters)', [ 'text_shorten' ], [ 'type' => 'number', 'default' => 100, 'requiredIf' => [ 'if' => 'operation', 'in' => [ 'text_shorten' ] ],
		'validate' => [ [ 'inRange', 'lower' => 1, 'upper' => 1000000, 'skipEmpty' => true, 'message' => 'from 1 to 1000000' ] ], 'ui' => [ 'width' => 6, 'step' => 1 ] ]),
	    self::field('ellipsis', 'End a shortened text with …', [ 'text_shorten' ], [ 'type' => 'switch', 'default' => true, 'ui' => [ 'width' => 6 ] ]),
	    self::field('fallback', 'When empty, use', [ 'text_default' ], [ 'ui' => [ 'expression' => true ] ]),

	    //numbers
	    self::choice('decimalSign', 'The number is written with a decimal', [ 'number_parse' ], Reformat::DECIMAL_SIGNS, 'dot', [ 'help' => 'The first number of the text is read; a currency around it is left out', 'ui' => [ 'width' => 6 ] ]),
	    self::choice('rounding', 'Round', [ 'number_round' ], Reformat::ROUNDINGS, 'nearest', [ 'ui' => [ 'width' => 6 ] ]),
	    self::choice('numberStyle', 'Written as', [ 'number_format' ], Reformat::NUMBER_STYLE_LABELS, 'comma_dot', [ 'ui' => [ 'width' => 6 ] ]),
	    self::field('decimals', 'Decimals', [ 'number_format', 'number_round' ], [ 'type' => 'number', 'default' => 2, 'requiredIf' => [ 'if' => 'operation', 'in' => [ 'number_format', 'number_round' ] ],
		'validate' => [ [ 'inRange', 'lower' => 0, 'upper' => Reformat::MAX_DECIMALS, 'skipEmpty' => true, 'message' => 'from 0 to ' . Reformat::MAX_DECIMALS ] ], 'ui' => [ 'width' => 6, 'step' => 1 ] ]),
	    self::field('before', 'Text before', [ 'number_format' ], [ 'help' => 'e.g. €', 'ui' => [ 'width' => 6, 'expression' => true ] ]),
	    self::field('after', 'Text after', [ 'number_format' ], [ 'help' => 'e.g. EUR or %', 'ui' => [ 'width' => 6, 'expression' => true ] ]),

	    //dates
	    self::field('until', 'Until', [ 'date_diff' ], [ 'requiredIf' => [ 'if' => 'operation', 'in' => [ 'date_diff' ] ], 'help' => 'The later date; now: the time of the run', 'ui' => [ 'width' => 6, 'expression' => true, 'placeholder' => 'now' ] ]),
	    self::field('amount', 'Amount', [ 'date_add' ], [ 'requiredIf' => [ 'if' => 'operation', 'in' => [ 'date_add' ] ], 'help' => 'A whole number; with - to subtract', 'ui' => [ 'width' => 6, 'expression' => true, 'placeholder' => '{{ days }}' ] ]),
	    self::choice('unit', 'Unit', [ 'date_add', 'date_diff' ], Reformat::ADD_UNITS, 'days', [ 'ui' => [ 'width' => 6 ] ]),
	    self::choice('dateFormat', 'New format', [ 'date_format' ], Reformat::DATE_FORMATS, 'YYYY-MM-DD', [ 'ui' => [ 'width' => 6 ] ]),
	    self::choice('language', 'Language of the names', [ 'date_format' ], Reformat::LANGUAGES, 'en', [ 'ui' => [ 'width' => 6 ] ]),
	    self::field('customFormat', 'Custom format', [ 'date_format' ], [ 'help' => 'YYYY, MMMM, MM, DD, D, dddd, HH, mm, ss; words in [ ]',
		'ui' => [ 'placeholder' => 'dddd, D MMMM YYYY [at] HH:mm', 'showIf' => "data.operation === 'date_format' && data.dateFormat === 'custom'" ] ]),
	    self::choice('dateOrder', 'The date is written', self::DATES, Reformat::DATE_ORDERS, 'auto', [ 'help' => 'Choose for dates such as 03/04/2026', 'ui' => [ 'width' => 6 ] ]),
	    self::field('timezone', 'Time zone', self::DATES, [ 'help' => 'Empty: the installation\'s', 'ui' => [ 'width' => 6, 'placeholder' => 'Europe/Bucharest' ] ]),

	    [
		'key' => 'variable',
		'type' => 'text',
		'label' => 'Variable',
		'required' => true,
		'default' => 'formatted',
		'validate' => [ [ 'identifier', 'skipEmpty' => true, 'message' => 'Use letters, digits or underscore, not starting with a digit' ] ],
		'ui' => [ 'variableName' => 'write', 'width' => 6, 'newRow' => true ],
	    ],
	    [
		'key' => 'onError',
		'type' => 'select',
		'label' => 'On error',
		'required' => true,
		'default' => 'fail',
		'choices' => NodeAppHttp::ON_ERROR,
		'help' => 'A value that is not a number or a date',
		'ui' => [ 'width' => 6 ],
	    ],
	];
    }

    public static function outputVariables($config) {
	$config = is_array($config) ? $config : [];
	$name = (string)($config['variable'] ?? 'formatted');
	$op = (string)($config['operation'] ?? 'text_case');
	$all = $op === 'text_split' && ($config['piece'] ?? 'all') === 'all' || $op === 'text_extract' && ($config['found'] ?? 'first') === 'all';
	return \util\Validator::isIdentifier($name) ? [ $name => [ 'info' => 'the converted value (of a list, a list)' ]
	    + ($all ? [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ] : [ 'type' => self::TYPES[$op] ?? 'string' ]) ] : [];
    }

    public function validates($options = []) {
	$valid = parent::validates($options);
	$op = (string)$this->cfg('operation', 'text_case');
	$zone = trim((string)$this->cfg('timezone', ''));
	if (in_array($op, self::DATES, true) && $zone !== '' && !in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true))
	    $valid = $this->configError("Format: `{$zone}` is not a time zone, such as Europe/Bucharest");
	if ($op === 'date_format' && $this->cfg('dateFormat', '') === 'custom' && $this->cfgEmpty('customFormat'))
	    $valid = $this->configError('Format: write the custom format');
	return $valid;
    }

    public function execute($edgeId = null) {
	$name = (string)$this->cfg('variable', 'formatted');
	$op = (string)$this->cfg('operation', 'text_case');
	$options = is_array($this->config) ? $this->config : [];
	foreach([ 'find', 'replaceWith', 'fallback', 'before', 'after', 'until', 'amount' ] as $key)
	    $options[$key] = $this->expr($key, '');
	try {
	    $result = Reformat::run($op, $this->expr('value', ''), $options);
	} catch (\RuntimeException $e) {
	    if (\util\Validator::isIdentifier($name))
		$this->exec->setVariable($name, null);
	    $this->exec->log($this->wfid, "format {$op}: " . $e->getMessage());
	    if ($this->cfg('onError', 'fail') === 'output')
		return [ 1 ];
	    throw new \ErrorException('Format: ' . $e->getMessage());
	}
	if (\util\Validator::isIdentifier($name))
	    $this->exec->setVariable($name, $result);
	$this->exec->log($this->wfid, "format {$op}: {$name} = " . mb_substr(\util\Expression::toText($result), 0, 200));
	return [ 0 ];
    }
}
