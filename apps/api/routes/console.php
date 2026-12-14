<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Runner: the `scheduler` service on EasyPanel executes `php artisan
// schedule:work` (same backend image). App timezone is Asia/Kuala_Lumpur,
// so these times are MYT.

// Poll SES for pending domain verifications (was documented as "cron" but
// never actually scheduled anywhere before the scheduler service existed).
Schedule::command('domains:poll')->everyFiveMinutes();

// Unverified domains: warn N days before the deadline, then remove them from
// the account and SES (config/domains.php). Hourly so a removal lands close
// to the date the dashboard shows; idempotent and deduped.
Schedule::command('domains:prune-unverified')->hourlyAt(25)->withoutOverlapping(30);

// Suspended past the grace period: give the SES identities back (the domains
// stay on the account). Hourly in small paced batches so a backlog drains
// without tripping SES rate limits; idempotent (config/domains.php).
Schedule::command('domains:release-suspended')->hourlyAt(45)->withoutOverlapping(60);

// The usage digest runs DAILY, not monthly: the period it reports is the
// billing anniversary month, so there is no one calendar day on which
// everyone's month rolls over. Each run picks up whoever just turned over.
// 07:00 lands in the morning and safely after billing:process has settled.
Schedule::command('platform:usage-digest')->dailyAt('07:00');

// Retention for the security ledger (180 days). Picked up by the existing
// scheduler service - no new EasyPanel service needed.
Schedule::command('security:prune')->dailyAt('03:10');

// Refresh the Public Suffix List (new TLDs / second-level suffixes) used to
// refuse subdomains on domain add. A failed fetch keeps the current copy.
Schedule::command('psl:update')->monthlyOn(3, '04:10');

// Refresh the community list of disposable email domains refused at signup.
// A failed fetch or a list that fails the sanity check keeps the current copy.
Schedule::command('disposable:update')->dailyAt('04:20');

// Send-log retention (+2-day grace for the digest), expired
// idempotency keys, old webhook deliveries. Same scheduler service.
Schedule::command('logs:prune')->dailyAt('03:20');

// Expired MCP uploads (temporary attachments, abandoned pending uploads).
Schedule::command('uploads:prune')->dailyAt('03:25');

// Queue health. The worker carries broadcasts AND billing/security mail, so a
// dead one must surface. queue:monitor raises QueueBusy above the threshold
// (logged as a warning in AppServiceProvider, which reaches Slack);
// broadcasts:reap fails anything stuck in `sending` with no progress; failed
// jobs are kept a week for inspection, then pruned.
Schedule::command('queue:monitor database:default --max=500')->hourly();
Schedule::command('queue:monitor database:webhooks --max=1000')->hourly();
// One job per run step-burst: a 10k-contact enrolment is a legitimate 10k
// backlog, so the threshold is well above that - this catches a DEAD worker.
Schedule::command('queue:monitor database:automations --max=20000')->hourly();
// Sends still `accepted` hours later = an identity with no feedback channel
// (the news.acme-events.com class of outage). Warns Slack once a day per host.
Schedule::command('platform:delivery-health')->hourly();
// Whole-region bounce/complaint rate - what AWS restricts us on (2026-12-05).
Schedule::command('platform:region-reputation')->everyFifteenMinutes()->withoutOverlapping(10);
// Mild reputation pauses on paid accounts lift 24h after the pause (or the
// last complaint during it), strikes 1-3 only (App\Services\AutoResume).
Schedule::command('reputation:auto-resume')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('broadcasts:reap')->everyTenMinutes();
// Bulk guard Phase 1 (config/bulk.php): blasts through the API, MCP, SMTP
// and automations - alert for everyone, waves for unproven accounts.
Schedule::command('sends:bulk-watch')->everyMinute()->withoutOverlapping(5);
// Scheduled broadcasts start on the minute. The mutex (cache, so
// CACHE_STORE=database stays load-bearing) plus per-row locking in the command
// keep two ticks from starting one broadcast twice.
Schedule::command('broadcasts:dispatch-scheduled')->everyMinute()->withoutOverlapping(10);
Schedule::command('queue:prune-failed --hours=168')->dailyAt('03:30');
// Accepted/delayed sends with no final event after 48h: say so in the Reason column.
Schedule::command('sends:close-stale')->hourlyAt(50)->withoutOverlapping(30);

// Automations: delays that are over and wait_for_event timeouts. Claims are
// conditional UPDATEs, so an overlapping tick can never resume a run twice.
Schedule::command('automations:wake')->everyMinute()->withoutOverlapping(10);

// Send plane (config/sendplane.php, infra/send-plane): results and SES events
// pulled from SQS by short-lived runs of the existing scheduler - no extra
// EasyPanel service. Each run polls for ~55s; withoutOverlapping keeps one per
// slot. Raise sendplane.result_slots / event_slots when one is not enough.
// Every command is a no-op until SENDPLANE_STACKS lists a region.
foreach (range(1, max(1, (int) config('sendplane.result_slots', 2))) as $slot) {
    Schedule::command("sendplane:results --slot={$slot}")->everyMinute()->withoutOverlapping(5)->runInBackground();
}
foreach (range(1, max(1, (int) config('sendplane.event_slots', 2))) as $slot) {
    Schedule::command("sendplane:events --slot={$slot}")->everyMinute()->withoutOverlapping(5)->runInBackground();
}
Schedule::command('sendplane:sweep')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('sendplane:sync')->everyFiveMinutes()->withoutOverlapping(5);
