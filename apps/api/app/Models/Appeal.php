<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A customer asking for a pause or suspension to be lifted. */
class Appeal extends Model
{
    public const PENDING = 'pending';

    public const NEEDS_INFO = 'needs_info';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    /** Statuses that still await a decision. */
    public const OPEN = [self::PENDING, self::NEEDS_INFO];

    public const STATUSES = [self::PENDING, self::NEEDS_INFO, self::APPROVED, self::REJECTED, self::WITHDRAWN];

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'remediation' => 'array',
            'health_snapshot' => 'array',
            'probation' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    /** APL-XXXXXX, no 0/O/1/I so it survives being read out over email. */
    public static function newReference(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $ref = 'APL-';
            for ($i = 0; $i < 6; $i++) {
                $ref .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (self::where('reference', $ref)->exists());

        return $ref;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function restriction(): BelongsTo
    {
        return $this->belongsTo(AccountRestriction::class, 'restriction_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AppealMessage::class)->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function present(bool $withMessages = false, bool $operator = false): array
    {
        $out = [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status,
            'cause' => $this->cause,
            'remediation' => $this->remediation ?? [],
            'consent_evidence' => $this->consent_evidence,
            'decision_reason' => $this->decision_reason,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'probation' => $this->probation,
            'submitted_by' => $this->submitter?->name,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'restriction' => $this->restriction
                ? ($operator ? $this->restriction->presentOperator() : $this->restriction->presentPublic())
                : null,
        ];

        if ($withMessages) {
            $out['messages'] = $this->messages->map(fn (AppealMessage $m) => $m->present($operator))->all();
        }

        if ($operator) {
            $out['health_snapshot'] = $this->health_snapshot;
            $out['decided_by'] = $this->decider?->email;
        }

        return $out;
    }
}
