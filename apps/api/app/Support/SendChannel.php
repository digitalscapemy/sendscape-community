<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Where a send came in, as stored in send_logs.channel and shown in the send
 * log's Source column. API and MCP share SendCore::send(); only the label
 * differs. Other values written elsewhere: broadcast, automation, sandbox
 * (any send to a sandbox address, whatever door it came through).
 */
final class SendChannel
{
    public const API = 'api';

    public const MCP = 'mcp';

    public const SMTP = 'smtp';

    /**
     * /v1 calls from the local MCP package (npx sendscape-mcp) carry its
     * User-Agent; everything else is a plain API call. A label only - a
     * client can claim any User-Agent, so nothing may trust it.
     */
    public static function forApiRequest(Request $request): string
    {
        return str_starts_with((string) $request->userAgent(), 'sendscape-mcp/') ? self::MCP : self::API;
    }
}
