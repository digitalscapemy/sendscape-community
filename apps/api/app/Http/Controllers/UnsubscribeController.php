<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use Illuminate\Http\JsonResponse;

/**
 * Public marketing unsubscribe - token-authenticated, no login. Writes ONLY
 * contacts.unsubscribed_at, never a suppression row: an unsubscribed contact
 * must still receive transactional mail (receipts, password resets).
 */
class UnsubscribeController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $contact = $this->contactFor($token);

        return response()->json(['data' => [
            'email' => $this->maskEmail($contact->email),
            'unsubscribed' => ! $contact->isSubscribed(),
        ]]);
    }

    public function unsubscribe(string $token): JsonResponse
    {
        $this->contactFor($token)->markUnsubscribed();

        return response()->json(['data' => true]);
    }

    /**
     * RFC 8058 one-click target - the URL carried in the List-Unsubscribe
     * header. Mail providers POST here directly (no CSRF: token-authenticated,
     * api middleware group). Humans clicking the same URL arrive as GET and
     * are bounced to the frontend confirm page.
     */
    public function oneClick(string $token)
    {
        if (request()->isMethod('post')) {
            $this->contactFor($token)->markUnsubscribed();

            return response()->json(['data' => true]);
        }

        $this->contactFor($token); // 404 unknown tokens before redirecting

        $frontend = rtrim(config('app.frontend_url'), '/');

        return redirect()->away("{$frontend}/unsubscribe/{$token}");
    }

    protected function contactFor(string $token): Contact
    {
        return Contact::where('unsubscribe_token', $token)->firstOrFail();
    }

    /**
     * The page is public and the token may leak (forwarded email); show
     * enough for "yes, that's me" without exposing the full address.
     */
    protected function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.str_repeat('*', max(1, mb_strlen($local) - mb_strlen($visible))).'@'.$domain;
    }
}
