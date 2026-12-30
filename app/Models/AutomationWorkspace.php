<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationWorkspace extends Model
{
    protected $fillable = ['key', 'instructions', 'fallback'];

    protected $hidden = ['integration_settings'];

    protected function casts(): array
    {
        return ['integration_settings' => 'encrypted:array'];
    }

    public static function integration(?self $workspace): array
    {
        $saved = $workspace?->integration_settings ?? [];

        return $workspace?->company_id ? $saved : $saved + config('automation');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function channels(): HasMany
    {
        return $this->hasMany(AutomationChannel::class, 'workspace_id');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(AutomationSource::class, 'workspace_id');
    }

    public function workflowUsage(): HasMany
    {
        return $this->hasMany(AutomationWorkflowUsage::class, 'workspace_id');
    }

    public static function techwave(): self
    {
        return self::query()->firstOrCreate(['key' => 'techwave']);
    }
}
