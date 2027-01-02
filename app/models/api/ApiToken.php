<?php

/*
    CLD: 2026-12-26T23:30:00+02:00: an access token of the project's REST API (controllers\ApiController, /api/v1), made in the project (menu: REST API): see models\AccessToken.
    `scopes` say what the token may do, on top of its user's permissions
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
	]);
	return $fields;
    }

    public function allows($scope) {
	return in_array($scope, (array)($this->scopes ?? []), true);
    }
}
