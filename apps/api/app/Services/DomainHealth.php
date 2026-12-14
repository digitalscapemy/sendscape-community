<?php

namespace App\Services;

use App\Models\Domain;
use App\Models\SendLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Domain disable (Mailgun's model, 2026-12-05).
 *
 * One sending domain stops on its OWN hard-bounce or complaint rate over the
 * last window, so a bad list sent from news.example.com stops that domain
 * without pausing the account's receipts on example.com. The account-wide
 * rules (SuppressionService::evaluateReputation) still run after this.
 *
 * Only an operator re-enables a domain (superadmin), like Mailgun's support
 * path; re-enabling restarts the evidence window so the old bounces never
 * disable it again.
 */
class DomainHealth
{
    /** Evaluate after a bounce or complaint on mail sent from $domain. */
    public function evaluate(?Domain $domain): void
    {
        if (! $domain || $domain->isDisabled() || ! $domain->user_id) {
            return;
        }

        if ($breach = $this->breach($domain)) {
            $this->disable($domain, $breach['reason'], $breach['details']);
        }
    }

    /**
     * @return array{reason: string, details: array<string, mixed>}|null
     */
    public function breach(Domain $domain): ?array
    {
        $cfg = config('sending.domain_disable');
        $c = $this->counts($domain);

        if ($c['sent'] < (int) $cfg['min_sent']) {
            return null;
        }

        $details = $c + ['window_hours' => (int) $cfg['window_hours']];

        $complaintRate = $c['complaints'] / $c['sent'];
        if ($c['complaints'] >= (int) $cfg['min_complaints'] && $complaintRate > (float) $cfg['complaint_rate']) {
            return [
                'reason' => sprintf('Complaint rate %.2f%% on %s in the last %d hours is over the limit.', $complaintRate * 100, $domain->domain, $cfg['window_hours']),
                'details' => ['rule' => 'domain_complaint_rate', 'rate' => round($complaintRate * 100, 2), 'limit' => (float) $cfg['complaint_rate'] * 100] + $details,
            ];
        }

        $bounceRate = $c['bounces'] / $c['sent'];
        if ($c['bounces'] >= (int) $cfg['min_bounces'] && $bounceRate > (float) $cfg['bounce_rate']) {
            return [
                'reason' => sprintf('Hard bounce rate %.2f%% on %s in the last %d hours is over the limit.', $bounceRate * 100, $domain->domain, $cfg['window_hours']),
                'details' => ['rule' => 'domain_bounce_rate', 'rate' => round($bounceRate * 100, 2), 'limit' => (float) $cfg['bounce_rate'] * 100] + $details,
            ];
        }

        return null;
    }

    /** @return array{sent: int, bounces: int, complaints: int} */
    public function counts(Domain $domain): array
    {
        $since = now()->subHours((int) config('sending.domain_disable.window_hours', 24));
        if ($domain->reenabled_at && $domain->reenabled_at->greaterThan($since)) {
            $since = Carbon::parse($domain->reenabled_at);
        }

        $q = fn () => SendLog::query()
            ->where('user_id', $domain->user_id)
            ->where('domain_id', $domain->id)
            ->notSandbox()
            ->where('created_at', '>=', $since);

        return [
            'sent' => $q()->sent()->count(),
            'bounces' => $q()->hardBounced()->count(),
            'complaints' => $q()->where('status', 'complained')->count(),
        ];
    }

    public function disable(Domain $domain, string $reason, array $details = []): void
    {
        $domain->forceFill([
            'disabled_at' => now(),
            'disabled_reason' => mb_substr($reason, 0, 255),
            'disabled_details' => $details,
        ])->save();

        Log::warning('Sending domain disabled', ['domain' => $domain->domain, 'user' => $domain->user_id, 'reason' => $reason, 'details' => $details]);

        if ($domain->user) {
            app(SecurityLog::class)->record('domain.disabled', $domain->user, ['domain' => $domain->domain, 'reason' => $reason] + $details);
        }
    }

    public function reenable(Domain $domain, ?\App\Models\User $actor = null): void
    {
        $domain->forceFill([
            'disabled_at' => null,
            'disabled_reason' => null,
            'disabled_details' => null,
            'reenabled_at' => now(),
        ])->save();

        if ($domain->user) {
            app(SecurityLog::class)->record('admin.domain_reenabled', $domain->user, ['domain' => $domain->domain], $actor);
        }
    }

    /** The customer's view of the domain's state. */
    public static function present(Domain $domain): ?array
    {
        if (! $domain->isDisabled()) {
            return null;
        }

        return [
            'disabled_at' => $domain->disabled_at?->toIso8601String(),
            'reason' => $domain->disabled_reason,
        ];
    }
}
