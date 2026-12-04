<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Services\BimiChecker;
use App\Support\BimiSvg;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The "Sender logo (BIMI)" section of a domain: live DMARC/BIMI checks, the
 * hosted logo, and the optional VMC/CMC certificate URL. Purely advisory -
 * none of it touches SES, the Verified state, or sending.
 */
class DomainBimiController extends Controller
{
    public function __construct(protected BimiChecker $bimi) {}

    public function show(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        return response()->json(['data' => $this->bimi->status($domain)]);
    }

    public function update(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        // Only ever published in the customer's DNS, never fetched by us.
        $data = $request->validate([
            'vmc_url' => ['present', 'nullable', 'string', 'max:2048', 'url:https'],
        ]);

        $domain->update(['bimi_vmc_url' => $data['vmc_url'] ?: null]);

        return response()->json(['data' => $this->bimi->status($domain->fresh())]);
    }

    public function updateLogo(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        $data = $request->validate([
            'svg' => ['required', 'string', 'max:'.BimiSvg::MAX_BYTES],
        ]);

        $errors = BimiSvg::errors($data['svg']);
        if ($errors !== []) {
            throw ValidationException::withMessages(['svg' => $errors]);
        }

        $domain->update([
            'bimi_logo_svg' => $data['svg'],
            // Kept across re-uploads so the published DNS record stays valid.
            'bimi_logo_token' => $domain->bimi_logo_token ?? Str::random(40),
        ]);

        return response()->json(['data' => $this->bimi->status($domain->fresh())]);
    }

    public function destroyLogo(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeDomain($request, $domain);

        $domain->update(['bimi_logo_svg' => null, 'bimi_logo_token' => null]);

        return response()->json(['data' => $this->bimi->status($domain->fresh())]);
    }

    /**
     * Public: inboxes fetch the logo from here. SoftDeletes scoping means a
     * removed domain's logo 404s.
     */
    public function logo(string $token): Response
    {
        $domain = Domain::where('bimi_logo_token', $token)->whereNotNull('bimi_logo_svg')->first();
        abort_unless($domain, 404);

        return response($domain->bimi_logo_svg, 200, [
            'Content-Type' => 'image/svg+xml',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'",
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    protected function authorizeDomain(Request $request, Domain $domain): void
    {
        abort_unless($domain->user_id === $request->account()->id, 404);
    }
}
