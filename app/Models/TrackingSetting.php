<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'id',
    'gtm_id',
    'gtm_enabled',
    'pixel_id',
    'pixel_enabled',
    'analytics_id',
    'analytics_enabled',
    'clarity_id',
    'clarity_enabled',
    'capi_token',
    'capi_enabled',
    'capi_version',
])]
class TrackingSetting extends Model
{
    public const DEFAULT_CAPI_VERSION = 'v27.0';

    protected $hidden = ['capi_token'];

    public static function current(): self
    {
        return static::query()->firstOrCreate(['id' => 1]);
    }

    protected function casts(): array
    {
        return [
            'gtm_enabled' => 'boolean',
            'pixel_enabled' => 'boolean',
            'analytics_enabled' => 'boolean',
            'clarity_enabled' => 'boolean',
            'capi_enabled' => 'boolean',
            'capi_token' => 'encrypted',
        ];
    }
}
