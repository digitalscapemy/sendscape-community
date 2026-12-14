<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\SuperadminToken;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Superadmin > API tokens: mint, list and revoke the operator's read-only
 * tokens for the local admin MCP. Dashboard session only - an sa_ token can
 * never reach these routes (AuthenticateSuperadminToken refuses them).
 */
class ApiTokenController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => SuperadminToken::with('user:id,email')->latest('id')->limit(100)->get()->map->present(),
            'lifetimes' => SuperadminToken::LIFETIMES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'days' => ['required', 'integer', Rule::in(SuperadminToken::LIFETIMES)],
            'allowed_ips' => ['sometimes', 'array', 'max:10'],
            'allowed_ips.*' => ['string', 'max:45', function ($attr, $value, $fail) {
                $ip = explode('/', (string) $value)[0];
                if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                    $fail('Each allowed IP must be an IP address or CIDR range.');
                }
            }],
        ]);

        if (SuperadminToken::where('user_id', $request->user()->id)->whereNull('revoked_at')->where('expires_at', '>', now())->count() >= 5) {
            return response()->json(['message' => 'You already have 5 active tokens. Revoke one first.'], 422);
        }

        [$token, $plain] = SuperadminToken::mint($request->user(), $data['name'], (int) $data['days'], array_values($data['allowed_ips'] ?? []));

        app(SecurityLog::class)->record('admin.api_token_created', null, ['token_id' => $token->id, 'name' => $token->name, 'days' => (int) $data['days']]);
        Log::warning('Superadmin API token created', ['by' => $request->user()->id, 'token' => $token->id, 'name' => $token->name]);

        return response()->json(['data' => $token->load('user:id,email')->present(), 'token' => $plain], 201);
    }

    public function destroy(Request $request, SuperadminToken $token): JsonResponse
    {
        if ($token->revoked_at === null) {
            $token->forceFill(['revoked_at' => now()])->save();
            app(SecurityLog::class)->record('admin.api_token_revoked', null, ['token_id' => $token->id, 'name' => $token->name]);
        }

        return response()->json(['data' => $token->load('user:id,email')->present()]);
    }
}
