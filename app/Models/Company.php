<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['company_name', 'logo', 'phone', 'address', 'website'])]
class Company extends Model
{
        public function automationWorkspace(): HasOne
    {
        return $this->hasOne(AutomationWorkspace::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }
}
