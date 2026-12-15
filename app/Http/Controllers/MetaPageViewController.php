<?php

namespace App\Http\Controllers;

use App\Models\TrackingSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class MetaPageViewController
{
    public function __invoke(Request $request): Response
    {
        $settings = TrackingSetting::current();
        if (! $settings->capi_enabled || ! $settings->pixel_id || ! $settings->capi_token) {
            return response()->noContent();
        }

        $eventId = $request->validate(['event_id' => 'required|uuid'])['event_id'];
        $event = [
            'event_name' => 'PageView',
            'event_id' => $eventId,
            'event_time' => time(),
            'action_source' => 'website',
            'event_source_url' => $request->root() . $request->query('page'),
            'user_data' => [
                'client_ip_address' => $request->ip(),
                'client_user_agent' => $request->userAgent(),
            ],
        ];

        $version = $settings->capi_version ?? TrackingSetting::DEFAULT_CAPI_VERSION;
        try {
            $result = Http::withToken($settings->capi_token)->withoutRedirecting()->timeout(4)
                ->post("https://graph.facebook.com/{$version}/{$settings->pixel_id}/events", ['data' => [$event]]);
            if (! $result->successful()) {
                Log::warning('Meta rejected PageView', ['status' => $result->status()]);
            }
        } catch (ConnectionException) {
            Log::warning('Meta PageView connection failed');
        }

        return response()->noContent();
    }
}
