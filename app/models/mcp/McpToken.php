<?php

/*
    an access token of the project's MCP server (controllers\McpController, /mcp), made in the project (menu: MCP server): see models\AccessToken
*/

namespace models\mcp;

class McpToken extends \models\AccessToken {
    protected static $collection = 'mcp_tokens';

    const OBJECT = 'McpToken';
    const PREFIX = 'nfn_';
    const NAME_HELP = 'What uses it, e.g. Claude Desktop';
}
