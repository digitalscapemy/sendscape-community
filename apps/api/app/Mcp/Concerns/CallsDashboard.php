<?php

namespace App\Mcp\Concerns;

use App\Mcp\McpContext;
use App\Mcp\ToolException;
use App\Models\Membership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Runs a dashboard controller action for the MCP connection's account.
 *
 * Contacts, groups, segments, suppressions, webhooks and broadcasts keep
 * their rules in the dashboard controllers (contact cap, remembered opt-outs,
 * the group/segment cross-tenant rail, BroadcastPreflight, OutboundUrl SSRF
 * checks, security log rows). Calling the SAME action means an assistant can
 * never take a path around a rule the dashboard enforces, and the existing
 * dashboard tests keep guarding it - no second copy to drift.
 *
 * The action sees a JSON request carrying the tool's input, with the same
 * `account` / `membership` attributes ResolveAccount would set. The container
 * request is swapped for the duration so request()-based code (the paginator,
 * SecurityLog's IP) reads it, then restored.
 */
trait CallsDashboard
{
    /**
     * @param  array<string, mixed>  $input  the request body / query
     * @param  array<string, mixed>  $parameters  route parameters (bound models)
     * @return array<string, mixed> the decoded JSON body
     *
     * @throws ToolException when the action answers with an error status
     */
    protected function dashboard(string $controller, string $action, array $input = [], array $parameters = [], string $method = 'POST'): array
    {
        $context = McpContext::current();
        $original = app('request');

        $request = Request::create('/mcp', $method, $method === 'GET' ? $input : [], server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => $original->ip(),
            'HTTP_USER_AGENT' => (string) $original->userAgent(),
        ], content: $method === 'GET' ? null : json_encode($input));

        $membership = $original->attributes->get('membership') ?? tap(new Membership)->forceFill([
            'account_user_id' => $context->account->id,
            'member_user_id' => $context->actor->id,
            'role' => $context->role,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $request->setUserResolver(fn () => $context->actor);
        $request->attributes->set('account', $context->account);
        $request->attributes->set('membership', $membership);
        $request->attributes->set(McpContext::ATTRIBUTE, $context);

        app()->instance('request', $request);

        try {
            $response = app()->call([app($controller), $action], ['request' => $request, ...$parameters]);
        } finally {
            app()->instance('request', $original);
        }

        $body = $response instanceof JsonResponse ? $response->getData(true) : [];

        if ($response->getStatusCode() >= 400) {
            throw new ToolException((string) ($body['message'] ?? $body['error'] ?? 'The request was refused.'));
        }

        return $body;
    }

    /**
     * A Laravel paginator body, trimmed to what a model needs to page.
     *
     * @param  array<string, mixed>  $body
     * @return array{items: list<mixed>, page: int, last_page: int, total: int}
     */
    protected function page(array $body, string $key = 'items', ?callable $map = null): array
    {
        $items = $body['data'] ?? [];

        return [
            $key => array_values($map ? array_map($map, $items) : $items),
            'page' => (int) ($body['current_page'] ?? 1),
            'last_page' => (int) ($body['last_page'] ?? 1),
            'total' => (int) ($body['total'] ?? count($items)),
        ];
    }
}
