<?php

namespace sys;

class Session extends BaseObject implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface {

    public $noSessionPaths = [];

    //requests to the path $prefix or below it get no session (no record, no cookie); call before the session opens (on:init)
    //CLD: 2026-12-05T23:20:00+02:00: by path segments: '/mcp' is /mcp and /mcp/..., not /mcpservers/... (the MCP servers page had no session: always sent to sign in)
    public function noSessionFor($prefix) {
	if (!in_array($prefix, $this->noSessionPaths, true))
	    $this->noSessionPaths[] = $prefix;
    }

    const KEY_PERSISTENT = '__persistent';
    const KEY_COOKIE_TS = '__cookie_ts';
    //when the user signed in and when the session was last used (the account's session limits, sys\Boot::after_user_login)
    const KEY_LOGIN_TS = '__login_ts';
    const KEY_ACTIVE_TS = '__active_ts';

    //CLD: 2026-11-23T23:30:00+02:00: one session for qflows.eu and app.qflows.eu (sign in once): on a host of this domain the session cookie is the domain's (.qflows.eu),
    //elsewhere the host's own. MARKER: a cookie scripts can read, the signed-in user's first name, for the site's cached pages ("Sign in" or the user menu); the session
    //itself stays httponly
    const SHARED_DOMAIN = 'qflows.eu';
    const MARKER = 'qf_name';

    //the session cookie's domain: '.qflows.eu' on a host of SHARED_DOMAIN, '' (the host's) elsewhere
    public static function cookieDomain() {
	if (\V::app()->config('app.mode') != 'web')
	    return '';
	$host = strtolower(preg_replace('~:\d+$~', '', (string)\V::app()->request->httpHost));
	return $host === self::SHARED_DOMAIN || str_ends_with($host, '.' . self::SHARED_DOMAIN) ? '.' . self::SHARED_DOMAIN : '';
    }

    //how long a persistent ("remember me") session lasts unused (s)
    public function lifetime() {
	return (int)$this->_config['lifetime'];
    }

    //sets the marker cookie (MARKER) to $name, until $expires (0: the browser's session), or removes it ($name null); only on SHARED_DOMAIN's hosts
    public static function marker($name, $expires = 0) {
	if (self::cookieDomain() === '' || headers_sent())
	    return;
	$cookie = new \sys\http\Cookie([ 'name' => self::MARKER, 'value' => $name === null ? '' : rawurlencode((string)$name),
	    'expire' => $name === null ? time() - 3600 : (int)$expires, 'path' => '/', 'domain' => self::cookieDomain(), 'secure' => true, 'httpOnly' => false ]);
	if ($name === null)
	    \V::app()->response->removeCookie($cookie);
	else
	    \V::app()->response->addCookie($cookie);
    }

    public function __construct($config = []) {
	//`lifetime` = idle time for persistent ("remember me") sessions,
	//`transient_lifetime` = idle time for the others;
	$defaults  = [
	    'lifetime' => 60*60*24*30,
	    'transient_lifetime' => 60*60*24,
	    'cookie_refresh' => 60*60*24, //how often the expiry of a persistent cookie is pushed forward
	    'name' => 'NFNSID',
	];
	$config += $defaults;
	parent::__construct($config);

	if (session_status() == PHP_SESSION_NONE) {
    	    session_set_save_handler($this, true);
	    ini_set('session.serialize_handler', 'php_serialize');
	    ini_set('session.use_strict_mode', true);
    	    \V::app()->hooks->addHook('on:init', [ $this, 'open_session' ]);
    	    \V::app()->hooks->addHook('on:end', [ $this, 'close_session' ]);
    	}
    }

    //session specific stuff
    public function open_session(?string $path = null, ?string $name = null): bool {
	if (\V::app()->config('app.mode') == 'web') {
	    $path = (string)(\V::app()->request->uri['path'] ?? '');
	    foreach($this->noSessionPaths as $prefix) {
		$base = rtrim($prefix, '/');
		if ($path === $base || str_starts_with($path, $base . '/'))
		    return true;
	    }
	}

	$sess_config = [
	    'gc_maxlifetime' => $this->_config['lifetime'],
	    'name' => $this->_config['name'],
	];

	//set cookie domain
	if (\V::app()->config('app.mode') == 'web') {
	    $sess_config['cookie_secure'] = 1;
	    $sess_config['use_only_cookies'] = 1;
	    $sess_config['cookie_lifetime'] = 0;
	    $sess_config['cookie_httponly'] = 1;
	    $sess_config['cookie_samesite'] = 'Lax';
	    $sess_config['cookie_domain'] = self::cookieDomain();
	}

        $res = session_start($sess_config);

	if ($res && \V::app()->config('app.mode') == 'web' && !empty($_SESSION[self::KEY_PERSISTENT])) {
	    $cookie_ts = $_SESSION[self::KEY_COOKIE_TS] ?? 0;
	    if (time() - $cookie_ts > $this->_config['cookie_refresh'])
		$this->sendCookie();
	}

	return $res;
    }

    public function close_session() {
        session_write_close();
    }

    //make the current session survive browser restarts (or not); call after session_regenerate_id()
    public function setPersistent($persistent) {
	if ($persistent) {
	    $_SESSION[self::KEY_PERSISTENT] = true;
	    $this->sendCookie();
	} else {
	    unset($_SESSION[self::KEY_PERSISTENT], $_SESSION[self::KEY_COOKIE_TS]);
	}
    }

    //the session starts now (sign-in); a session without it (signed in before the limits existed) is signed out
    public function markLogin() {
	$_SESSION[self::KEY_LOGIN_TS] = time();
	$_SESSION[self::KEY_ACTIVE_TS] = time();
    }

    //(re)send the session cookie with an expiry date; same attributes as in open_session
    protected function sendCookie() {
	if (\V::app()->config('app.mode') != 'web' || headers_sent())
	    return;

	setcookie(session_name(), session_id(), [
	    'expires' => time() + $this->_config['lifetime'],
	    'path' => '/',
	    'domain' => self::cookieDomain(),
	    'secure' => true,
	    'httponly' => true,
	    'samesite' => 'Lax',
	]);
	$_SESSION[self::KEY_COOKIE_TS] = time();
    }

    public function open($savePath, $sessionName): bool {
        return true;
    }

    public function close(): bool {
	return true;
    }

    public function getData($id = null) {
	if (empty($id))
	    $id = session_id();
	if ((string)$id === '')
	    return null;
	//the records: models\sys\WebSession
	return \V::app()->om->findOne('WebSession', [ '_id' => (string)$id ], [ 'arrays' => true ]);
    }

    //a session is alive if it was used within its lifetime; gc only runs on ~1/1000 requests, so check here too
    protected function isAlive($data) {
	if (empty($data) || empty($data['u_ts']))
	    return false;

	$lifetime = !empty($data[self::KEY_PERSISTENT]) ? $this->_config['lifetime'] : $this->_config['transient_lifetime'];
	$u_ts = $data['u_ts']->toDateTime()->getTimestamp();
	return (time() - $u_ts) <= $lifetime;
    }

    public function read($id): string|false {
	$data = $this->getData($id);
	if (!$this->isAlive($data))
	    return '';
    	return serialize($data);
    }

    //extract aid so that we can query by aid
    public function write($id, $data): bool {
	$__data = unserialize($data);
	$__data['_id'] = $id;
	$__data['u_ts'] = new \MongoDB\BSON\UTCDateTime();

	$account = \V::app()->config('rt.account');
	if ($account)
	    $__data['aid'] = $account->_id;

	\V::app()->om->replaceOne('WebSession', [ '_id' => $id ], \V::app()->om->create('WebSession', $__data), [ 'upsert' => true ]);
	return true;
    }

    public function validateId($id): bool {
	return $this->isAlive($this->getData($id));
    }

    public function updateTimestamp($id, $data): bool {
	\V::app()->om->updateOne('WebSession', [ '_id' => $id ], [ '$set' => [ 'u_ts' => new \MongoDB\BSON\UTCDateTime() ] ]);
	return true;
    }

    public function endFor($userId) {
	\V::app()->om->deleteMany('WebSession', [ 'user.id' => (string)$userId, '_id' => [ '$ne' => session_id() ] ]);
    }

    public function destroy($id): bool {
    	\V::app()->om->deleteOne('WebSession', [ '_id' => $id ]);
    	return true;
    }

    public function gc($maxlifetime): int|false {
	$now = time();
    	return \V::app()->om->deleteMany('WebSession', [
	    '$or' => [
		[ 'u_ts' => [ '$lt' => new \MongoDB\BSON\UTCDateTime(($now - $this->_config['lifetime']) * 1000) ] ],
		[
		    self::KEY_PERSISTENT => [ '$ne' => true ],
		    'u_ts' => [ '$lt' => new \MongoDB\BSON\UTCDateTime(($now - $this->_config['transient_lifetime']) * 1000) ],
		],
	    ],
    	]);
    }


    //state management
    public function setState($name, $value = null) {
	if ($value === null)
	    unset($_SESSION[$name]);
	else
	    $_SESSION[$name] = $value;
    }

    public function getState($name) {
	if (!isset($_SESSION[$name]))
	    $_SESSION[$name] = null;

	return $_SESSION[$name];
    }

    public function hasState($name) {
	return isset($_SESSION[$name]);
    }
}
