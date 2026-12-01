<?php

/*
    CLD: 2026-12-01T12:00:00Z: the tokens of the triggers reached by one: Webhook (/hook/<token>), Form (/form/<token>), Chat (/agent/<token>; its embed token: /chat/<embed token>),
    Email inbound (<account mail_prefix>-<token>@MAIL_INBOUND_DOMAIN, read by Haraka), the vendor triggers (/trigger/<endpoint>/<token>). A published one is found by its
    workflow's live_trigger (models\Workflow: its token and data, set when the published version changes; a token is of one published trigger: a unique index).
    A trigger class takes part with tokenData($node): the data live_trigger keeps (e.g. a form's access); its token format: const TOKEN_FORMAT (a key of FORMATS, default `hex`)
    checkToken($node, $format): its checks when the workflow is saved
*/

namespace models;

class TriggerToken {

    //a token of the published trigger of a workflow other than $wfId (null: of any), in any account
    public static function tokenTakenElsewhere($token, $wfId) {
	return \V::app()->om->acrossAccounts(fn() => \V::app()->om->count('Workflow', [ 'live_trigger.token' => $token, '_id' => [ '$ne' => $wfId ] ])) > 0;
    }

    //the token formats: `hex` 32 hex digits (Webhook, Form: in their URLs), `code` 8 lower-case letters / digits (Email: the part of the address after the account prefix)
    const FORMATS = [
	'hex' => '/^[a-f0-9]{32}$/',
	'code' => '/^[a-z0-9]{8}$/'
    ];

    public static function isToken($token, $format = 'hex', $prefix = '') {
	if (!is_string($token) || !isset(self::FORMATS[$format]) || !str_starts_with($token, (string)$prefix))
	    return false;
	return preg_match(self::FORMATS[$format], substr($token, strlen((string)$prefix))) === 1;
    }

    public static function newToken($format = 'hex', $prefix = '') {
	do {
	    $token = (string)$prefix . ($format === 'code'
		? substr(str_pad(base_convert(bin2hex(random_bytes(6)), 16, 36), 8, '0', STR_PAD_LEFT), -8)
		: bin2hex(random_bytes(16)));
	} while (self::tokenTakenElsewhere($token, null));
	return $token;
    }

    public static function checkToken($node, $format) {
	$token = $node->cfg('token');
	if (!self::isToken($token, $format)) {
	    $node->errors('config', "missing or invalid token (remove the step and add it again)");
	    return false;
	}

	$valid = true;
	$wf = $node->workflow;
	if (self::tokenTakenElsewhere($token, $wf->_id ?? null)) {
	    $node->errors('config', "used by another workflow");
	    $valid = false;
	}

	$fqname = $node::$type . '::' . $node::$name;
	$same = 0;
	foreach((is_array($wf->nodes ?? null) ? $wf->nodes : []) as $n) {
	    if (($n['fqname'] ?? '') === $fqname && ($n['config']['token'] ?? null) === $token)
		$same++;
	}
	if ($same > 1) {
	    $node->errors('config', "shared with another step");
	    $valid = false;
	}
	return $valid;
    }
}
