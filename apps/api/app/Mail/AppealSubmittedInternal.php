<?php

namespace App\Mail;

use App\Models\Appeal;
use App\Support\DashboardUrl;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;

/** Internal: a customer submitted an appeal. Reply-To is the customer. */
class AppealSubmittedInternal extends PlatformMail
{
    public function __construct(public Appeal $appeal, public string $healthStatus) {}

    public function templateKey(): string
    {
        return 'internal.appeal_submitted';
    }

    public function templateVars(): array
    {
        $r = $this->appeal->restriction;

        return [
            'reference' => $this->appeal->reference,
            'account_email' => (string) $this->appeal->user?->email,
            'account_id' => (string) $this->appeal->user_id,
            'restriction' => $r ? $r->type.' ('.($r->source ?? 'unknown').')' : 'unknown',
            'health_status' => $this->healthStatus,
            'cause' => $this->appeal->cause,
            'submitted_at' => $this->appeal->created_at?->format('d M Y, H:i'),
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
