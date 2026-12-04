<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An immutable snapshot of an automation's graph. Runs are pinned to one. */
class AutomationVersion extends Model
{
    protected $fillable = ['automation_id', 'graph'];

    protected function casts(): array
    {
        return ['graph' => 'array'];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    public function step(string $key): ?array
    {
        foreach ($this->graph['steps'] ?? [] as $step) {
            if (($step['key'] ?? null) === $key) {
                return $step;
            }
        }

        return null;
    }

    /** The step reached from $from along a connection of $type, if any. */
    public function next(string $from, string $type = 'default'): ?string
    {
        foreach ($this->graph['connections'] ?? [] as $c) {
            if (($c['from'] ?? null) === $from && ($c['type'] ?? 'default') === $type) {
                return $c['to'];
            }
        }

        return null;
    }
}
