<?php

namespace App\Support;

use App\Models\InboundEmail;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\Message;

/**
 * Raw MIME -> the fields an inbound email row stores, and back to one
 * attachment's bytes on request. The only place the MIME parser is used.
 */
class InboundMime
{
    /** Headers kept on the row (the full set stays in the raw message). */
    protected const MAX_HEADERS = 100;

    /**
     * @return array{
     *   message_id: ?string, from_address: ?string, from_name: ?string,
     *   to: list<string>, cc: list<string>, reply_to: list<string>, subject: ?string,
     *   text_body: ?string, html_body: ?string, body_truncated: bool,
     *   headers: array<string, string>, attachments: list<array<string, mixed>>,
     *   attachment_contents: list<array{content: string, content_type: string}>
     * }
     */
    public static function parse(string $raw): array
    {
        $message = Message::from($raw, false);

        $text = $message->getTextContent();
        $html = $message->getHtmlContent();
        $truncated = strlen((string) $text) > InboundEmail::BODY_LIMIT || strlen((string) $html) > InboundEmail::BODY_LIMIT;

        $from = $message->getHeader('from');

        // Bytes read once, here: the metadata goes on the row, the bytes to
        // object storage (InboundStorage::archiveToR2), never the database.
        $attachments = [];
        $contents = [];
        foreach ($message->getAllAttachmentParts() as $part) {
            $bytes = (string) $part->getBinaryContentStream()?->getContents();
            $type = strtolower($part->getContentType('application/octet-stream'));
            $attachments[] = [
                'filename' => self::clean($part->getFilename(), 255),
                'content_type' => $type,
                'size' => strlen($bytes),
                'content_id' => self::clean(trim((string) $part->getContentId(), '<>') ?: null, 255),
                'inline' => strtolower((string) $part->getContentDisposition()) === 'inline',
            ];
            $contents[] = ['content' => $bytes, 'content_type' => $type];
        }

        return [
            'message_id' => self::clean($message->getHeaderValue('message-id'), 998),
            'from_address' => $from instanceof AddressHeader ? self::lower($from->getEmail()) : null,
            'from_name' => $from instanceof AddressHeader ? self::clean($from->getPersonName(), 255) : null,
            'to' => self::addresses($message, 'to'),
            'cc' => self::addresses($message, 'cc'),
            'reply_to' => self::addresses($message, 'reply-to'),
            'subject' => self::clean($message->getSubject(), 998),
            'text_body' => $text === null ? null : mb_strcut($text, 0, InboundEmail::BODY_LIMIT),
            'html_body' => $html === null ? null : mb_strcut($html, 0, InboundEmail::BODY_LIMIT),
            'body_truncated' => $truncated,
            'headers' => self::headers($message),
            'attachments' => $attachments,
            'attachment_contents' => $contents,
        ];
    }

    /**
     * One attachment by its position in the stored list, or null.
     *
     * @return array{filename: string, content_type: string, content: string}|null
     */
    public static function attachment(string $raw, int $index): ?array
    {
        $part = Message::from($raw, false)->getAttachmentPart($index);

        if ($part === null) {
            return null;
        }

        return [
            'filename' => self::clean($part->getFilename(), 255) ?: "attachment-{$index}",
            'content_type' => strtolower($part->getContentType('application/octet-stream')),
            'content' => (string) $part->getBinaryContentStream()?->getContents(),
        ];
    }

    /** @return list<string> */
    protected static function addresses(IMessage $message, string $name): array
    {
        $header = $message->getHeader($name);

        if (! $header instanceof AddressHeader) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($a) => self::lower($a->getEmail()),
            $header->getAddresses(),
        )));
    }

    /** @return array<string, string> lowercase name => decoded value (repeats joined) */
    protected static function headers(IMessage $message): array
    {
        $out = [];

        foreach (array_slice($message->getAllHeaders(), 0, self::MAX_HEADERS) as $header) {
            $name = strtolower($header->getName());
            $value = self::clean($header->getRawValue(), 4000) ?? '';
            $out[$name] = isset($out[$name]) ? $out[$name]."\n".$value : $value;
        }

        return $out;
    }

    protected static function lower(?string $value): ?string
    {
        $value = $value === null ? null : strtolower(trim($value));

        return $value === '' ? null : $value;
    }

    /** Strip control characters (a header value must never carry a newline into a UI or CSV) and cap. */
    protected static function clean(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', str_replace(["\r\n", "\r", "\n", "\t"], ' ', $value)) ?? '');

        return $value === '' ? null : mb_strcut($value, 0, $max);
    }
}
