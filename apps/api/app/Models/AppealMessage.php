<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppealMessage extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return ['from_operator' => 'boolean'];
    }

    public function appeal(): BelongsTo
    {
        return $this->belongsTo(Appeal::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function present(bool $operator = false): array
    {
        return [
            'id' => $this->id,
            'from_operator' => $this->from_operator,
            // The customer sees the team, never the individual operator
            // (same rule as SecurityEvent::present).
            'author' => $this->from_operator
                ? ($operator ? $this->author?->email : 'Sendscape Trust & Safety')
                : $this->author?->name,
            'body' => $this->body,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
