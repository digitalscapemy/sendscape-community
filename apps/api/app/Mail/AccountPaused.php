<?php

namespace App\Mail;

use App\Mail\Concerns\DescribesRestriction;
use App\Models\AccountRestriction;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\AutoResume;
use App\Support\DashboardUrl;

/**
 * Sending has stopped. Flagged `always` in config/notifications.php: a
 * preference that could suppress "your sending has stopped" would be a bug.
 *
 * Sent from RestrictionObserver for EVERY pause - automatic or operator -
 * with the reason, the numbers, what to fix and the appeal button.
 */
class AccountPaused extends PlatformMail
{
    use DescribesRestriction;

    public function __construct(public User $user, public AccountRestriction $restriction) {}

    public function templateKey(): string
    {
        return 'account.paused';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'overview_url' => DashboardUrl::to(),
            'suppressions_url' => DashboardUrl::to('/suppressions'),
            'bounces_url' => DashboardUrl::to('/suppressions?tab=bounced'),
        ] + $this->strikeVars() + $this->restrictionVars($this->restriction);
    }

    /**
     * Where this pause sits in the strike streak (reputation pauses only),
     * and when it lifts by itself - empty strings when it does not.
     *
     * @return array<string, string>
     */
    protected function strikeVars(): array
    {
        $r = $this->restriction;
        if ($r->source !== 'reputation') {
            return ['strike_number' => '', 'strike_max' => '', 'final_warning' => '', 'auto_resume_at' => '', 'top_domain' => '', 'top_broadcast' => ''];
        }

        $strike = (int) ($r->details['strike'] ?? AutoResume::strikes($this->user, $r->started_at));
        $at = $this->user->is_paused ? app(AutoResume::class)->resumesAt($this->user) : null;

        return [
            'strike_number' => (string) $strike,
            'strike_max' => (string) AutoResume::MAX_STRIKES,
            'final_warning' => $strike >= AutoResume::MAX_STRIKES ? '1' : '',
            'auto_resume_at' => $at ? $at->format('j M Y, H:i').' ('.config('app.timezone').')' : '',
        ] + ($strike >= AutoResume::MAX_STRIKES ? $this->culprits() : ['top_domain' => '', 'top_broadcast' => '']);
    }

    /**
     * On the final warning: which sending domain and which broadcast drew the
     * most complaints (else hard bounces) in the 24 hours before the pause, so
     * the customer knows which list to clean. The customer's own data only.
     *
     * @return array{top_domain: string, top_broadcast: string}
     */
    protected function culprits(): array
    {
        $since = $this->restriction->started_at->copy()->subDay();
        $bad = fn () => SendLog::where('user_id', $this->user->id)
            ->where('created_at', '>=', $since)
            ->where('created_at', '<=', $this->restriction->started_at)
            ->where(fn ($q) => $q->where('status', 'complained')->orWhere(fn ($b) => $b->hardBounced()));

        $domainId = $bad()->whereNotNull('domain_id')
            ->groupBy('domain_id')->orderByRaw('count(*) desc')->value('domain_id');

        $broadcastId = BroadcastRecipient::whereIn('send_log_id', $bad()->select('id'))
            ->groupBy('broadcast_id')->orderByRaw('count(*) desc')->value('broadcast_id');

        return [
            'top_domain' => $domainId ? (string) Domain::withTrashed()->whereKey($domainId)->value('domain') : '',
            'top_broadcast' => $broadcastId ? (string) (Broadcast::whereKey($broadcastId)->value('subject') ?? '') : '',
        ];
    }
}
