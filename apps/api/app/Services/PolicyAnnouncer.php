<?php

namespace App\Services;

use App\Mail\PoliciesUpdated;
use App\Models\PolicyAnnouncement;
use App\Models\User;
use App\Support\Policies;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tells every customer that a policy changed.
 *
 * Recipients: every account owner that is not purged and not banned -
 * suspended accounts INCLUDED, a change to the terms concerns them too.
 * The once-only claim is per (user, policy, version) in notification_sends,
 * so re-running a half-finished announcement never mails anyone twice.
 */
class PolicyAnnouncer
{
    public function __construct(protected PlatformMailer $mailer) {}

    /** @return Builder<User> */
    public function recipients(): Builder
    {
        // banned_emails stores a hash, not the address; a banned person's
        // account is purged by the ban flow anyway (Superadmin\UserController
        // ::destroy), so purged_at is the filter that matters.
        return User::query()
            ->whereNull('purged_at')
            ->whereNotNull('email');
    }

    public function recipientCount(): int
    {
        return $this->recipients()->count();
    }

    /**
     * Announce one or more policies in ONE email per customer.
     *
     * Each policy still gets its own PolicyAnnouncement row (the panel shows
     * "announced" per policy and version). The once-only claim covers the
     * exact set of policy versions, so re-running the same announcement
     * reaches nobody twice. Customers who turned policy emails off are
     * skipped by PlatformMailer; the dashboard notice (PolicyNotices) tells
     * them instead.
     *
     * @param  string|list<string>  $policies
     * @return array{announcement: PolicyAnnouncement, announcements: list<PolicyAnnouncement>, queued: int, recipients: int}
     */
    public function announce(string|array $policies, string $summary, ?User $by = null, bool $dryRun = false): array
    {
        $policies = array_values(array_unique((array) $policies));
        sort($policies);
        $recipients = $this->recipientCount();

        $announcements = array_map(
            fn (string $policy) => PolicyAnnouncement::where('policy', $policy)->where('version', Policies::version($policy))->first() ?? new PolicyAnnouncement,
            $policies,
        );

        if ($dryRun) {
            return ['announcement' => $announcements[0], 'announcements' => $announcements, 'queued' => 0, 'recipients' => $recipients];
        }

        foreach ($policies as $i => $policy) {
            $announcements[$i]->forceFill([
                'policy' => $policy,
                'version' => Policies::version($policy),
                'summary' => $summary,
                'sent_by' => $by?->id ?? $announcements[$i]->sent_by,
            ])->save();
        }

        $queued = 0;
        // Hashed: notification_sends.dedupe_key is varchar(64), and four
        // policy@version pairs are longer than that (Postgres refuses it).
        $dedupe = 'policies:'.sha1(implode(',', array_map(fn ($p) => $p.'@'.Policies::version($p), $policies)));

        $this->recipients()->select(['id', 'name', 'email', 'purged_at', 'notify_policy_updates', 'newsletter_unsubscribe_token'])
            ->chunkById(500, function ($users) use ($policies, $summary, $dedupe, &$queued) {
                foreach ($users as $user) {
                    if ($this->mailer->send($user, 'policies.updated', new PoliciesUpdated($user, $policies, $summary), $dedupe)) {
                        $queued++;
                    }
                }
            });

        foreach ($announcements as $announcement) {
            $announcement->forceFill([
                'recipients' => $announcement->recipients + $queued,
                'sent_at' => now(),
            ])->save();
        }

        return ['announcement' => $announcements[0], 'announcements' => $announcements, 'queued' => $queued, 'recipients' => $recipients];
    }
}
