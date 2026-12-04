<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Automation extends Model
{
    public const STATUSES = ['enabled', 'disabled'];

    protected $fillable = ['user_id', 'name', 'status'];

    protected $attributes = [
        'status' => 'disabled',
        'runs_total' => 0,
    ];

    protected function casts(): array
    {
        return ['runs_total' => 'integer', 'layout' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AutomationVersion::class);
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(AutomationVersion::class, 'current_version_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    public function isEnabled(): bool
    {
        return $this->status === 'enabled';
    }

    /**
     * Store a graph as the new current version. The graph must already have
     * passed AutomationGraph::validate().
     *
     * @param  array{steps: list<array>, connections: list<array>}  $graph
     */
    public function saveGraph(array $graph): AutomationVersion
    {
        $version = $this->versions()->create(['graph' => $graph]);

        $trigger = collect($graph['steps'])->firstWhere('type', 'trigger');
        $this->forceFill([
            'current_version_id' => $version->id,
            'trigger_event' => $trigger['config']['event_name'] ?? null,
        ])->save();

        $this->setRelation('currentVersion', $version);

        return $version;
    }

    /** @return array{steps: list<array>, connections: list<array>} */
    public function graph(): array
    {
        return $this->currentVersion?->graph ?? ['steps' => [], 'connections' => []];
    }

    /**
     * Clean a canvas layout from the client: {stepKey: {x, y}}, only keys
     * that are steps of $graph, finite numbers clamped to a sane plane.
     * Anything else is dropped, never an error - it is display data.
     *
     * @param  array{steps: list<array>}  $graph
     * @return array<string, array{x: float, y: float}>
     */
    public static function cleanLayout(mixed $layout, array $graph): array
    {
        if (! is_array($layout)) {
            return [];
        }
        $keys = array_flip(array_column($graph['steps'] ?? [], 'key'));
        $out = [];
        foreach ($layout as $key => $pos) {
            $key = (string) $key; // PHP turns a "12" key into int 12
            if (! isset($keys[$key]) || ! is_array($pos)) {
                continue;
            }
            $x = $pos['x'] ?? null;
            $y = $pos['y'] ?? null;
            if (! is_numeric($x) || ! is_numeric($y) || ! is_finite((float) $x) || ! is_finite((float) $y)) {
                continue;
            }
            $out[$key] = [
                'x' => round(max(-100000, min(100000, (float) $x)), 1),
                'y' => round(max(-100000, min(100000, (float) $y)), 1),
            ];
        }

        return $out;
    }

    public function present(bool $withGraph = true): array
    {
        $out = [
            'object' => 'automation',
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'trigger_event' => $this->trigger_event,
            'runs_total' => $this->runs_total,
            'runs_active' => (int) ($this->attributes['runs_active_count'] ?? 0),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($withGraph) {
            $graph = $this->graph();
            $out['steps'] = $graph['steps'];
            $out['connections'] = $graph['connections'];
            $out['layout'] = (object) self::cleanLayout($this->layout, $graph);
        }

        return $out;
    }
}
