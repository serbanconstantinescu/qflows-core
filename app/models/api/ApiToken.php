<?php

/*
    CLD: 2026-12-26T23:30:00+02:00: an access token of the project's REST API (controllers\ApiController, /api/v1), made in the project (menu: REST API): see models\AccessToken.
    `scopes` say what the token may do, on top of its user's permissions; it stops working after the day `expires_at` (none: it does not expire)
*/

namespace models\api;

class ApiToken extends \models\AccessToken {
    protected static $collection = 'api_tokens';

    const OBJECT = 'ApiToken';
    const PREFIX = 'qfa_';
    const NAME_HELP = 'What uses it, e.g. Website';

    const READ = 'read';
    const RUN = 'run';
    const DATA = 'data';
    const SCOPES = [ self::READ => 'Read', self::RUN => 'Run workflows', self::DATA => 'Change data' ];

    public function getSchema() {
	$fields = parent::getSchema();
	//after the name
	array_splice($fields, 1, 0, [
	    [
		'key' => 'scopes',
		'type' => 'select',
		'multiple' => true,
		'label' => 'Access',
		'help' => 'Read: workflows, runs, tables, files. Run: start, continue, stop. Change data: rows and files',
		'required' => true,
		'choices' => self::SCOPES,
		'default' => [ self::READ ],
	    ],
	    [
		'key' => 'expires_at',
		'type' => 'date',
		'label' => 'Expires',
		'help' => 'The last day it works; empty: it does not expire',
	    ],
	]);
	return $fields;
    }

    //a new token's last day is not over
    public function validates($options = []) {
	$valid = parent::validates($options);
	if (!$this->exists() && $this->isExpired()) {
	    $this->errors('expires_at', \V::t('This day has passed'));
	    $valid = false;
	}
	return $valid;
    }

    //whether day $day (a Date field's value: its midnight) is over
    private static function isPast($day) {
	return $day->toDateTime()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify('+1 day')->getTimestamp() <= time();
    }

    public function isExpired() {
	return $this->expires_at instanceof \MongoDB\BSON\UTCDateTime && self::isPast($this->expires_at);
    }

    public function allows($scope) {
	return in_array($scope, (array)($this->scopes ?? []), true);
    }
}
