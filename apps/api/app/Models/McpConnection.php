<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An AI assistant connected over OAuth: which person approved it and which
 * account it acts on. See the create_mcp_connections migration.
 */
class McpConnection extends Model
{
    protected $fillable = ['oauth_client_id', 'user_id', 'account_user_id', 'client_name', 'last_used_at'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_user_id');
    }
}
