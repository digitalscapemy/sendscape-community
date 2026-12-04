<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | OAuth clients (AI apps) may only register redirect URIs on these domains
    | through Dynamic Client Registration (POST /oauth/register). Anyone can
    | call that endpoint, so this list is what stops a token being handed to
    | an attacker's callback. NEVER use "*". Entries carry the scheme.
    | Localhost is allowed for local MCP clients and the MCP inspector.
    | Extra domains: MCP_REDIRECT_DOMAINS (comma separated).
    |
    */

    'redirect_domains' => array_values(array_filter(array_merge([
        'https://claude.ai',
        'https://claude.com',
        'https://chatgpt.com',
        'https://chat.openai.com',
        'https://cursor.com',
        'http://localhost',
        'http://127.0.0.1',
    ], array_map('trim', array_filter(explode(',', (string) env('MCP_REDIRECT_DOMAINS'))))))),

    /*
    |--------------------------------------------------------------------------
    | Allowed Custom Schemes
    |--------------------------------------------------------------------------
    |
    | Native desktop OAuth clients (Claude Desktop, Cursor, VS Code) use
    | private-use URI schemes (RFC 8252) for their redirect callbacks.
    |
    */

    'custom_schemes' => [
        'claude',
        'cursor',
        'vscode',
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization Server
    |--------------------------------------------------------------------------
    |
    | The issuer in the discovery metadata. Null = url('/'), which is the API
    | host (APP_URL) - the same host /mcp, /oauth/authorize and /oauth/token
    | live on.
    |
    */

    'authorization_server' => null,

];
