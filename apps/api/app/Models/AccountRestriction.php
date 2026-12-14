<?php

namespace App\Models;

use App\Services\FastLane;
use App\Support\RestrictionReasons;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One pause, suspension or review, from start to lift. Pauses and
 * suspensions are opened and closed only by App\Observers\RestrictionObserver
 * (they mirror users.is_paused / suspended_at). Reviews are opened by
 * SuppressionService::openReview and closed by recovery, an operator, or a
 * pause that supersedes them.
 */
class AccountRestriction extends Model
{
    public const PAUSE = 'pause';

    public const SUSPEND = 'suspend';

    // Over the published limit: sending CONTINUES while a person decides.
    // Not appealable and never blocking - anything that gates on "an open
    // restriction" must use BLOCKING.
    public const REVIEW = 'review';

    public const BLOCKING = [self::PAUSE, self::SUSPEND];

    protected $fillable = [];

    protected static function booted(): void
    {
        // Fast lane is reviewed trust: any review, pause or suspension - from
        // whichever rail - takes it off every domain of the account. Never
        // lets a mail or audit failure break the restriction itself.
        static::created(function (AccountRestriction $r) {
            if ($r->user) {
                rescue(fn () => app(FastLane::class)->revokeAllFor(
                    $r->user,
                    match ($r->type) {
                        self::REVIEW => 'Your account went under review.',
                        self::PAUSE => 'Sending was paused on your account.',
                        default => 'Your account was suspended.',
                    },
                ), null, true);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'health_snapshot' => 'array',
            'started_at' => 'datetime',
            'lifted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function appeals(): HasMany
    {
        return $this->hasMany(Appeal::class, 'restriction_id');
    }

    public function isOpen(): bool
    {
        return $this->lifted_at === null;
    }

    /**
     * How it ended, for the history report: null while open, then
     * appeal (an approved appeal lifted it - checked first, because the
     * approving operator is also stamped in lifted_by), escalated (a review
     * a pause superseded), operator (lifted by a person), or automatic
     * (no person: a review whose rates recovered, a system unpause).
     * Expects appeals loaded when called over a list.
     */
    public function liftedVia(): ?string
    {
        if ($this->lifted_at === null) {
            return null;
        }
        if ($this->appeals->contains(fn (Appeal $a) => $a->status === Appeal::APPROVED)) {
            return 'appeal';
        }
        if ($this->type === self::REVIEW && $this->lift_reason === 'Escalated to a pause') {
            return 'escalated';
        }

        return $this->lifted_by !== null ? 'operator' : 'automatic';
    }

    /** What the customer may see. Operator evidence (details) stays out. */
    public function presentPublic(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'source' => $this->source,
            'reason' => $this->reason,
            'explanation' => RestrictionReasons::explain($this),
            'metrics' => RestrictionReasons::metrics($this),
            'fix_steps' => RestrictionReasons::fixSteps($this),
            'docs_url' => RestrictionReasons::docsUrl($this),
            'appealable' => RestrictionReasons::appealable($this),
            'started_at' => $this->started_at?->toIso8601String(),
            'lifted_at' => $this->lifted_at?->toIso8601String(),
            'lift_reason' => $this->lift_reason,
        ];
    }

    public function presentOperator(): array
    {
        return $this->presentPublic() + [
            'details' => $this->details,
            'health_snapshot' => $this->health_snapshot,
            'lifted_by' => $this->lifted_by,
        ];
    }
}
