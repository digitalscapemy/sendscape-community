<?php

namespace App\Services;

use App\Mail\PolicyUpdated;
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
     * @return array{announcement: PolicyAnnouncement, queued: int, recipients: int}
     */
    public function announce(string $policy, string $summary, ?User $by = null, bool $dryRun = false): array
    {
        $version = Policies::version($policy);
        $recipients = $this->recipientCount();

        $announcement = PolicyAnnouncement::where('policy', $policy)->where('version', $version)->first() ?? new PolicyAnnouncement;

        if ($dryRun) {
            return ['announcement' => $announcement, 'queued' => 0, 'recipients' => $recipients];
        }

        $announcement->forceFill([
            'policy' => $policy,
            'version' => $version,
            'summary' => $summary,
            'sent_by' => $by?->id ?? $announcement->sent_by,
        ])->save();

        $queued = 0;
        $dedupe = "policy:{$policy}:{$version}";

        $this->recipients()->select(['id', 'name', 'email', 'purged_at'])->chunkById(500, function ($users) use ($policy, $summary, $dedupe, &$queued) {
            foreach ($users as $user) {
                if ($this->mailer->send($user, 'policy.updated', new PolicyUpdated($user, $policy, $summary), $dedupe)) {
                    $queued++;
                }
            }
        });

        $announcement->forceFill([
            'recipients' => $announcement->recipients + $queued,
            'sent_at' => now(),
        ])->save();

        return ['announcement' => $announcement, 'queued' => $queued, 'recipients' => $recipients];
    }
}
