<?php

namespace App\Console\Commands;

use App\Models\Suppression;
use App\Services\SesClient;
use App\Services\SuppressionService;
use App\Services\WebhookDispatcher;
use Illuminate\Console\Command;

/**
 * Cleanup for suppressions created before 2026-09-07, when every SES bounce -
 * Transient ones included - was suppressed. A soft bounce carries a 4.x.x
 * enhanced status (mailbox full, message expired) or a 4xx basic code; the
 * address itself is fine, so those rows block real people. Dry run by
 * default; --apply deletes the rows, clears the SES account-level entries and
 * fires suppression.deleted exactly like a dashboard removal.
 */
class ReleaseSoftSuppressions extends Command
{
    protected $signature = 'suppressions:release-soft
                            {--apply : Delete the matched rows (default is a dry run)}
                            {--user= : Only this user id}
                            {--pace=1100 : Milliseconds between SES calls (its suppression API allows ~1/s)}';

    protected $description = 'Remove bounce suppressions whose diagnostic shows a transient (soft) bounce';

    /** Enhanced status 4.x.x on its own, or a basic 4xx code right after "smtp;". */
    public const SOFT_PATTERN = '/(?:^|[\s<(])4\.\d{1,3}\.\d{1,3}(?:[\s>)]|$)|^smtp;\s*4\d\d(?:\s|$)/i';

    public static function isSoft(?string $detail): bool
    {
        return $detail !== null && preg_match(self::SOFT_PATTERN, $detail) === 1;
    }

    public function handle(SesClient $ses, WebhookDispatcher $webhooks): int
    {
        $query = Suppression::where('reason', 'bounce')->whereNotNull('detail')->orderBy('id');
        if ($this->option('user') !== null) {
            $query->where('user_id', (int) $this->option('user'));
        }

        $matched = $query->get()->filter(fn (Suppression $s) => self::isSoft($s->detail))->values();

        if ($matched->isEmpty()) {
            $this->info('No soft-bounce suppressions found.');

            return self::SUCCESS;
        }

        $this->table(['id', 'user', 'address', 'detail'], $matched->map(fn (Suppression $s) => [
            $s->id, $s->user_id ?? '-', $s->address, mb_strimwidth((string) $s->detail, 0, 70, '...'),
        ])->all());

        if (! $this->option('apply')) {
            $this->warn(sprintf('%d soft-bounce suppression(s) would be released. Re-run with --apply.', $matched->count()));

            return self::SUCCESS;
        }

        // SES first, our row second: a row deleted here while SES still holds
        // the address would just bounce back as "on the suppression list for
        // your account" and re-suppress itself. A refused SES delete keeps the
        // row for a re-run.
        $released = 0;
        $kept = [];
        foreach ($matched as $i => $s) {
            if ($i > 0 && (int) $this->option('pace') > 0) {
                usleep((int) $this->option('pace') * 1000);
            }
            if (! app(SuppressionService::class)->unsuppressEverywhere($s->user, $s->address, allowAccountList: true)) {
                $kept[] = $s->address;

                continue;
            }
            $payload = $s->presentPublic();
            $user = $s->user;
            $id = $s->id;
            $s->delete();
            $released++;
            if ($user) {
                $webhooks->emit('suppression.deleted', $user, $payload, "suppression.deleted:{$id}");
            }
        }

        $this->info(sprintf('Released %d soft-bounce suppression(s).', $released));
        if ($kept) {
            $this->warn(sprintf('Kept %d (SES refused the delete - re-run later): %s', count($kept), implode(', ', $kept)));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
