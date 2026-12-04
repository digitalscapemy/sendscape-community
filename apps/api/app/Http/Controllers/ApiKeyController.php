<?php

namespace App\Http\Controllers;

use App\Models\ApiKey;
use App\Services\SecurityAlerts;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApiKeyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $keys = $request->account()->apiKeys()->with('domain')->latest()->get()->map(fn (ApiKey $k) => $this->present($k));

        return response()->json(['data' => $keys]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $request->account();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'permission' => ['nullable', Rule::in(ApiKey::PERMISSIONS)],
            // Must be one of THIS account's live domains. It need not be
            // verified yet - keys are often minted before DNS propagates.
            'domain_id' => ['nullable', 'integer', Rule::exists('domains', 'id')->where('user_id', $account->id)->whereNull('deleted_at')],
            // A fixed set, not a free-form date: a date picker invites
            // off-by-one mistakes and drags in its own timezone conversation.
            'expires_in_days' => ['nullable', Rule::in([30, 90, 365])],
        ]);

        [$key, $plaintext] = ApiKey::mint(
            $account,
            $data['name'],
            $data['permission'] ?? ApiKey::PERMISSION_FULL,
            isset($data['domain_id']) ? (int) $data['domain_id'] : null,
            isset($data['expires_in_days']) ? (int) $data['expires_in_days'] : null,
        );
        $key->load('domain');

        // No dedupe key: minting a key is a deliberate act and every one of
        // them is worth an email. Always sent - there is no preference for it.
        app(SecurityAlerts::class)->notify($account, 'security.api_key_created', $key->name);
        // Never the plaintext - the prefix is enough to identify which key.
        app(SecurityLog::class)->record('api_key.created', $account, [
            'name' => $key->name,
            'prefix' => $key->prefix,
            'permission' => $key->permission,
            'domain' => $key->domain?->domain,
        ]);

        // The plaintext is returned exactly once.
        return response()->json([
            'data' => $this->present($key),
            'plaintext' => $plaintext,
        ], 201);
    }

    /** @return array<string, mixed> */
    protected function present(ApiKey $k): array
    {
        return [
            'id' => $k->id,
            'name' => $k->name,
            'prefix' => $k->prefix,
            'permission' => $k->permission,
            'domain_id' => $k->domain_id,
            'domain' => $k->domain?->domain,
            'last_used_at' => $k->last_used_at,
            'created_at' => $k->created_at,
            'expires_at' => $k->expires_at,
            'expired' => $k->hasExpired(),
        ];
    }

    public function destroy(Request $request, ApiKey $apiKey): JsonResponse
    {
        abort_unless($apiKey->user_id === $request->account()->id, 404);

        $name = $apiKey->name;
        $prefix = $apiKey->prefix;
        $apiKey->delete();

        app(SecurityAlerts::class)->notify($request->account(), 'security.api_key_revoked', $name);
        app(SecurityLog::class)->record('api_key.revoked', $request->account(), ['name' => $name]);

        return response()->json(['data' => true]);
    }
}
