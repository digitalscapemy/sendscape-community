<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationRun extends Model
{
    public const ACTIVE = ['running', 'waiting'];

    public const STATUSES = ['running', 'waiting', 'completed', 'failed', 'cancelled'];

    protected $fillable = [
        'user_id', 'automation_id', 'version_id', 'contact_id', 'contact_event_id', 'status',
        'current_step_key', 'wake_at', 'waiting_for', 'context', 'error', 'started_at', 'completed_at',
    ];

    protected $attributes = ['status' => 'running'];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'wake_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(AutomationVersion::class, 'version_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AutomationRunStep::class, 'run_id')->orderBy('id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function present(bool $withSteps = false): array
    {
        $out = [
            'object' => 'automation_run',
            'id' => $this->id,
            'automation_id' => $this->automation_id,
            'status' => $this->status,
            'contact' => $this->contact ? ['id' => $this->contact->id, 'email' => $this->contact->email] : null,
            'current_step_key' => $this->current_step_key,
            'waiting_for' => $this->waiting_for,
            'wake_at' => $this->wake_at,
            'error' => $this->error,
            'started_at' => $this->started_at,
            'completed_at' => $this->completed_at,
            'created_at' => $this->created_at,
        ];

        if ($withSteps) {
            $out['event'] = (object) ($this->context['event'] ?? []);
            $out['steps'] = $this->steps->map->present()->values();
            // The graph this run executed, so the dashboard can draw its path.
            $out['graph'] = $this->version?->graph;
        }

        return $out;
    }
}
