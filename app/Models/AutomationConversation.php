<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AutomationConversation extends Model
{
    protected function casts(): array
    {
        return ['paused' => 'boolean'];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(AutomationChannel::class, 'channel_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AutomationMessage::class, 'conversation_id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(AutomationMessage::class, 'conversation_id')->latestOfMany();
    }
}
