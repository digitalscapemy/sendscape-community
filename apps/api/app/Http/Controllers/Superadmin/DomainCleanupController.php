<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\Appeal;
use App\Models\Domain;
use App\Services\DomainLifecycle;
use App\Services\SecurityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Superadmin > Domain cleanup: how long an unverified domain may sit before
 * it is removed, when its warning goes out, and how long a suspended account
 * keeps its SES identities without an appeal. 0 switches a sweep off.
 */
class DomainCleanupController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->present()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unverified_ttl_days' => ['sometimes', 'integer', 'min:0', 'max:'.DomainLifecycle::MAX_DAYS],
            'unverified_warning_days' => ['sometimes', 'integer', 'min:0', 'max:'.DomainLifecycle::MAX_WARNING_DAYS],
            'suspended_release_days' => ['sometimes', 'integer', 'min:0', 'max:'.DomainLifecycle::MAX_DAYS],
            'reset' => ['sometimes', 'array'],
            'reset.*' => ['string', Rule::in(DomainLifecycle::KEYS)],
        ]);

        $ttl = (int) ($data['unverified_ttl_days'] ?? DomainLifecycle::unverifiedTtlDays());
        $warning = (int) ($data['unverified_warning_days'] ?? DomainLifecycle::unverifiedWarningDays());

        if ($ttl > 0 && $warning >= $ttl) {
            return response()->json([
                'message' => 'The warning must go out before the removal day.',
                'errors' => ['unverified_warning_days' => ['The warning must go out before the removal day (fewer days than '.$ttl.').']],
            ], 422);
        }

        $before = DomainLifecycle::all();

        foreach ($data['reset'] ?? [] as $key) {
            DomainLifecycle::set($key, null);
        }

        foreach (DomainLifecycle::KEYS as $key) {
            if (array_key_exists($key, $data)) {
                DomainLifecycle::set($key, (int) $data[$key]);
            }
        }

        $after = DomainLifecycle::all();
        $changes = [];

        foreach ($after as $key => $value) {
            if ($before[$key] !== $value) {
                $changes[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }

        if ($changes !== []) {
            app(SecurityLog::class)->record('admin.domain_cleanup_updated', null, ['changes' => $changes]);
        }

        return response()->json(['data' => $this->present()]);
    }

    protected function present(): array
    {
        $release = DomainLifecycle::suspendedReleaseDays();

        return [
            'settings' => DomainLifecycle::all(),
            'defaults' => DomainLifecycle::defaults(),
            'limits' => ['max_days' => DomainLifecycle::MAX_DAYS, 'max_warning_days' => DomainLifecycle::MAX_WARNING_DAYS],
            'stats' => [
                // Unverified domains carrying a removal date.
                'unverified_scheduled' => Domain::whereNotNull('auto_delete_at')->where('verification_status', '!=', 'verified')->count(),
                'unverified_due_7d' => Domain::whereNotNull('auto_delete_at')->where('verification_status', '!=', 'verified')
                    ->where('auto_delete_at', '<=', now()->addDays(7))->count(),
                // Suspended accounts' domains still holding an SES identity.
                'suspended_pending' => Domain::whereNull('ses_released_at')->whereHas('user', fn (Builder $q) => $q
                    ->whereNotNull('suspended_at')->whereNull('purged_at')->where('is_superadmin', false))->count(),
                'suspended_on_hold' => Domain::whereNull('ses_released_at')->whereHas('user', fn (Builder $q) => $q
                    ->whereNotNull('suspended_at')->whereNull('purged_at')->where('is_superadmin', false)
                    ->whereHas('appeals', fn (Builder $a) => $a->whereIn('status', Appeal::OPEN)))->count(),
                'suspended_released' => Domain::whereNotNull('ses_released_at')->count(),
                'release_enabled' => $release > 0,
            ],
        ];
    }
}
