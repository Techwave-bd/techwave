<?php

namespace App\Services\Automation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SetupContextToken
{
    public static function issue(int $setup): string
    {
        $token = Str::random(64);
        Cache::put("automation:context:$setup", hash('sha256', $token), now()->addMinutes(15));

        return $token;
    }

    public static function valid(int $setup, ?string $token): bool
    {
        $hash = Cache::get("automation:context:$setup");

        return filled($token) && is_string($hash) && hash_equals($hash, hash('sha256', $token));
    }

    public static function revoke(int $setup): void
    {
        Cache::forget("automation:context:$setup");
    }
}
