<?php

namespace App\Mail\Concerns;

use App\Models\User;
use Illuminate\Mail\Mailables\Headers;

/**
 * RFC 8058 one-click unsubscribe, for product mail only.
 *
 * Note this is the MAILABLE header path (the Laravel `ses` mailer). It is not
 * SesClient::sendEmail()'s $headers argument - that one belongs to the
 * customer broadcast pipeline and never touches platform mail. Both end at
 * SES; they are different code paths and must not be conflated.
 */
trait CarriesUnsubscribe
{
    protected function unsubscribeHeadersFor(User $user): Headers
    {
        $api = rtrim((string) config('app.url'), '/');
        $token = $user->newsletter_unsubscribe_token;

        return new Headers(text: [
            'List-Unsubscribe' => "<{$api}/api/email-preferences/{$token}/one-click>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    protected function unsubscribeUrlFor(User $user): string
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return "{$frontend}/email-preferences/{$user->newsletter_unsubscribe_token}";
    }
}
