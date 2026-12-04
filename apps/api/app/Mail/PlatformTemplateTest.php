<?php

namespace App\Mail;

use App\Support\PlatformTemplates;

/**
 * A superadmin's test copy of one platform template: sample values, the
 * operator's unsaved edits, "[TEST]" in the subject. Never disabled - testing
 * a switched-off template is exactly when you want to see it.
 */
class PlatformTemplateTest extends PlatformMail
{
    public function __construct(public string $key, public array $draft = []) {}

    public function templateKey(): string
    {
        return $this->key;
    }

    public function templateVars(): array
    {
        return PlatformTemplates::samples($this->key);
    }

    protected function templateDraft(): array
    {
        return $this->draft;
    }

    public function templateEnabled(): bool
    {
        return true;
    }

    public function envelope(): \Illuminate\Mail\Mailables\Envelope
    {
        return new \Illuminate\Mail\Mailables\Envelope(subject: '[TEST] '.$this->renderTemplate()['subject']);
    }
}
