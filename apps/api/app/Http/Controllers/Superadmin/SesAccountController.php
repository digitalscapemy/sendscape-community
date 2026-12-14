<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\SesAccount;
use App\Services\SecurityLog;
use App\Services\SesAccountHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Superadmin > SES accounts: the AWS accounts we send through and how each
 * one stands with AWS in every region. Adding an account here does not move
 * any mail to it yet; the main account keeps the env keys.
 */
class SesAccountController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->all()]);
    }

    public function store(Request $request, SesAccountHealth $health): JsonResponse
    {
        $data = $request->validate($this->rules(creating: true));

        $account = SesAccount::create($data);
        app(SecurityLog::class)->record('admin.ses_account_created', null, ['ses_account_id' => $account->id, 'name' => $account->name]);

        // Test the keys straight away, so a typo shows now and not on a send.
        $health->check($account);

        return response()->json(['data' => $account->fresh()->present()], 201);
    }

    public function update(Request $request, SesAccount $sesAccount): JsonResponse
    {
        $data = $request->validate($this->rules(creating: false, account: $sesAccount));

        // A blank secret on edit means "keep the stored one".
        foreach (['access_key_id', 'secret_access_key'] as $key) {
            if (array_key_exists($key, $data) && ($data[$key] === null || $data[$key] === '')) {
                unset($data[$key]);
            }
        }
        if ($sesAccount->uses_env_credentials) {
            unset($data['access_key_id'], $data['secret_access_key']);
        }

        $sesAccount->fill($data);
        $changed = array_keys($sesAccount->getDirty());
        $sesAccount->save();

        if ($changed !== []) {
            // Field names only: the values may be keys.
            app(SecurityLog::class)->record('admin.ses_account_updated', null, ['ses_account_id' => $sesAccount->id, 'changed' => $changed]);
        }

        return response()->json(['data' => $sesAccount->fresh()->present()]);
    }

    public function check(SesAccount $sesAccount, SesAccountHealth $health): JsonResponse
    {
        $health->check($sesAccount);

        return response()->json(['data' => $sesAccount->fresh()->present()]);
    }

    public function destroy(SesAccount $sesAccount): JsonResponse
    {
        if ($sesAccount->is_default) {
            return response()->json(['message' => 'The main account cannot be removed.'], 409);
        }

        app(SecurityLog::class)->record('admin.ses_account_deleted', null, ['ses_account_id' => $sesAccount->id, 'name' => $sesAccount->name]);
        $sesAccount->delete();

        return response()->json(['data' => $this->all()]);
    }

    /** @return list<array<string, mixed>> */
    protected function all(): array
    {
        return SesAccount::orderByDesc('is_default')->orderBy('id')->get()->map->present()->all();
    }

    protected function rules(bool $creating, ?SesAccount $account = null): array
    {
        $needsKeys = $creating ? ['required'] : ['sometimes', 'nullable'];

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:80'],
            'aws_account_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{12}$/'],
            'purpose' => ['sometimes', Rule::in(SesAccount::PURPOSES)],
            'access_key_id' => [...$needsKeys, 'string', 'regex:/^[A-Z0-9]{16,128}$/'],
            'secret_access_key' => [...$needsKeys, 'string', 'min:20', 'max:128'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
