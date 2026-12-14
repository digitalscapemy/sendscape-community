<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Operator-set cost and SES quota for one sending region. Read through
 * App\Services\RegionConfig, never directly on the send path (it caches).
 */
class SesRegionSetting extends Model
{
    protected $fillable = ['region', 'cost_per_1000_usd', 'max_send_rate', 'max_24h_send', 'transactional_reserve_percent', 'accepts_new_domains', 'send_mode'];

    protected function casts(): array
    {
        return [
            'cost_per_1000_usd' => 'float',
            'max_send_rate' => 'integer',
            'max_24h_send' => 'integer',
            'transactional_reserve_percent' => 'integer',
            'accepts_new_domains' => 'boolean',
        ];
    }
}
