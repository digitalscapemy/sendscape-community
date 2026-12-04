<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A named custom event with an optional flat payload schema. Sending an event
 * does NOT require a definition - one only adds validation.
 */
class EventDefinition extends Model
{
    /** Built-in events live under this prefix; customers cannot define or send them. */
    public const RESERVED_PREFIX = 'sendscape:';

    public const SCHEMA_TYPES = ['string', 'number', 'boolean', 'date'];

    public const BUILT_INS = [
        'sendscape:contact.created',
        'sendscape:email.opened',
        'sendscape:email.clicked',
    ];

    public const NAME_PATTERN = '/^[A-Za-z0-9_.:\-]{1,120}$/';

    protected $fillable = ['user_id', 'name', 'schema'];

    protected function casts(): array
    {
        return ['schema' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function present(): array
    {
        return [
            'object' => 'event',
            'id' => $this->id,
            'name' => $this->name,
            'schema' => $this->schema ? (object) $this->schema : null,
            'created_at' => $this->created_at,
        ];
    }
}
