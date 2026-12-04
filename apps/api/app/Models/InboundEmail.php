<?php

namespace App\Models;

use App\Services\InboundStorage;
use App\Support\AccountTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message received on one of a customer's domains (see the
 * inbound_emails migration for the one-row-per-domain rule). Written only by
 * ProcessInboundEmail.
 */
class InboundEmail extends Model
{
    /** Stored text/html bodies are capped at this many bytes each. */
    public const BODY_LIMIT = 512000;

    /** What a webhook payload carries of each body (the API has the full stored body). */
    public const WEBHOOK_BODY_LIMIT = 40000;

    public const DROP_REASONS = ['address_not_accepted', 'quota_exceeded', 'virus', 'account_suspended'];

    protected $guarded = ['id'];

    protected $hidden = ['storage', 'storage_key'];

    protected function casts(): array
    {
        return [
            'to' => 'array',
            'cc' => 'array',
            'reply_to' => 'array',
            'recipients' => 'array',
            'headers' => 'array',
            'attachments' => 'array',
            'body_truncated' => 'boolean',
            'size_bytes' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function isDropped(): bool
    {
        return $this->status === 'dropped';
    }

    /**
     * The ONE public shape: API, webhooks, MCP. Never user_id, never a storage
     * key, never attachment bytes. With $withUrls, each attachment and the
     * original message carry a presigned download_url straight to object
     * storage (Cloudflare R2), valid InboundStorage::URL_MINUTES - fetch the
     * email again for fresh ones.
     *
     * @return array<string, mixed>
     */
    public function presentPublic(bool $bodies = true, ?int $bodyLimit = null, bool $withUrls = false): array
    {
        $storage = $withUrls ? app(InboundStorage::class) : null;

        $body = function (?string $value) use ($bodies, $bodyLimit): ?string {
            if (! $bodies || $value === null) {
                return null;
            }

            return $bodyLimit !== null ? mb_strcut($value, 0, $bodyLimit) : $value;
        };

        return [
            'id' => $this->id,
            'object' => 'received_email',
            'domain' => $this->domain,
            'domain_id' => $this->domain_id,
            'status' => $this->status,
            'drop_reason' => $this->drop_reason,
            'message_id' => $this->message_id,
            'from' => $this->from_address,
            'from_name' => $this->from_name,
            'to' => array_values($this->to ?? []),
            'cc' => array_values($this->cc ?? []),
            'reply_to' => array_values($this->reply_to ?? []),
            'recipients' => array_values($this->recipients ?? []),
            'subject' => $this->subject,
            'text' => $body($this->text_body),
            'html' => $body($this->html_body),
            'truncated' => $this->body_truncated || ($bodyLimit !== null && $bodies && (
                strlen((string) $this->text_body) > $bodyLimit || strlen((string) $this->html_body) > $bodyLimit
            )),
            'headers' => $bodies ? (object) ($this->headers ?? []) : null,
            'attachments' => collect($this->attachments ?? [])->values()->map(fn (array $a, int $i) => [
                'index' => $i,
                'filename' => $a['filename'] ?? null,
                'content_type' => $a['content_type'] ?? null,
                'size' => (int) ($a['size'] ?? 0),
                'content_id' => $a['content_id'] ?? null,
                'inline' => (bool) ($a['inline'] ?? false),
            ] + ($storage ? ['download_url' => $storage->attachmentUrl($this, $i)] : []))->all(),
            'raw_download_url' => $storage?->rawUrl($this),
            'size' => (int) $this->size_bytes,
            'spam_verdict' => $this->spam_verdict,
            'virus_verdict' => $this->virus_verdict,
            'spf_verdict' => $this->spf_verdict,
            'dkim_verdict' => $this->dkim_verdict,
            'dmarc_verdict' => $this->dmarc_verdict,
            'received_at' => AccountTime::iso($this->received_at, $this->user_id),
        ];
    }

    /** The list-row shape: everything but bodies and headers. */
    public function presentSummary(): array
    {
        return $this->presentPublic(bodies: false);
    }
}
