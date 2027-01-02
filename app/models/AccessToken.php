<?php

/*
    CLD: 2026-12-26T23:30:00+02:00: what the access tokens have in common (models\mcp\McpToken: the project's MCP server; models\api\ApiToken: its REST API).
    Made in the project; the token itself is shown once, only its SHA-256 hash is kept (token_hash) with its first characters (token_prefix) to recognise it.
    A call with the token acts as the user who made it (`user`), within that user's permissions, on this project's data only.
    It stops working after the day `expires_at` (none: it does not expire; the forms offer DEFAULT_VALID).
    last_used_at is written directly (om->updateMany: not an audit entry)
*/

namespace models;

abstract class AccessToken extends \sys\BaseModel {

    //of each kind: its object's name, the first characters of its tokens (then 40 hex characters), the help of its name field
    const OBJECT = '';
    const PREFIX = '';
    const NAME_HELP = false;

    //the last day a new token's form offers, from today
    const DEFAULT_VALID = '+1 year';

    //tokens of a project; a token by its hash (created by `v sys::indexes`)
    public static $indexes = [
	[ [ 'aid' => 1, 'project' => 1 ], [] ],
	[ [ 'token_hash' => 1 ], [ 'unique' => true ] ],
    ];

    public function getSchema() {
	$fields = [
	    [
		'key' => 'name',
		'type' => 'text',
		'label' => 'Name',
		'help' => static::NAME_HELP,
		'required' => true,
		'validate' => [
		    [ 'uniqueInProject', 'message' => 'This name already exists', 'collection' => static::_collection() ],
		],
	    ],
	    [
		'key' => 'expires_at',
		'type' => 'date',
		'label' => 'Expires',
		'help' => 'The last day it works; empty: it does not expire',
	    ],
	    [
		'key' => 'token_prefix',
		'type' => 'text',
		'label' => 'Token',
		'help' => false,
		'perm:update' => 'nobody',
		'showInForms' => false,
	    ],
	    //password type: masked in the audit log, never shown
	    [
		'key' => 'token_hash',
		'type' => 'password',
		'label' => 'Token hash',
		'help' => false,
		'perm:read' => 'nobody',
		'perm:update' => 'nobody',
		'showInForms' => false,
	    ],
	    //the user the calls act as (who made the token)
	    [
		'key' => 'user',
		'type' => 'object',
		'label' => 'Acts as',
		'object' => 'User',
		'help' => false,
		'perm:update' => 'nobody',
		'showInForms' => false,
	    ],
	    [
		'key' => 'last_used_at',
		'type' => 'datetime',
		'label' => 'Last used',
		'help' => false,
		'perm:update' => 'nobody',
		'showInForms' => false,
	    ],
	    [
		'key' => 'project',
		'type' => 'object',
		'label' => 'Project',
		'object' => 'Project',
		'help' => false,
		'required' => true,
		'perm:read' => 'nobody',
		'perm:update' => 'nobody',
		'showInForms' => false,
	    ],
	];
	return array_merge($fields, $this->getSystemSchema());
    }

    //a new token: sets token_hash / token_prefix, returns the token (to be shown once)
    public function generate() {
	$token = static::PREFIX . bin2hex(random_bytes(20));
	$this->token_hash = hash('sha256', $token);
	$this->token_prefix = substr($token, 0, strlen(static::PREFIX) + 6) . '…';
	return $token;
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

    //the token record of $token, or null (also an expired one: the caller checks isExpired())
    public static function findByToken($token) {
	$token = (string)$token;
	if (!str_starts_with($token, static::PREFIX) || !\util\Validator::rule('hex', substr($token, strlen(static::PREFIX)), 'any', [ 'length' => 40, 'lower' => true ]))
	    return null;
	return \V::app()->om->findOne(static::OBJECT, [ 'token_hash' => hash('sha256', $token) ]);
    }

    //CLD: 2026-12-26T23:30:00+02:00: the project's role decides, as models\Credential: global scope = the account's tokens, project scope = the tokens of the projects the user is a member of
    public function checkAccess($userId, $permName, $params = []) {
	if (strpos($permName, '::') === false)
	    $permName = $this->getObjectName() . '::' . $permName;

	return \V::app()->om->findById('Project', $this->project)?->checkAccess($userId, $permName) ?? false;
    }

    public function __toString() {
	return (string)$this->name;
    }
}
