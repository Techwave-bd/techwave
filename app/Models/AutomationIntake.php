<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationIntake extends Model
{
    protected $hidden = ['details'];

    protected function casts(): array
    {
        return [
            'details' => 'encrypted:array',
            'appointment_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }
}
