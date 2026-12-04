<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Announcement extends Model
{
    protected $fillable = ['subject', 'html'];

    /**
     * Restated app-side, not just as a column default: SQLite rebuilds the
     * table on ALTER and has dropped defaults before, and a freshly created
     * instance must report its own status without a round trip.
     */
    protected $attributes = [
        'status' => 'draft',
        'total_recipients' => 0,
        'sent_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'total_recipients' => 'integer',
            'sent_count' => 'integer',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(AnnouncementRecipient::class);
    }

    /**
     * Who this goes to: everyone who opted in and is still a real account.
     *
     * Opt-in is re-checked per send by PlatformMailer, so someone who
     * unsubscribes mid-send is dropped without re-snapshotting the audience.
     */
    public static function audienceQuery()
    {
        return User::query()
            ->whereNull('purged_at')
            ->where('notify_product_news', true)
            ->whereNotNull('newsletter_unsubscribe_token');
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'subject' => $this->subject,
            'html' => $this->html,
            'status' => $this->status,
            'total_recipients' => $this->total_recipients,
            'sent_count' => $this->sent_count,
            'error' => $this->error,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'author' => $this->author?->name,
        ];
    }
}
