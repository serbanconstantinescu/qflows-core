<?php

namespace sys;

class CSRF {

    public $csrf_key = '_csrf';

    //returns the session token or a new generated token
    public function getToken($regen = false) {
	$key = $this->getKey();
	$token = $_SESSION[$key] ?? null;
        if ($regen || !\util\Validator::rule('hex', $token, 'any', [ 'length' => 64 ]))
	    $token = bin2hex(random_bytes(32));

        $_SESSION[$key] = $token;

        return $token;
    }

    public function getKey() {
	return $this->csrf_key;
    }

    public function validate($token) {
	$expected = $_SESSION[$this->getKey()] ?? null;
	if (!\util\Validator::rule('hex', $expected, 'any', [ 'length' => 64 ]) || !is_string($token))
	    return false;
	return hash_equals($expected, $token);
    }

}