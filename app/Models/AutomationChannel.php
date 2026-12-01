<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationChannel extends Model
{
        protected $hidden = ['access_token'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'current_connection' => 'boolean'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(AutomationWorkspace::class, 'workspace_id');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(AutomationConversation::class, 'channel_id');
    }
}
