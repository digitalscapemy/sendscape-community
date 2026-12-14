<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer asking for fast lane on one sending domain, with the evidence
 * an operator reviews (App\Services\FastLane). The grant itself lives on
 * domains.fast_lane_at; this row is the history.
 */
class FastLaneRequest extends Model
{
    public const USE_CASES = ['transactional', 'notifications', 'marketing', 'other'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'daily_volume' => 'integer',
            'peak_per_hour' => 'integer',
            'reviewed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class)->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    /** The customer's view: their own answers and the decision, never the reviewer. */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'domain_id' => $this->domain_id,
            'status' => $this->status,
            'use_case' => $this->use_case,
            'use_case_detail' => $this->use_case_detail,
            'daily_volume' => $this->daily_volume,
            'peak_per_hour' => $this->peak_per_hour,
            'list_source' => $this->list_source,
            'unsubscribe' => $this->unsubscribe,
            'website_url' => $this->website_url,
            'sample_subject' => $this->sample_subject,
            'sample_body' => $this->sample_body,
            'review_note' => $this->review_note,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'revoke_reason' => $this->revoke_reason,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** The operator's view: everything plus who and which account. */
    public function presentForOperator(): array
    {
        return $this->present() + [
            'domain' => $this->domain?->domain,
            'user' => $this->user ? [
                'id' => $this->user->id, 'name' => $this->user->name, 'email' => $this->user->email,
                'plan' => $this->user->plan, 'marketing_plan' => $this->user->marketing_plan,
                'created_at' => $this->user->created_at?->toIso8601String(),
            ] : null,
            'reviewer' => $this->reviewer?->name,
        ];
    }
}
