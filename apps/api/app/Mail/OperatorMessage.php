<?php

namespace App\Mail;

use App\Models\User;
use App\Support\DashboardUrl;

/**
 * A message an operator writes by hand in superadmin > Users (a personal
 * warning before a pause, a heads-up, a request for information). The subject
 * and body are the operator's own words; the body is escaped here and only
 * line breaks become HTML, so it can never inject markup.
 */
class OperatorMessage extends PlatformMail
{
    public function __construct(
        public User $user,
        public string $messageSubject,
        public string $messageBody,
        public bool $warning = true,
    ) {}

    public function templateKey(): string
    {
        return 'account.operator_message';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'subject' => $this->messageSubject,
            'message_html' => self::toHtml($this->messageBody),
            'is_warning' => $this->warning ? '1' : '',
            'health_url' => DashboardUrl::to('/health'),
            'overview_url' => DashboardUrl::to(),
        ];
    }

    /** Escaped paragraphs; single newlines become <br>. */
    public static function toHtml(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        $paras = preg_split('/\n{2,}/', $text) ?: [];

        return implode('', array_map(
            fn ($p) => '<p>'.nl2br(e(trim($p)), false).'</p>',
            array_filter($paras, fn ($p) => trim($p) !== ''),
        ));
    }
}
