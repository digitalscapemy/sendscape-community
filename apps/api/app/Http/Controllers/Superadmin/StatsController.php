<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * Platform-wide health cockpit: the shared SES account's reputation is only
 * as good as the worst customer, so the superadmin overview mirrors the
 * per-user OverviewController math across all send logs.
 */
class StatsController extends Controller
{
    public function index(): JsonResponse
    {
        // Sent-only: rejected/failed rows never reached SES and must not
        // dilute the platform bounce/complaint rates.
        $total = SendLog::notSandbox()->sent()->count();
        $bounced = SendLog::notSandbox()->hardBounced()->count();
        $complained = SendLog::notSandbox()->where('status', 'complained')->count();

        $recent = SendLog::with('user:id,name,email')
            ->latest()
            ->limit(10)
            ->get(['id', 'user_id', 'to_address', 'subject', 'status', 'channel', 'created_at']);

        return response()->json([
            'data' => [
                'users' => [
                    'total' => User::count(),
                    'paused' => User::where('is_paused', true)->count(),
                    'new_this_week' => User::where('created_at', '>=', now()->subDays(7))->count(),
                ],
                'domains' => [
                    'total' => Domain::count(),
                    'verified' => Domain::where('verification_status', 'verified')->count(),
                ],
                'sends' => [
                    'today' => SendLog::notSandbox()->sent()->where('created_at', '>=', now()->startOfDay())->count(),
                    'total' => $total,
                ],
                'health' => [
                    'total' => $total,
                    'bounce_rate' => $total ? round($bounced / $total, 4) : 0,
                    'complaint_rate' => $total ? round($complained / $total, 4) : 0,
                    'bounce_limit' => 0.05,
                    'complaint_limit' => 0.001,
                ],
                'recent_sends' => $recent,
            ],
        ]);
    }
}
