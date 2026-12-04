<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's SES tenant stamps in one NON-default region. The default region's
 * stamps stay on the users row; read both through User::sesStamps().
 */
class UserSesRegion extends Model
{
    protected $fillable = ['user_id', 'region', 'tenant_at', 'config_set', 'suppression_scope'];

    protected function casts(): array
    {
        return [
            'tenant_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
