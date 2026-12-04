<?php

namespace App\Support;

use App\Models\PlatformEmailTemplate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cached read side of platform_email_templates. Every platform email reads
 * this at queue time (enabled?) and again at render time, so it is one
 * rememberForever map flushed by the model, never a query per mail.
 *
 * Any failure - no table yet, cache down, DB down - degrades to "no
 * overrides", i.e. the shipped defaults. A broken override store must never
 * stop a password reset from going out.
 */
class PlatformTemplateStore
{
    public const CACHE_KEY = 'platform-email-templates:v1';

    /** @return array<string, array{subject: ?string, preheader: ?string, html: ?string, enabled: bool, updated_at: ?string, updated_by: ?int}> */
    public static function overrides(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => PlatformEmailTemplate::query()->get()
                ->mapWithKeys(fn (PlatformEmailTemplate $t) => [$t->key => [
                    'subject' => $t->subject,
                    'preheader' => $t->preheader,
                    'html' => $t->html,
                    'enabled' => (bool) $t->enabled,
                    'updated_at' => $t->updated_at?->toIso8601String(),
                    'updated_by' => $t->updated_by,
                ]])->all());
        } catch (Throwable $e) {
            Log::warning('platform email templates unavailable, using defaults', ['error' => $e->getMessage()]);

            return [];
        }
    }

    public static function find(string $key): ?array
    {
        return self::overrides()[$key] ?? null;
    }

    /** A template the operator may not disable is always enabled, whatever the row says. */
    public static function enabled(string $key): bool
    {
        if (! PlatformTemplates::exists($key) || ! PlatformTemplates::get($key)['can_disable']) {
            return true;
        }

        return self::find($key)['enabled'] ?? true;
    }

    public static function flush(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable $e) {
            Log::warning('platform email templates: cache flush failed', ['error' => $e->getMessage()]);
        }
    }
}
