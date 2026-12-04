<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One received event: the log behind the Events page and each run's trigger. */
class ContactEvent extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'email', 'name', 'payload', 'source', 'occurred_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'occurred_at' => 'datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'contact_id' => $this->contact_id,
            'payload' => (object) ($this->payload ?? []),
            'source' => $this->source,
            'occurred_at' => $this->occurred_at,
        ];
    }
}
