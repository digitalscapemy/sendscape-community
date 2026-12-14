<?php

namespace App\Support;

use App\Exceptions\SendRejected;
use App\Services\SendCore;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The one definition of a send request's SHAPE, shared by POST /v1/emails
 * and the batch endpoint. Structure and sizes are checked here (field-level
 * 422s, no log row); the semantics - protected headers, tag charset, base64
 * and the attachment byte budget - stay in SendCore, which logs its refusals.
 */
final class EmailPayload
{
    /** Customer headers per message. SES allows 15; the rest is headroom. */
    public const MAX_HEADERS = 10;

    public const MAX_HEADER_VALUE = 995;

    public const MAX_REPLY_TO = 10;

    public const MAX_TAGS = 10;

    public const MAX_ATTACHMENTS = SendCore::MAX_ATTACHMENTS_PER_MESSAGE;

    /** Coarse gate before SendCore decodes: 10 MiB of bytes is ~14 M base64 chars. */
    public const MAX_BASE64_CHARS = 14_000_000;

    /** Refused by extension regardless of the declared content type. */
    public const BLOCKED_EXTENSIONS = [
        'exe', 'dll', 'com', 'bat', 'cmd', 'msi', 'msp', 'scr', 'pif', 'cpl', 'hta', 'reg', 'lnk',
        'vbs', 'vbe', 'js', 'jse', 'wsf', 'wsh', 'ps1', 'psm1', 'jar', 'app', 'apk', 'dmg', 'iso',
        'sh', 'ade', 'adp', 'chm', 'ins', 'isp', 'mst', 'sct', 'shb',
    ];

    /**
     * A single string recipient is accepted for to/cc/bcc/reply_to. Wrapped
     * BEFORE validation: `x.*` rules only fire on arrays, so a scalar would
     * skip the email rule and reach SES as a 502 instead of a 422.
     */
    public static function normalise(array $input): array
    {
        foreach (['to', 'cc', 'bcc', 'reply_to'] as $field) {
            if (array_key_exists($field, $input) && $input[$field] !== null && ! is_array($input[$field])) {
                $input[$field] = [$input[$field]];
            }
        }

        return $input;
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(bool $allowAttachments = true): array
    {
        $max = SendCore::MAX_RECIPIENTS_PER_MESSAGE;

        $rules = [
            // Exactly one mailbox ("Name <a@x>" or a@x): a list such as
            // 'ceo@victim.com,me@mine.com' is a field error, never a send.
            'from' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_string($value) && SendCore::parseSender($value)[0] === '') {
                    $fail('The from field must be exactly one email address, optionally with a display name ("Name <you@yourdomain.com>").');
                }
            }],
            'to' => ['required', 'array', 'min:1', "max:{$max}"],
            'to.*' => ['required', 'string', 'email'],
            'cc' => ['nullable', 'array', "max:{$max}"],
            'cc.*' => ['required', 'string', 'email'],
            'bcc' => ['nullable', 'array', "max:{$max}"],
            'bcc.*' => ['required', 'string', 'email'],
            'subject' => ['required', 'string', 'max:255'],
            // Body caps match BroadcastController: a bound on what one request
            // can make an FPM worker hold in memory, well above any real email.
            'html' => ['nullable', 'string', 'max:512000'],
            'text' => ['nullable', 'string', 'max:512000'],
            'reply_to' => ['nullable', 'array', 'max:'.self::MAX_REPLY_TO],
            'reply_to.*' => ['required', 'string', 'email'],
            'headers' => ['nullable', 'array', 'max:'.self::MAX_HEADERS],
            'headers.*' => ['required', 'string', 'max:'.self::MAX_HEADER_VALUE],
            'tags' => ['nullable', 'array', 'max:'.self::MAX_TAGS],
            'tags.*' => ['required', 'array'],
            'tags.*.name' => ['required', 'string', 'max:256'],
            'tags.*.value' => ['required', 'string', 'max:256'],
        ];

        if ($allowAttachments) {
            $rules += [
                'attachments' => ['nullable', 'array', 'max:'.self::MAX_ATTACHMENTS],
                'attachments.*' => ['required', 'array'],
                'attachments.*.filename' => ['required', 'string', 'max:255'],
                // Exactly one of content (base64), path (https URL, fetched
                // once by AttachmentFetcher at send time - never stored) or
                // upload_id (a ready App\Models\Upload of this account).
                'attachments.*.content' => ['required_without_all:attachments.*.path,attachments.*.upload_id', 'prohibits:attachments.*.path,attachments.*.upload_id', 'string', 'max:'.self::MAX_BASE64_CHARS],
                'attachments.*.path' => ['required_without_all:attachments.*.content,attachments.*.upload_id', 'prohibits:attachments.*.upload_id', 'string', 'max:2048'],
                'attachments.*.upload_id' => ['nullable', 'string', 'max:40'],
                'attachments.*.content_type' => ['nullable', 'string', 'max:78'],
                'attachments.*.content_id' => ['nullable', 'string', 'max:78'],
            ];
        }

        return $rules;
    }

    /**
     * Validated, SendCore-shaped payload.
     *
     * @throws ValidationException field errors (Laravel's standard 422 shape)
     * @throws SendRejected the pre-send refusals that carry a machine code
     */
    public static function validate(array $input, bool $allowAttachments = true): array
    {
        $data = Validator::make(self::normalise($input), self::rules($allowAttachments))->validate();

        if (empty($data['html']) && empty($data['text'])) {
            throw SendRejected::missingBody();
        }

        // The merged cap, before a rejected row would be written for it.
        $recipients = count($data['to']) + count($data['cc'] ?? []) + count($data['bcc'] ?? []);
        if ($recipients > SendCore::MAX_RECIPIENTS_PER_MESSAGE) {
            throw SendRejected::tooManyRecipients(SendCore::MAX_RECIPIENTS_PER_MESSAGE);
        }

        // headers must be an object of name: value, not a list.
        if (! empty($data['headers']) && array_is_list($data['headers'])) {
            throw SendRejected::invalidHeader('(list)', 'must be an object of name: value pairs');
        }

        foreach ($data['attachments'] ?? [] as $attachment) {
            $extension = strtolower(pathinfo(rtrim((string) $attachment['filename'], '.'), PATHINFO_EXTENSION));
            if (in_array($extension, self::BLOCKED_EXTENSIONS, true)) {
                throw SendRejected::attachmentTypeNotAllowed((string) $attachment['filename']);
            }
        }

        return $data;
    }
}
