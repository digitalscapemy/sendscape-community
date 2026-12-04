<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Services\DisposableDomains;
use App\Services\DomainBlocklist;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Superadmin > Users > Email domains, "Throwaway email providers" panel:
 * the list's state, Update now, check a domain, and the allow list.
 */
class DisposableDomainController extends Controller
{
    public function __construct(protected DisposableDomains $lists) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->lists->status()]);
    }

    public function refresh(): JsonResponse
    {
        $result = $this->lists->refresh();

        if (! $result['ok']) {
            return response()->json(['error' => 'update_failed', 'message' => $result['error']], 502);
        }

        app(SecurityLog::class)->record('admin.disposable_updated', null, ['count' => $result['count']]);

        return response()->json(['data' => $this->lists->status()]);
    }

    public function check(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->lists->check($this->domain($request))]);
    }

    public function allow(Request $request): JsonResponse
    {
        $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $domain = $this->domain($request);

        $this->lists->allow($domain, $request->input('reason'), $request->user());
        app(SecurityLog::class)->record('admin.disposable_allowed', null, ['domain' => $domain, 'reason' => $request->input('reason')]);

        return response()->json(['data' => $this->lists->status()]);
    }

    public function disallow(string $domain): JsonResponse
    {
        $domain = DomainBlocklist::normalize($domain);

        if ($this->lists->disallow($domain)) {
            app(SecurityLog::class)->record('admin.disposable_unallowed', null, ['domain' => $domain]);
        }

        return response()->json(['data' => $this->lists->status()]);
    }

    private function domain(Request $request): string
    {
        $request->validate(['domain' => ['required', 'string', 'max:255']]);
        $domain = DomainBlocklist::normalize((string) $request->input('domain'));

        if (! DomainBlocklist::isValid($domain)) {
            throw ValidationException::withMessages(['domain' => 'Enter a domain such as example.com.']);
        }

        return $domain;
    }
}
