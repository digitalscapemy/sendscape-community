<?php

namespace App\Services;

use App\Mail\SecurityAlert;
use App\Models\User;
use App\Support\UserAgent;
use Illuminate\Http\Request;

/**
 * Security notices. Every event here is `always` in the catalogue - there is
 * deliberately no preference column for the category, so nobody can silence
 * "your password changed" or "a new API key was created".
 */
class SecurityAlerts
{
    public function __construct(protected PlatformMailer $mailer) {}

    /**
     * @param  string|null  $dedupeKey  Null means "tell them every time" -
     *                                  correct for deliberate acts like
     *                                  creating a key. Only the new-device
     *                                  alert dedupes.
     */
    public function notify(User $user, string $event, ?string $label = null, ?string $dedupeKey = null, array $vars = []): void
    {
        $this->mailer->send(
            $user,
            $event,
            new SecurityAlert($user, $event, $vars + [
                'label' => $label,
                'ip' => request()?->ip(),
                'device' => UserAgent::label(request()?->userAgent()),
            ]),
            $dedupeKey,
        );
    }

    /**
     * A sign-in from a device we have not seen before.
     *
     * The seen-device ledger is notification_sends itself: the fingerprint is
     * the dedupe key, so a first sight inserts a row and mails, and every
     * later sign-in from the same device hits the unique index and stays
     * quiet. No user_devices table, no cleanup job.
     */
    public function newDeviceSignin(User $user, Request $request): void
    {
        // A brand-new account gets the welcome email instead; its very first
        // sign-in is not news to anyone.
        if ($user->created_at && $user->created_at->diffInMinutes(now()) < 5) {
            return;
        }

        $fingerprint = substr(sha1($request->ip().'|'.$request->userAgent()), 0, 40);

        $this->notify($user, 'security.new_device_signin', null, 'device:'.$fingerprint);
    }
}
