<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'order_id',
    'business_data'
])]
class ClientAutomationSetup extends Model
{

    protected $hidden = ['business_data'];

    protected function casts(): array
    {
        return ['business_data' => 'encrypted:array', 'paused' => 'boolean'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
