<?php

namespace App\Mail;

use App\Mail\Concerns\CarriesUnsubscribe;
use App\Models\Announcement as AnnouncementModel;
use App\Models\User;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * A product announcement from Sendscape.
 *
 * The only Mailable in the app that is marketing rather than service mail, and
 * therefore the only one that carries List-Unsubscribe, a visible unsubscribe
 * footer, and a separate From identity - newsletter engagement must never be
 * able to drag transactional deliverability.
 */
class Announcement extends PlatformMail
{
    use CarriesUnsubscribe;

    public function __construct(
        public AnnouncementModel $announcement,
        public User $recipient,
    ) {}

    public function templateKey(): string
    {
        return 'news.announcement';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->recipient->name,
            'subject' => $this->announcement->subject,
            // Operator-authored HTML (superadmin only), inserted unescaped.
            'body' => $this->announcement->html,
        ];
    }

    public function envelope(): Envelope
    {
        // The newsletter address (its own reputation), signed by the founder;
        // replies go to support.
        $from = config('notifications.from.newsletter');
        $persona = app(\App\Services\MailBranding::class)->persona($this->templateKey());

        return new Envelope(
            from: $from ? new Address($from, $persona['name'] ?? config('app.name')) : null,
            replyTo: $persona ? [new Address($persona['reply_to'])] : [],
            subject: $this->renderTemplate()['subject'],
        );
    }

    public function headers(): Headers
    {
        return $this->unsubscribeHeadersFor($this->recipient);
    }

    protected function unsubscribeUrl(): ?string
    {
        return $this->unsubscribeUrlFor($this->recipient);
    }
}
