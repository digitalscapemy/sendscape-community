<?php

namespace App\Services;

use App\Mail\PlatformMail;
use App\Models\NotificationSend;
use App\Models\Suppression;
use App\Models\User;
use App\Support\NotificationCatalog;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The ONE way platform mail reaches a customer.
 *
 * Every caller goes through here, so the preference check, the purged-tombstone
 * guard and the once-only claim can never be forgotten or bypassed:
 *
 *   known event? -> deliverable user? -> preference (unless always) -> dedupe -> queue
 *
 * A test asserts that `Mail::to(` appears nowhere in app/ except this file -
 * that assertion, not this docblock, is what actually enforces the rule.
 *
 * Mail failures are swallowed and logged. A dead SES must never break a
 * request, a billing sweep or a broadcast job; this generalises the try/catch
 * ProcessBilling::remind() already wraps its reminders in.
 */
class PlatformMailer
{
    /**
     * @param  string|null  $dedupeKey  Scope of the "once" - a period key, an
     *                                  entity id, a calendar bucket. Null means
     *                                  send every time it is asked for.
     * @return bool Whether the mail was actually queued.
     */
    public function send(User $user, string $eventKey, Mailable $mailable, ?string $dedupeKey = null): bool
    {
        // Throws on an unknown key - a typo must fail loudly, not silently.
        $event = NotificationCatalog::get($eventKey);

        // A purged tombstone has a scrubbed email and must never be mailed.
        // PlanActivator::activate() marks a payment paid BEFORE its purged
        // check, so a receipt for a just-deleted account can reach this point.
        if ($user->isPurged() || blank($user->email)) {
            return false;
        }

        if (! $event['always'] && ! $user->wantsNotification($eventKey)) {
            return false;
        }

        // Switched off by an operator in superadmin > Email templates. Only
        // templates marked can_disable can ever be off (PlatformTemplateStore).
        if ($mailable instanceof PlatformMail && ! $mailable->templateEnabled()) {
            return false;
        }

        // Our own mail to this address hard-bounced or was reported as spam:
        // sending again only costs the platform reputation. An operator lifts
        // it in superadmin > Suppressions once the mailbox is fixed.
        if (Suppression::isPlatformSuppressed($user->email)) {
            Log::info('platform mail skipped: address on the platform suppression list', [
                'user_id' => $user->id,
                'event' => $eventKey,
            ]);

            return false;
        }

        if ($dedupeKey !== null && ! $this->claim($user, $eventKey, $dedupeKey)) {
            return false;
        }

        try {
            Mail::to($user)->queue($mailable);

            return true;
        } catch (Throwable $e) {
            Log::warning('platform mail failed', [
                'user_id' => $user->id,
                'event' => $eventKey,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Mail an ADDRESS rather than an account.
     *
     * The one legitimate exception to "everything goes through send()": a team
     * invitation is addressed to someone who may not have a Sendscape account
     * at all, so there is no user to check a preference against and nothing to
     * dedupe on. Kept here rather than letting callers reach for the facade,
     * so the "only PlatformMailer touches Mail::to" rail stays true and the
     * exception is visible in one place.
     *
     * Never use this for anything a User could receive - that is send().
     */
    public function sendToAddress(string $email, Mailable $mailable): bool
    {
        if (Suppression::isPlatformSuppressed($email)) {
            return false;
        }

        if ($mailable instanceof PlatformMail && ! $mailable->templateEnabled()) {
            return false;
        }

        try {
            Mail::to($email)->queue($mailable);

            return true;
        } catch (Throwable $e) {
            Log::warning('platform mail to address failed', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Atomic once-only claim. insertOrIgnore against the unique
     * (user_id, event_key, dedupe_key) index is race-proof against a double
     * scheduler run and a queue retry alike - no lock, no read-then-write.
     */
    protected function claim(User $user, string $eventKey, string $dedupeKey): bool
    {
        return NotificationSend::insertOrIgnore([
            'user_id' => $user->id,
            'event_key' => $eventKey,
            'dedupe_key' => $dedupeKey,
            'sent_at' => now(),
        ]) === 1;
    }
}
