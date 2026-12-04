<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Platform-wide key-value settings, managed from the superadmin panel.
 * Every value is encrypted at rest (uniform - nothing here is queried by
 * value in SQL). A null/deleted row means "unset", which lets env config
 * act as the fallback layer.
 */
class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return [
            'value' => 'encrypted',
        ];
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::where('key', $key)->first()?->value ?? $default;
    }

    /**
     * Setting null removes the row entirely so env fallback re-applies.
     */
    public static function set(string $key, ?string $value): void
    {
        if ($value === null) {
            static::where('key', $key)->delete();

            return;
        }

        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
