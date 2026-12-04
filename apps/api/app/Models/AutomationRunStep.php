<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationRunStep extends Model
{
    protected $fillable = ['run_id', 'step_key', 'type', 'status', 'output', 'error', 'started_at', 'completed_at'];

    protected function casts(): array
    {
        return ['output' => 'array', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AutomationRun::class, 'run_id');
    }

    public function present(): array
    {
        return [
            'key' => $this->step_key,
            'type' => $this->type,
            'status' => $this->status,
            'output' => $this->output ? (object) $this->output : null,
            'error' => $this->error,
            'started_at' => $this->started_at,
            'completed_at' => $this->completed_at,
        ];
    }
}
