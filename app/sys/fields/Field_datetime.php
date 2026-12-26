<?php

namespace sys\fields;

class Field_datetime extends Field {
    public $name = 'DateTime';
    public $icon = 'bi bi-calendar-event';
    public $ops = [
	//the conditions' operators (util\Conditions): one vocabulary for every type, labels per type;
	'eval' => [ 'lt' => 'Before', 'gt' => 'After', 'lte' => 'On or before', 'gte' => 'On or after', 'empty' => 'Is empty', 'notEmpty' => 'Is not empty', ],
	'set' => [ 'OpTimeSetCrt', 'OpTimeAdd', 'OpTimeSub', 'OpSet', 'OpUnset'],
    ];

    public function _init() {
	parent::_init();

	$this->_data['format'] = $this->_data['format'] ?? 'datetime';
    }

    //CLD: 2026-12-05T10:00:00+02:00: format date: the day as YYYY-MM-DD in the app timezone (Field_date stores its midnight; cast reads it back as the same day); else, and
    //with $dates, as Field's
    public function value($v, $dates = false) {
	if ($dates || $this->format != 'date' || !($v instanceof \MongoDB\BSON\UTCDateTime))
	    return parent::value($v, $dates);
	return \util\Format::date($v, 'Y-m-d');
    }

    public function cast($value) {
	if (is_null($value))
	    return $value;

	if ($value instanceof \MongoDB\BSON\UTCDateTime)
	    return $value;

	if ($value instanceof \DateTime)
	    return new \MongoDB\BSON\UTCDateTime($value->getTimestamp() * 1000);

	if (is_numeric($value) && $value > 0) {
	    //value in seconds ?
	    if ($value < 2147483647)
		$value = $value * 1000;
	    //value in milliseconds
	    return new \MongoDB\BSON\UTCDateTime($value);
	}

	if (is_string($value)) {
	    $__value = strtotime($value);
	    if ($__value)
		return new \MongoDB\BSON\UTCDateTime($__value * 1000);
	    return null;
	}

	return $value;
    }

    //add data:object field
    public function getSchema() {
	$schema = parent::getSchema();

	$schema[] = [
	    'key' => 'format',
	    'help' => false,
	    'label' => 'Format',
	    'type' => 'select',
	    'default' => 'datetime',
	    'required' => true,
	    'perm:read' => 'everybody',
	    'perm:update' => 'everybody',
	    'choices' => [
		'datetime' => 'Datetime',
		'date' => 'Date',
	    ]
	];
	return $schema;
    }


    public function __display(&$options = []) {
	if (!$this->checkAccess(\V::app()->user->_id, 'read'))
	    return '';

	//util\Format::date / datetime: the account's format (Account `date_format` / `datetime_format`)
	$format = $options['format'] ?? null;
	if (empty($value = $this->binding->data($this->key)))
	    return '';
	return $this->format == 'date' ? \util\Format::date($value, $format ?: null) : \util\Format::datetime($value, $format ?: null);
    }

    public function __input(&$options = []) {
	$inputOptions = $options['input'] ?? [];
	if (!$this->checkAccess(\V::app()->user->_id, 'update')) {
	    $inputOptions['readonly'] = 'readonly';
	    $inputOptions['disabled'] = 'disabled';
	}

	$fieldId = ($options['id'] ?? "field-{$this->key}-" . uniqid());
	$inputOptions['id'] = $fieldId;

	//the date picker shows the account's format
	$pickerFormat = json_encode($this->format == 'date' ? \V::app()->config('rt.account')->date_format : \V::app()->config('rt.account')->datetime_format);
	//CLD: 2026-12-26T23:30:00+02:00: the picker given the stored value: without it the form showed the date and posted an empty one, clearing it when saved
	$value = $this->binding ? $this->cast($this->binding->data($this->key)) : null;
	$iso = json_encode($value instanceof \MongoDB\BSON\UTCDateTime ? \util\Format::toDateTime($value)->format($this->format == 'date' ? 'Y-m-d' : 'Y-m-d\TH:i') : '');
	\V::app()->cs->addPageScript("new app.DatePicker('#{$fieldId}', { mode: '{$this->format}', format: {$pickerFormat} }).setValue({$iso});");

	return \V::app()->form->field($this->key, [
	    'id' => $fieldId,
	    'type' => 'text',
	    'label' => $this->getLabel(),
	    'help' => $this->getHelp(),
	    'input' => $inputOptions,
	    //'value' => $this->binding ? $this->binding->data($this->key) : '',
	    'bare' => $options['bare'] ?? false,
	    'dir' => $options['dir'] ?? null,
	    'cols' => $options['cols'] ?? null,
	    'wrap_options' => $options['wrap_options'] ?? null,
	]);
    }


}