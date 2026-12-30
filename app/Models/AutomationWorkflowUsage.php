<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class AutomationWorkflowUsage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_id', 'tokens', 'cost_nanos'];

    protected function casts(): array
    {
        return ['tokens' => 'integer', 'cost_nanos' => 'integer'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(AutomationWorkspace::class, 'workspace_id');
    }

    public static function totalsByWorkspace(iterable $workspaceIds): Collection
    {
        return self::query()
            ->whereIn('workspace_id', $workspaceIds)
            ->where('event_id', 'not like', 'embedding-%')
            ->groupBy('workspace_id')
            ->selectRaw('workspace_id, SUM(tokens) as tokens, SUM(cost_nanos) as cost, COUNT(*) - COUNT(cost_nanos) as unpriced')
            ->toBase()->get()->keyBy('workspace_id');
    }
}
