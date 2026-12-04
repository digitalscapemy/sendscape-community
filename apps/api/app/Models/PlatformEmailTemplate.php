<?php

namespace App\Models;

use App\Support\PlatformTemplateStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An operator's override of one platform email (see PlatformTemplates).
 * Null subject / preheader / html each fall back to the shipped default.
 */
class PlatformEmailTemplate extends Model
{
    protected $fillable = ['key', 'subject', 'preheader', 'html', 'enabled'];

    protected $attributes = ['enabled' => true];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => PlatformTemplateStore::flush());
        static::deleted(fn () => PlatformTemplateStore::flush());
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
