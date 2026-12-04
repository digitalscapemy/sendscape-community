<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ContactGroup extends Model
{
    protected $fillable = [
        'user_id', 'name',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'contact_group_members');
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'contacts_count' => $this->contacts_count ?? $this->contacts()->count(),
            'created_at' => $this->created_at,
        ];
    }
}
