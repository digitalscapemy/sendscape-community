<?php

namespace App\Models;

use App\Support\BroadcastHtml;
use App\Support\MergeTags;
use App\Support\SegmentQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Broadcast extends Model
{
    protected $fillable = [
        'user_id', 'domain_id', 'status', 'from_address', 'from_name', 'reply_to',
        'subject', 'html', 'editor_mode', 'audience_type', 'segment_id',
    ];

    /**
     * App-side defaults so a freshly created model reads correctly without a
     * refresh (and survives SQLite's table-rebuild-on-ALTER quirk).
     */
    protected $attributes = [
        'status' => 'draft',
        'editor_mode' => 'rich',
        'audience_type' => 'all',
        'total_recipients' => 0,
        'sent_count' => 0,
        'failed_count' => 0,
        'skipped_count' => 0,
        'stage' => 0,
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'total_recipients' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'skipped_count' => 'integer',
            'stage' => 'integer',
            'stage_completed_at' => 'datetime',
            'staged_since' => 'datetime',
            'resume_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * How long the send took: start to finish once done, start to now while
     * still sending. Null when it never started (draft, scheduled) or for a
     * scheduled broadcast refused at fire time (finished, never started).
     */
    public function durationSeconds(): ?int
    {
        if (! $this->started_at) {
            return null;
        }

        $end = $this->status === 'sending' ? now() : $this->sent_at;

        return $end ? max(0, (int) $this->started_at->diffInSeconds($end, true)) : null;
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(ContactGroup::class, 'broadcast_contact_group');
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(ContactSegment::class, 'segment_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(BroadcastRecipient::class);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isScheduled(): bool
    {
        return $this->status === 'scheduled';
    }

    /** Preview and test send: anything not yet handed to the fan-out. */
    public function canBeTested(): bool
    {
        return in_array($this->status, ['draft', 'scheduled'], true);
    }

    /**
     * The exact subject and HTML one recipient receives - the ONE render path,
     * shared by the fan-out job, the preview and the test send so they can
     * never disagree. Subject is rendered raw (a header, not HTML); the body
     * goes through BroadcastHtml::finalize with the same merge values.
     *
     * @return array{subject: string, html: string}
     */
    public function renderFor(?Contact $contact, string $unsubscribeUrl, bool $freeTier): array
    {
        $values = MergeTags::valuesFor($contact, $unsubscribeUrl);

        return [
            'subject' => MergeTags::render($this->subject ?? '', $values, escapeHtml: false),
            'html' => BroadcastHtml::finalize($this->html ?? '', $this->editor_mode, $unsubscribeUrl, $freeTier, $values),
        ];
    }

    /**
     * The audience for a (type, groups, segment) selection: the account's
     * subscribed contacts, narrowed to the groups or the segment. One builder
     * shared by the compose-page count, the send-click rails and the snapshot,
     * so the number the customer saw is the number that goes out.
     *
     * A segment that is missing (deleted, or never the account's) matches
     * nothing - never everyone.
     *
     * @param  list<int>  $groupIds
     */
    public static function audienceFor(User $user, string $type, array $groupIds = [], ?ContactSegment $segment = null): Builder
    {
        $query = $user->contacts()->getQuery()->whereNull('contacts.unsubscribed_at');

        if ($type === 'groups') {
            $query->whereHas('groups', fn ($q) => $q->whereIn('contact_groups.id', $groupIds));
        } elseif ($type === 'segment') {
            if (! $segment || $segment->user_id !== $user->id) {
                $query->whereRaw('0 = 1');
            } else {
                SegmentQuery::apply($query, $segment->rules ?? []);
            }
        }

        return $query;
    }

    /**
     * The audience this broadcast targets RIGHT NOW. Snapshotted into
     * broadcast_recipients when the send starts.
     */
    public function audienceQuery(): Builder
    {
        return static::audienceFor(
            $this->user,
            $this->audience_type,
            $this->groups()->pluck('contact_groups.id')->all(),
            $this->segment,
        );
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'from_address' => $this->from_address,
            'from_name' => $this->from_name,
            'reply_to' => $this->reply_to,
            'subject' => $this->subject,
            'html' => $this->html,
            'editor_mode' => $this->editor_mode,
            'audience_type' => $this->audience_type,
            'group_ids' => $this->groups->pluck('id')->values(),
            'segment_id' => $this->segment_id,
            'total_recipients' => $this->total_recipients,
            'sent_count' => $this->sent_count,
            'failed_count' => $this->failed_count,
            'skipped_count' => $this->skipped_count,
            'error' => $this->error,
            // Staged sending (StagedSending): which wave, and whether it is
            // waiting for the last wave's results. Null = not staged.
            'staging' => \App\Services\StagedSending::present($this),
            'sent_at' => $this->sent_at,
            'scheduled_at' => $this->scheduled_at,
            'started_at' => $this->started_at,
            'created_at' => $this->created_at,
        ];
    }
}
