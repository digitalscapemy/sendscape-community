<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Anthropic (Claude) credentials for "Build with AI" in the automation
 * editor. Same resolution model as GoogleAuthConfig: superadmin-saved settings
 * win, env is the fallback, the key is write-only.
 */
class AnthropicConfig
{
    public const DEFAULT_MODEL = 'claude-opus-5-5';

    public function apiKey(): ?string
    {
        return Setting::get('anthropic.api_key') ?: config('services.anthropic.api_key');
    }

    public function model(): string
    {
        return Setting::get('anthropic.model') ?: config('services.anthropic.model') ?: self::DEFAULT_MODEL;
    }

    public function enabledFlag(): bool
    {
        $flag = Setting::get('anthropic.enabled');

        if ($flag !== null) {
            return $flag === '1';
        }

        return (bool) config('services.anthropic.api_key');
    }

    public function available(): bool
    {
        return $this->enabledFlag() && (bool) $this->apiKey();
    }

    public function status(): array
    {
        return [
            'enabled' => $this->enabledFlag(),
            'configured' => (bool) $this->apiKey(),
            'has_api_key' => (bool) $this->apiKey(),
            'model' => $this->model(),
            'source' => Setting::get('anthropic.api_key') ? 'database' : (config('services.anthropic.api_key') ? 'env' : 'unconfigured'),
        ];
    }
}
