<?php

namespace App\Mail;

use App\Support\PlatformTemplateRenderer;
use App\Support\PlatformTemplateStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Base for every email Sendscape sends as itself.
 *
 * A subclass names its template (App\Support\PlatformTemplates) and supplies
 * flat string values; the subject and body come from the operator's override
 * when there is one, the shipped default otherwise. Rendering happens when
 * the queue worker sends, so an edit applies to mail already queued.
 */
abstract class PlatformMail extends Mailable implements ShouldQueue
{
    abstract public function templateKey(): string;

    /** @return array<string, scalar|null> */
    abstract public function templateVars(): array;

    /** Product mail sets this; transactional mail has no unsubscribe line. */
    protected function unsubscribeUrl(): ?string
    {
        return null;
    }

    /** Whether the operator has switched this email off (checked by PlatformMailer). */
    public function templateEnabled(): bool
    {
        return PlatformTemplateStore::enabled($this->templateKey());
    }

    /** @return array{subject: string, preheader: string, body: string, html: string} */
    public function renderTemplate(): array
    {
        return app(PlatformTemplateRenderer::class)->render(
            $this->templateKey(),
            $this->templateVars(),
            $this->templateDraft(),
            $this->unsubscribeUrl(),
        );
    }

    /** Unsaved edits to render instead of the stored template (test sends). */
    protected function templateDraft(): array
    {
        return [];
    }

    public function envelope(): Envelope
    {
        $persona = app(\App\Services\MailBranding::class)->persona($this->templateKey());

        return new Envelope(
            from: $persona ? new \Illuminate\Mail\Mailables\Address($persona['email'], $persona['name']) : null,
            replyTo: $persona ? [new \Illuminate\Mail\Mailables\Address($persona['reply_to'])] : [],
            subject: $this->renderTemplate()['subject'],
        );
    }

    public function content(): Content
    {
        return new Content(htmlString: $this->renderTemplate()['html']);
    }

    /** Thousands-separated integer for copy ("12,480"). */
    protected static function num(int|float|null $n): string
    {
        return number_format((float) ($n ?? 0));
    }
}
