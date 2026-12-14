<?php

namespace App\Mail;

use App\Models\Appeal;
use App\Support\DashboardUrl;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;

/** Internal: a customer replied on an open appeal. Reply-To is the customer. */
class AppealRepliedInternal extends PlatformMail
{
    public function __construct(public Appeal $appeal, public string $body) {}

    public function templateKey(): string
    {
        return 'internal.appeal_replied';
    }

    public function templateVars(): array
    {
        return [
            'reference' => $this->appeal->reference,
            'account_email' => (string) $this->appeal->user?->email,
            'account_id' => (string) $this->appeal->user_id,
            'message' => $this->body,
            'review_url' => DashboardUrl::public('/superadmin/appeals/'.$this->appeal->id),
        ];
    }

    public function envelope(): Envelope
    {
        $user = $this->appeal->user;

        return new Envelope(
            subject: $this->renderTemplate()['subject'],
            replyTo: $user ? [new Address($user->email, $user->name)] : [],
        );
    }
}
