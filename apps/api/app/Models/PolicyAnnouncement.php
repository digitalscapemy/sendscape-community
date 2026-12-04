<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One "we updated our policy" email run - the proof that notice was given. */
class PolicyAnnouncement extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'policy' => $this->policy,
            'version' => $this->version,
            'summary' => $this->summary,
            'recipients' => $this->recipients,
            'sent_by' => $this->sender?->email,
            'sent_at' => $this->sent_at?->toIso8601String(),
        ];
    }
}
