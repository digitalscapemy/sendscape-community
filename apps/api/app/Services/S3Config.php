<?php

namespace App\Services;

use App\Models\Domain;
use App\Models\Setting;

/**
 * Amazon S3 - where received mail lands (SES writes it) and is stored. The
 * GoogleAuthConfig resolution model: superadmin-saved DB settings win, env is the
 * fallback (SES_INBOUND_BUCKET, SNS_INBOUND_TOPIC_ARN).
 *
 * The keys are optional: blank means the AWS keys SES already sends with
 * (AWS_ACCESS_KEY_ID). A dedicated key scoped to this bucket is tidier.
 *
 * The region is not editable here: it is the inbound region, which also sets
 * every domain's MX host, and the bucket must live in it.
 */
class S3Config
{
    public function bucket(): ?string
    {
        return Setting::get('s3.bucket') ?: config('services.ses.inbound.bucket');
    }

    /** The SNS topic the receipt rule notifies (SnsController accepts it). */
    public function topicArn(): ?string
    {
        return Setting::get('s3.topic_arn') ?: config('services.sns.inbound_topic_arn');
    }

    public function accessKeyId(): ?string
    {
        return Setting::get('s3.access_key_id') ?: config('services.ses.key');
    }

    public function secretAccessKey(): ?string
    {
        return Setting::get('s3.secret_access_key') ?: config('services.ses.secret');
    }

    public function region(): string
    {
        return Domain::inboundRegion();
    }

    public function hasOwnKeys(): bool
    {
        return (bool) (Setting::get('s3.access_key_id') && Setting::get('s3.secret_access_key'));
    }

    public function configured(): bool
    {
        return (bool) ($this->bucket() && $this->topicArn());
    }

    /** The disk config for Storage::build(). */
    public function diskConfig(): array
    {
        return [
            'driver' => 's3',
            'key' => $this->accessKeyId(),
            'secret' => $this->secretAccessKey(),
            'region' => $this->region(),
            'bucket' => $this->bucket(),
            'throw' => true,
            'report' => false,
        ];
    }

    /** Superadmin GET payload. The secret is write-only: only has_* booleans. */
    public function status(): array
    {
        return [
            'configured' => $this->configured(),
            'bucket' => $this->bucket(),
            'topic_arn' => $this->topicArn(),
            'region' => $this->region(),
            'has_own_keys' => $this->hasOwnKeys(),
            'has_access_key_id' => (bool) Setting::get('s3.access_key_id'),
            'has_secret_access_key' => (bool) Setting::get('s3.secret_access_key'),
            'source' => Setting::get('s3.bucket') ? 'database' : (config('services.ses.inbound.bucket') ? 'env' : 'unconfigured'),
        ];
    }
}
