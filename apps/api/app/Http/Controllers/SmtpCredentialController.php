<?php

namespace App\Http\Controllers;

use App\Models\SmtpCredential;
use App\Services\SecurityAlerts;
use App\Services\SecurityLog;
use App\Support\Brand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SmtpCredentialController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $creds = $request->account()->smtpCredentials()->latest()->get()->map(fn (SmtpCredential $c) => [
            'id' => $c->id,
            'label' => $c->label,
            'username' => $c->username,
            'active' => $c->active,
            'last_used_at' => $c->last_used_at,
            'created_at' => $c->created_at,
        ]);

        return response()->json([
            'data' => $creds,
            'host' => Brand::smtpHost(),
            // Only 587 (STARTTLS) is publicly served; don't advertise ports that aren't.
            'ports' => [587],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['label' => ['nullable', 'string', 'max:255']]);

        [$cred, $password] = SmtpCredential::mint($request->account(), $data['label'] ?? null);

        app(SecurityAlerts::class)->notify($request->account(), 'security.smtp_credential_created', $cred->label);
        app(SecurityLog::class)->record('smtp_credential.created', $request->account(), [
            'label' => $cred->label,
            'username' => $cred->username,
        ]);

        // Password returned exactly once.
        return response()->json([
            'data' => ['id' => $cred->id, 'label' => $cred->label, 'username' => $cred->username],
            'password' => $password,
        ], 201);
    }

    public function destroy(Request $request, SmtpCredential $smtpCredential): JsonResponse
    {
        abort_unless($smtpCredential->user_id === $request->account()->id, 404);

        $label = $smtpCredential->label;
        $username = $smtpCredential->username;
        $smtpCredential->delete();

        app(SecurityLog::class)->record('smtp_credential.deleted', $request->account(), [
            'label' => $label,
            'username' => $username,
        ]);

        return response()->json(['data' => true]);
    }
}
