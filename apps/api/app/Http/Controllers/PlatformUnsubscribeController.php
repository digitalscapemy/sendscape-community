<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * Unsubscribe from SENDSCAPE'S OWN product email.
 *
 * Deliberately a separate controller, route prefix, token column and model
 * from UnsubscribeController, which is the CUSTOMER's audience surface. A
 * Sendscape user is not one of their own marketing contacts, and the two must
 * never be able to touch each other's state - a platform unsubscribe here
 * writes only users.notify_product_news (and, from the policy-update email,
 * users.notify_policy_updates), exactly as the customer-side one writes only
 * contacts.unsubscribed_at.
 *
 * What this does NOT switch off, and must not: operational alerts, security
 * alerts, the usage digest, and every billing notice. Those are service mail.
 */
class PlatformUnsubscribeController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $user = $this->userFor($token);

        return response()->json(['data' => [
            'email' => $this->maskEmail($user->email),
            'subscribed' => (bool) $user->notify_product_news,
            'policy_updates' => (bool) $user->notify_policy_updates,
        ]]);
    }

    public function unsubscribe(string $token): JsonResponse
    {
        $this->optOut($this->userFor($token));

        return response()->json(['data' => true]);
    }

    /**
     * Stop policy-update emails (the link in that email). Policy changes are
     * then shown in the dashboard instead, where they must be acknowledged
     * (PolicyNotices) - so the account is still told, just not by email.
     */
    public function stopPolicyUpdates(string $token): JsonResponse
    {
        $user = $this->userFor($token);
        $user->forceFill(['notify_policy_updates' => false])->save();

        return response()->json(['data' => true]);
    }

    /**
     * RFC 8058 one-click target, carried in List-Unsubscribe on product mail.
     * Providers POST here directly; a human clicking the same URL arrives as
     * GET and is bounced to the frontend confirmation page.
     */
    public function oneClick(string $token)
    {
        if (request()->isMethod('post')) {
            $this->optOut($this->userFor($token));

            return response()->json(['data' => true]);
        }

        $this->userFor($token); // 404 unknown tokens before redirecting

        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return redirect()->away("{$frontend}/email-preferences/{$token}");
    }

    protected function optOut(User $user): void
    {
        // Idempotent: providers retry one-click POSTs, and a second opt-out
        // must not overwrite the date of the first.
        if (! $user->notify_product_news) {
            return;
        }

        // forceFill - the preference columns are deliberately not fillable.
        $user->forceFill([
            'notify_product_news' => false,
            'newsletter_unsubscribed_at' => now(),
        ])->save();
    }

    protected function userFor(string $token): User
    {
        return User::where('newsletter_unsubscribe_token', $token)
            ->whereNull('purged_at')
            ->firstOrFail();
    }

    /**
     * The page is public and the token may leak through a forwarded email, so
     * show enough for "yes, that is me" without exposing the whole address.
     */
    protected function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.str_repeat('*', max(1, mb_strlen($local) - mb_strlen($visible))).'@'.$domain;
    }
}
