<?php

namespace sys\fields;

class Field_date extends Field_datetime {
    public $name = 'Date';
    public $icon = 'bi bi-calendar';

    public function _init() {
	parent::_init();

	//always a date: display with the account's date format, date picker without time
	$this->_data['format'] = 'date';
    }

    //stored as the start of the day (midnight in the app timezone), whatever time the input carried
    public function cast($value) {
	$value = parent::cast($value);
	if (!($value instanceof \MongoDB\BSON\UTCDateTime))
	    return $value;

	$day = $value->toDateTime()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->setTime(0, 0);
	return new \MongoDB\BSON\UTCDateTime($day->getTimestamp() * 1000);
    }

    //CLD: 2026-12-04T10:00:00Z: the day as YYYY-MM-DD in the app timezone (stored as its midnight; cast reads it back as the same day); $dates: a date, as Field's
    public function value($v, $dates = false) {
	if ($dates || !($v instanceof \MongoDB\BSON\UTCDateTime))
	    return parent::value($v, $dates);
	return $v->toDateTime()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
    }
}
