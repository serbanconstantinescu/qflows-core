<?php

/*
    the project's MCP server (Model Context Protocol, Streamable HTTP transport, JSON answers - no SSE streams):
    POST /mcp (router rule + no session: the plugin's Plugin.php).
    Authorization: Bearer <token> (models\mcp\McpToken, made in the project): the call acts as the token's user on the token's project.
    JSON-RPC 2.0 (a message or a batch): initialize, ping, tools/list, tools/call (util\mcp\ServerTools), notifications (answered 202, nothing to do).
    Stateless: no Mcp-Session-Id.
    A request from a browser page of another site (Origin header of another host) is refused (DNS rebinding)
*/
namespace controllers;

class McpController extends \sys\APIController {

    //the account's owners turn the server on per project (Account::mcpEnabled; Settings, AI policy: AgentController::policy)

    //supported protocol versions, newest first (initialize answers the client's when supported, else the newest)
    const PROTOCOL_VERSIONS = [ '2025-06-18', '2025-03-26', '2024-11-05' ];

    //last_used_at is written at most this often (seconds)
    const TOUCH_EVERY = 60;

    //called by MCP clients: no CSRF token, the bearer token is the credential; the answers are sent with $resp->sendJSON (JSON, no-store; ends the request),
    //slashes and Unicode as they are; the error answers made by fail()
    public function serve($req, $resp) {
	if (!$req->is('post')) {
	    //GET would open a server-to-client stream: this server has none
	    $resp->addHeader('Allow', 'POST');
	    $resp->sendJSON($this->fail(null, -32000, 'Method not allowed: use POST'), true, 405, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	$origin = (string)($req->headers['origin'] ?? '');
	if ($origin !== '' && strcasecmp((string)parse_url($origin, PHP_URL_HOST), (string)parse_url('//' . $req->httpHost, PHP_URL_HOST)) !== 0)
	    $resp->sendJSON($this->fail(null, -32000, 'Origin not allowed'), true, 403, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

	//the token: its user signs in for this request only (no session), its project is the one the tools work on
	$token = preg_match('/^Bearer\s+(\S+)$/i', trim((string)($req->headers['authorization'] ?? '')), $m) ? \models\mcp\McpToken::findByToken($m[1]) : null;
	$project = $token ? \V::app()->om->findOne('Project', [ '_id' => $token->project, 'aid' => $token->aid ]) : null;
	$identity = new \sys\Identity();
	//CLD: 2027-01-02T22:00:00+02:00: a token past its last day (models\AccessToken::isExpired), as the REST API's
	$expired = $token && $token->isExpired();
	if (!$token || $expired || !$project || !$identity->authenticateById($token->user)) {
	    $resp->addHeader('WWW-Authenticate', 'Bearer realm="qflows MCP", error="invalid_token"');
	    $resp->sendJSON($this->fail(null, -32000, $expired ? 'The token has expired' : 'A valid token is required (Authorization: Bearer <token>)'), true, 401, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}
	//only for a project whose MCP server is on (Account::mcpEnabled)
	//checked before the sign-in (its hooks, the session's start): the token's account, read here
	$account = \V::app()->om->findById('Account', (string)$token->aid);
	if (!$account || !$account->mcpEnabled($project->_id))
	    $resp->sendJSON($this->fail(null, -32000, 'The MCP server of this project is off (the account\'s owners turn it on in Settings, AI policy)'), true, 403, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	\V::app()->user->crtProject = $project->_id;
	\V::app()->user->login($identity);
	if ((string)\V::app()->var('rt.account')->_id !== (string)$token->aid)
	    $resp->sendJSON($this->fail(null, -32000, 'A valid token is required'), true, 401, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	$used = $token->last_used_at instanceof \MongoDB\BSON\UTCDateTime ? $token->last_used_at->toDateTime()->getTimestamp() : 0;
	if (time() - $used >= self::TOUCH_EVERY)
	    \V::app()->om->updateMany('McpToken', [ '_id' => $token->_id ], [ '$set' => [ 'last_used_at' => new \MongoDB\BSON\UTCDateTime() ] ]);

	$version = (string)($req->headers['mcp-protocol-version'] ?? '');
	if ($version !== '' && !in_array($version, self::PROTOCOL_VERSIONS, true))
	    $resp->sendJSON($this->fail(null, -32600, "Unsupported MCP-Protocol-Version {$version}"), true, 400, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

	if ((int)($req->headers['content-length'] ?? 0) > \data\Constants::MAX_REQUEST_BODY)
	    $resp->sendJSON($this->fail(null, -32600, 'Request too large'), true, 413, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	//the body as sent (sys\http\Request), decoded whatever its content type; too large without a Content-Length (chunked): 413
	if (strlen($req->body()) > \data\Constants::MAX_REQUEST_BODY)
	    $resp->sendJSON($this->fail(null, -32600, 'Request too large'), true, 413, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	$body = json_decode($req->body(), true);
	if (!is_array($body) || $body === [])
	    $resp->sendJSON($this->fail(null, -32700, 'Parse error: a JSON-RPC message (or a list of them) is expected'), true, 400, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

	//a batch (list) or one message; notifications and responses get no answer
	$answers = [];
	foreach(array_is_list($body) ? $body : [ $body ] as $msg) {
	    $answer = is_array($msg) ? $this->handle($msg, $project) : $this->fail(null, -32600, 'Invalid request');
	    if ($answer !== null)
		$answers[] = $answer;
	}
	if (!$answers) {
	    $resp->status = 202;
	    \V::app()->end();
	}
	$resp->sendJSON(array_is_list($body) ? $answers : $answers[0], true, 200, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    //the answer to message $msg, null for notifications / responses
    private function handle(array $msg, $project) {
	$isRequest = array_key_exists('id', $msg) && isset($msg['method']);
	if (!$isRequest) {
	    if (isset($msg['method']) || array_key_exists('result', $msg) || array_key_exists('error', $msg))
		return null;
	    return $this->fail(null, -32600, 'Invalid request');
	}
	$id = $msg['id'];
	$params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
	//the answers are made by ok() / fail()

	switch((string)$msg['method']) {
	    case 'initialize':
		$asked = (string)($params['protocolVersion'] ?? '');
		return $this->ok($id, [
		    'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0],
		    'capabilities' => [ 'tools' => [ 'listChanged' => false ] ],
		    'serverInfo' => [ 'name' => 'qflows', 'title' => 'qflows workflows', 'version' => \data\Version::NUMBER ], //the app's version
		    'instructions' => "Tools of the qflows project `{$project->name}`: its data tables (list, query, insert / update / delete rows), workflows (list, run, executions), files (list, read) and variables. Use list_tables / list_workflows first to learn the names.",
		]);

	    case 'ping':
		return $this->ok($id, (object)[]);

	    case 'tools/list':
		return $this->ok($id, [ 'tools' => \util\mcp\ServerTools::definitions() ]);

	    case 'tools/call':
		$name = (string)($params['name'] ?? '');
		if (!in_array($name, array_column(\util\mcp\ServerTools::definitions(), 'name'), true))
		    return $this->fail($id, -32602, "Unknown tool: {$name}");
		$args = $params['arguments'] ?? [];
		if (!is_array($args) || ($args && array_is_list($args)))
		    return $this->fail($id, -32602, 'arguments: an object is expected');
		try {
		    $result = \util\mcp\ServerTools::call($name, $args, $project);
		    [ $result, $images ] = \util\mcp\ServerTools::images($result);
		    $content = [ [ 'type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ] ];
		    foreach($images as [ $mime, $data ])
			$content[] = [ 'type' => 'image', 'data' => $data, 'mimeType' => $mime ];
		    return $this->ok($id, [
			'content' => $content,
			'structuredContent' => (object)$result,
			'isError' => false,
		    ]);
		} catch (\ErrorException $e) {
		    //a mistake the model can correct: told as the tool's result
		    return $this->ok($id, [ 'content' => [ [ 'type' => 'text', 'text' => $e->getMessage() ] ], 'isError' => true ]);
		} catch (\Throwable $e) {
		    \V::app()->log->error("MCP {$name}: " . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
		    return $this->ok($id, [ 'content' => [ [ 'type' => 'text', 'text' => 'The tool failed: ' . $e->getMessage() ] ], 'isError' => true ]);
		}
	}
	return $this->fail($id, -32601, 'Method not found: ' . (string)$msg['method']);
    }

    private function ok($id, $result) {
	return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result ];
    }

    private function fail($id, $code, $message) {
	return [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => [ 'code' => $code, 'message' => $message ] ];
    }
}
