<?php

namespace App\Models;

use App\Support\SegmentQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContactSegment extends Model
{
    protected $fillable = ['user_id', 'name', 'rules'];

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function broadcasts(): HasMany
    {
        return $this->hasMany(Broadcast::class, 'segment_id');
    }

    /** Whoever matches RIGHT NOW (subscribed or not - the audience adds that). */
    public function contactsQuery(): Builder
    {
        return SegmentQuery::apply($this->user->contacts()->getQuery(), $this->rules ?? []);
    }

    public function present(): array
    {
        try {
            $count = $this->contacts_count ?? $this->contactsQuery()->count();
        } catch (\Throwable) {
            $count = null; // rules no longer compile (edited outside the API)
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'rules' => $this->rules,
            'contacts_count' => $count,
            'created_at' => $this->created_at,
        ];
    }
}
