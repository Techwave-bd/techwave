<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AutomationMessage extends Model
{
    protected $hidden = ['voice_reference'];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AutomationConversation::class, 'conversation_id');
    }

    public function originalMessage(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to');
    }

    public function reply(): HasOne
    {
        return $this->hasOne(self::class, 'reply_to');
    }
}
