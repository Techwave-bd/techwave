<?php

namespace App\Jobs;

use App\Events\AutomationConversationChanged;
use App\Models\AutomationWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class FetchMessengerProfile implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $conversationId) {}

    public function handle(): void
    {
        $conversation = DB::table('automation_conversations')->find($this->conversationId);
        if (! $conversation || ! ctype_digit($conversation->sender_id)) {
            return;
        }
        $channel = DB::table('automation_channels')->where('platform', 'messenger')
            ->where('current_connection', true)->find($conversation->channel_id);
        if (! $channel || ! Cache::add('automation:messenger-profile:' . $conversation->id, true, now()->addDay())) {
            return;
        }
        $version = AutomationWorkspace::integration(AutomationWorkspace::find($channel->workspace_id))['meta_version'] ?? '';
        if (! preg_match('/^v[0-9]+\.[0-9]+$/D', $version)) {
            return;
        }

        try {
            $response = Http::withToken(decrypt($channel->access_token))
                ->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->get('https://graph.facebook.com/' . $version . '/' . $conversation->sender_id, [
                    'fields' => 'first_name,last_name,profile_pic',
                ]);
        } catch (ConnectionException) {
            return;
        }
        if (! $response->successful()) {
            return;
        }

        $name = trim($response->json('first_name', '') . ' ' . $response->json('last_name', ''));
        $picture = $response->json('profile_pic');
        $host = is_string($picture) ? strtolower((string) parse_url($picture, PHP_URL_HOST)) : '';
        $profile = [];
        if ($name !== '') {
            $profile['display_name'] = mb_substr($name, 0, 255);
        }
        if (
            $host !== '' && str_starts_with($picture, 'https://')
            && (str_ends_with($host, '.fbcdn.net') || str_ends_with($host, '.fbsbx.com')
                || $host === 'fbcdn-profile-a.akamaihd.net')
        ) {
            $profile['avatar_url'] = $picture;
        }
        if ($profile !== []) {
            DB::table('automation_conversations')->where('id', $conversation->id)->update($profile);
            rescue(fn() => event(new AutomationConversationChanged($channel->workspace_id)));
        }
    }
}
