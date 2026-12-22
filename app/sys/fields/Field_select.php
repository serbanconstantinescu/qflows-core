<?php

namespace sys\fields;

class Field_select extends Field {
    public $icon = 'bi bi-menu-button-wide';
    public $name = 'Select';
    public $ops = [
	//the conditions' operators (util\Conditions): one vocabulary for every type, labels per type;
	'eval' => [ 'eq' => 'Is', 'ne' => 'Is not', 'in' => 'Is one of', 'contains' => 'Contains', 'empty' => 'Is empty', 'notEmpty' => 'Is not empty', ],
	'set' => [ 'set' => 'Set' ],
    ];

    //`multiple`: a list of choice values (strings; blanks and repeats dropped)
    public function cast($value) {
	if (empty($this->multiple)) {
	    $value = $this->__cast_string($value);
	    if (empty($value))
		return null;

	    //kept when there are no choices (e.g. depending on the user, outside a web request), as the multiple select
	    $choices = $this->choicesToArray();
	    if (!empty($choices) && !isset($choices[$value]) && !$this->takesExpression($value))
		return null;

	    return $value;
	}
	$values = array_map([ $this, '__cast_string' ], $this->__cast_json2array($value));
	$choices = $this->choicesToArray();
	return array_values(array_unique(array_filter($values, fn($v) => $v !== '' && (empty($choices) || array_key_exists($v, $choices)))));
    }

    //CLD: 2026-12-22T16:27:51+02:00: ui `expression` (a step's credential): $value is an expression, kept though it is not one of the choices (its syntax: models\wf\WfNode::expressionErrors)
    private function takesExpression($value) {
	return empty($this->multiple) && !empty($this->ui['expression']) && is_string($value) && str_contains($value, \sys\J\Template::OPEN);
    }

    //CLD: 2026-12-04T10:00:00Z: a spreadsheet cell: the choices' labels as text (multiple: separated by commas, as displayed); null when empty or without read access
    public function __export(&$options = []) {
	if (!$this->checkAccess(\V::app()->user->_id, 'read'))
	    return null;
	$value = $this->binding->data($this->key);
	if ($value instanceof \ArrayObject)
	    $value = $value->getArrayCopy();
	if ($value === null || $value === '' || $value === [])
	    return null;
	$choices = $this->choicesToArray();
	return implode(',', array_map(fn($v) => (string)($choices[(string)$v] ?? $v), (array)$value));
    }

    //CLD: 2026-12-04T10:00:00Z: multiple: one choice value (null: not one of the choices), as cast's list items
    public function castItem($value) {
	if (empty($this->multiple))
	    return $this->cast($value);
	return $this->cast([ $value ])[0] ?? null;
    }

    public function bindTo(&$object) {
	parent::bindTo($object);

	if (empty($object->validates[$this->key]))
	    $object->validates[$this->key] = [];
	$object->validates[$this->key][] = [
	    'choices',
	    'choices' => fn() => $this->takesExpression($object->{$this->key}) ? [] : $this->choicesToArray(),
	    'message' => 'Not one of the choices',
	    'skipEmpty' => true,
	    //`choicesOn` (e.g. 'create'): checked on these events only (a locked value whose choice may go away)
	    'on' => $this->choicesOn ?? null,
	];
    }

    //choices as [ value => label ]; with `choicesAreValues` (columns from the data table designer) the stored
    //choices are a plain list whose entries are both value and label (list storage keeps choice text out of MongoDB keys)
    public function choicesToArray() {
	$choices = $this->choices;
	if (is_callable($choices))
	    $choices = $choices();

	//convert string to array
	if (is_string($choices)) {
	    $_choices = [];
	    foreach(preg_split('/\r\n|\r|\n/', $choices) as $line) {
		$line = trim($line);
		if ($line !== '' && !in_array($line, $_choices, true))
		    $_choices[] = $line;
	    }
	    $choices = $_choices;
	    $choices = array_values(array_map('strval', $choices));
	    return array_combine($choices, $choices);
	}

	if (empty($choices) || !is_array($choices))
	    return [];

	//a plain list of values (e.g. [ 'GET', 'POST' ]) is value => value; its indexes were taken as the values
	if (array_is_list($choices) && count(array_filter($choices, 'is_scalar')) === count($choices)) {
	    $choices = array_values(array_unique(array_map('strval', $choices)));
	    return array_combine($choices, $choices);
	}

	return $choices;
    }

    //CLD: 2026-12-20T20:00:00+02:00: the choices as shown, their labels in the language in use (\V::t): not those of a field with translate false, nor those
    //whose value is an id (database objects: credentials, workflows, tables) nor a plain list's (its labels are its values: GET, json, ...)
    public function choiceLabels() {
	$choices = $this->choicesToArray();
	if ($this->{'translate'} === false)
	    return $choices;
	foreach($choices as $value => &$label)
	    if (is_string($label) && $label !== (string)$value && !preg_match('/^[0-9a-f]{24}$/', (string)$value))
		$label = \V::t($label);
	return $choices;
    }

    public function getSchema() {
	$schema = parent::getSchema();

	$schema['choices'] = [
	    'key' => 'choices',
	    'help' => false,
	    'label' => 'Choices',
	    'type' => 'textarea',
	    'required' => false,
	    'perm:read' => true,
	    'perm:update' => true,
	];
	return $schema;
    }

    public function __input(&$options = []) {
	$inputOptions = $options['input'] ?? [];
	if (!$this->checkAccess(\V::app()->user->_id, 'update')) {
	    $inputOptions['readonly'] = 'readonly';
	    $inputOptions['disabled'] = 'disabled';
	}

	$fieldId = ($options['id'] ?? "field-{$this->key}-" . uniqid());
	$inputOptions['id'] = $fieldId;
	$inputOptions['placeholder'] = \V::t('Search...');
	$inputOptions['multiple'] = !empty($this->multiple) ? 'multiple' : null;

	//choices
	$choices = $this->choiceLabels();

	\V::app()->cs->addPageScript("new app.SelectPlus('#{$fieldId}');");

	return \V::app()->form->field($this->key, [
	    'id' => $fieldId,
	    'type' => 'select',
	    'label' => $this->getLabel(),
	    'help' => $this->getHelp(),
	    'list' => $choices,
	    'value' => $this->binding ? $this->binding->data($this->key) : '',
	    'input' => $inputOptions,
	    'bare' => $options['bare'] ?? null,
	    'empty' => !$this->required,
	    'dir' => $options['dir'] ?? null,
	    'cols' => $options['cols'] ?? null,
	    'wrap_options' => $options['wrap_options'] ?? null,
	]);
    }

    public function __display(&$options = []) {
	if (!$this->checkAccess(\V::app()->user->_id, 'read'))
	    return '';

	$value = $this->binding->data($this->key);
	if (empty($value))
	    return '';

	$choices = $this->choiceLabels();

	//escaped (display() is HTML, as Field_text's)
	if (!$this->multiple)
	    return \V::app()->html->escape($choices[$value] ?? $value);

	if (!is_array($value))
	    $value = [ $value ];

	$output = [];
	foreach($value as $__value)
	    $output[] = \V::app()->html->escape($choices[(string)$__value] ?? $__value);

	return implode(',', $output);
    }
}