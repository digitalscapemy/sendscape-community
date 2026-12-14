<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Cloudflare R2 - an OPTIONAL archive for received mail. The GoogleAuthConfig
 * resolution model: superadmin-saved DB settings win, env is the fallback.
 *
 * Received mail lives on S3 by default (the bucket SES writes to; downloads
 * are presigned S3 links, paid as AWS egress). Connecting R2 moves the
 * archive there for zero egress fees; nothing else changes.
 */
class R2Config
{
    public function accountId(): ?string
    {
        return Setting::get('r2.account_id') ?: config('services.r2.account_id');
    }

    public function accessKeyId(): ?string
    {
        return Setting::get('r2.access_key_id') ?: config('services.r2.access_key_id');
    }

    public function secretAccessKey(): ?string
    {
        return Setting::get('r2.secret_access_key') ?: config('services.r2.secret_access_key');
    }

    public function bucket(): ?string
    {
        return Setting::get('r2.bucket') ?: config('services.r2.bucket');
    }

    public function endpoint(): ?string
    {
        return $this->accountId() ? 'https://'.$this->accountId().'.r2.cloudflarestorage.com' : null;
    }

    public function configured(): bool
    {
        return (bool) ($this->accountId() && $this->accessKeyId() && $this->secretAccessKey() && $this->bucket());
    }

    /** Once saved, the DB row governs; before that, env credentials imply enabled. */
    public function enabledFlag(): bool
    {
        $flag = Setting::get('r2.enabled');

        if ($flag !== null) {
            return $flag === '1';
        }

        return $this->configured();
    }

    public function available(): bool
    {
        return $this->enabledFlag() && $this->configured();
    }

    /** The disk config for Storage::build() - R2 speaks the S3 API. */
    public function diskConfig(): array
    {
        return [
            'driver' => 's3',
            'key' => $this->accessKeyId(),
            'secret' => $this->secretAccessKey(),
            'region' => 'auto',
            'bucket' => $this->bucket(),
            'endpoint' => $this->endpoint(),
            'use_path_style_endpoint' => true,
            'throw' => true,
            'report' => false,
        ];
    }

    /** Superadmin GET payload. The secret is write-only: only has_* booleans. */
    public function status(): array
    {
        return [
            'enabled' => $this->enabledFlag(),
            'configured' => $this->configured(),
            'account_id' => $this->accountId(),
            'bucket' => $this->bucket(),
            'has_access_key_id' => (bool) $this->accessKeyId(),
            'has_secret_access_key' => (bool) $this->secretAccessKey(),
            'source' => Setting::get('r2.account_id') ? 'database' : (config('services.r2.account_id') ? 'env' : 'unconfigured'),
        ];
    }
}
