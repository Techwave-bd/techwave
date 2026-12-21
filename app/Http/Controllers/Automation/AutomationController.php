<?php

namespace App\Http\Controllers\Automation;

use App\Events\AutomationConversationChanged;
use App\Http\Controllers\Controller;
use App\Jobs\FetchMessengerProfile;
use App\Jobs\ProcessAutomationMessage;
use App\Models\AutomationWorkspace;
use App\Models\ClientAutomationSetup;
use App\Services\Automation\ClientAutomation;
use App\Services\Automation\SetupContextToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class AutomationController extends Controller
{
    public function verify(Request $request, ?int $clientWorkspace = null, string $clientPlatform = 'messenger')
    {
        $workspace = $this->metaWorkspace($clientWorkspace);
        $settings = $clientWorkspace === null ? $this->integration() : ($workspace?->integration_settings ?? []);
        $meta = $clientPlatform === 'whatsapp' ? ($settings['whatsapp_meta'] ?? []) : $settings;
        $token = $meta['meta_verify_token'] ?? null;

        $mode = $request->query('hub_mode') ?? $request->query('hub.mode');
        $provided = $request->query('hub_verify_token') ?? $request->query('hub.verify_token');
        if (
            ! is_string($token) || $token === '' || $mode !== 'subscribe'
            || ! is_string($provided) || ! hash_equals($token, $provided)
        ) {
            return response('Forbidden', 403)->header('Content-Type', 'text/plain');
        }

        return response((string) ($request->query('hub_challenge') ?? $request->query('hub.challenge')), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, ?int $clientWorkspace = null, string $clientPlatform = 'messenger')
    {
        $workspace = $this->metaWorkspace($clientWorkspace);
        $settings = $clientWorkspace === null ? $this->integration() : ($workspace?->integration_settings ?? []);
        $meta = $clientPlatform === 'whatsapp' ? ($settings['whatsapp_meta'] ?? []) : $settings;
        $secret = $meta['meta_app_secret'] ?? null;
        abort_unless(is_string($secret) && $secret !== ''
            && hash_equals(
                'sha256=' . hash_hmac('sha256', $request->getContent(), $secret),
                (string) $request->header('X-Hub-Signature-256')
            ), 403);

        abort_unless($workspace, 404);
        if ($clientWorkspace !== null) {
            $object = $request->input('object');
            $sharedWhatsAppApp = $clientPlatform !== 'whatsapp'
                && ($settings['whatsapp_meta']['meta_app_secret'] ?? null) === $secret;

            if ($clientPlatform === 'whatsapp' ? $object !== 'whatsapp_business_account'
                : ($object !== 'page' && ! ($object === 'whatsapp_business_account' && $sharedWhatsAppApp))
            ) {
                return response('EVENT_RECEIVED');
            }
        }

        foreach ($request->input('entry', []) as $entry) {
            if ($request->input('object') === 'page') {
                foreach ($entry['messaging'] ?? [] as $event) {
                    foreach ($event['delivery']['mids'] ?? [] as $messageId) {
                        $this->recordDelivery($workspace->id, 'messenger', $entry['id'] ?? '', $messageId, 'delivered');
                    }
                    if (! ($event['message']['is_echo'] ?? false)) {
                        $message = $event['message'] ?? [];
                        $audio = collect($message['attachments'] ?? [])->firstWhere('type', 'audio');
                        $url = $audio['payload']['url'] ?? null;
                        $this->storeMessage(
                            $workspace->id,
                            'messenger',
                            $entry['id'] ?? '',
                            $event['sender']['id'] ?? '',
                            $message['mid'] ?? '',
                            $message['text'] ?? '',
                            is_string($url) && $this->isMetaMediaUrl($url) ? $url : null
                        );
                    }
                }
            } elseif ($request->input('object') === 'whatsapp_business_account') {
                foreach ($entry['changes'] ?? [] as $change) {
                    $value = $change['value'] ?? [];
                    foreach ($value['statuses'] ?? [] as $status) {
                        $this->recordDelivery($workspace->id, 'whatsapp', $value['metadata']['phone_number_id'] ?? '', $status['id'] ?? '', $status['status'] ?? '');
                    }
                    foreach ($value['messages'] ?? [] as $message) {
                        $mediaId = ($message['type'] ?? null) === 'audio' ? ($message['audio']['id'] ?? null) : null;
                        $this->storeMessage(
                            $workspace->id,
                            'whatsapp',
                            $value['metadata']['phone_number_id'] ?? '',
                            $message['from'] ?? '',
                            $message['id'] ?? '',
                            $message['text']['body'] ?? '',
                            is_string($mediaId) && ctype_digit($mediaId) ? $mediaId : null,
                            collect($value['contacts'] ?? [])->firstWhere('wa_id', $message['from'] ?? '')['profile']['name'] ?? null,
                        );
                    }
                }
            }
        }

        return response('EVENT_RECEIVED');
    }

    public function setupContext(Request $request, int $setup, ClientAutomation $automation)
    {
        abort_unless(SetupContextToken::valid($setup, $request->bearerToken()), 401);
        $client = ClientAutomationSetup::with(['order.renewals', 'order.service', 'order.servicePlan.serviceOption'])->findOrFail($setup);
        $order = $client->order;
        abort_unless($order?->service?->slug === 'business-automation'
            && in_array($order->servicePlan?->serviceOption?->slug, ClientAutomation::SERVICE_OPTIONS, true), 404);
        $workspace = AutomationWorkspace::where('key', 'client-setup-' . $setup)->first();
        $sources = $workspace?->sources()->get(['id', 'enabled', 'status', 'indexing_driver', 'indexed_revision']) ?? collect();

        return response()->json($automation->context($client, $order, $automation->settings(), $workspace) + [
            'subscription_active' => $automation->entitled($order),
            'paused' => $client->paused,
            'knowledge' => $automation->knowledgeStatus($workspace, $sources),
            'sources' => $sources->map(fn($source) => $source->only(['id', 'enabled', 'status', 'indexed_revision'])),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function adminVoice(int $message)
    {
        $workspace = AutomationWorkspace::where('key', 'techwave')->firstOrFail();

        return $this->downloadVoice($workspace, $message);
    }

    public function clientVoice(int $clientWorkspace, int $message)
    {
        return $this->downloadVoice($this->metaWorkspace($clientWorkspace), $message, client: true);
    }

    private function downloadVoice(AutomationWorkspace $workspace, int $message, bool $client = false)
    {
        $voice = DB::table('automation_messages as messages')
            ->join('automation_conversations as conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->join('automation_channels as channels', 'channels.id', '=', 'conversations.channel_id')
            ->where('channels.workspace_id', $workspace->id)
            ->where('messages.id', $message)->where('messages.direction', 'incoming')
            ->whereNotNull('messages.voice_reference')
            ->where('channels.enabled', true)
            ->where('channels.current_connection', true)
            ->where('conversations.paused', false)
            ->first(['messages.voice_reference', 'channels.platform', 'channels.external_id', 'channels.access_token']);
        abort_unless($voice, 404);

        if ($client) {
            $automation = app(ClientAutomation::class);
            $setup = ClientAutomationSetup::find(substr($workspace->key, strlen('client-setup-')));
            $order = $automation->eligibleOrder($setup);
            abort_unless($order && $automation->allows($order, $automation->settings(), $voice->platform, true), 403);
        }

        $url = decrypt($voice->voice_reference);
        $http = Http::withoutRedirecting()->connectTimeout(4)->timeout(12);
        try {
            if ($voice->platform === 'whatsapp') {
                $http->withToken(decrypt($voice->access_token));
                $integration = AutomationWorkspace::integration($workspace);
                $version = $client ? $integration['whatsapp_meta']['meta_version'] : $integration['meta_version'];
                $metadata = $http->get('https://graph.facebook.com/' . $version . '/' . $url, [
                    'phone_number_id' => $voice->external_id,
                ]);
                $url = $metadata->successful() ? $metadata->json('url') : null;
            }
            abort_unless(is_string($url) && $this->isMetaMediaUrl($url), 502, 'Meta audio URL unavailable.');
            $media = $http->withOptions(['stream' => true, 'read_timeout' => 5])->get($url);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            abort(502, 'Unable to fetch audio from Meta.');
        }
        abort_unless($media->successful(), 502, 'Meta audio download failed.');

        $type = strtolower(trim(explode(';', $media->header('Content-Type'))[0]));
        $extension = match ($type) {
            'audio/ogg', 'application/ogg' => 'ogg',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/mp4', 'audio/m4a', 'audio/x-m4a', 'video/mp4' => 'm4a',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/aac' => 'aac',
            'audio/amr' => 'amr',
            'audio/webm' => 'webm',
            default => null,
        };
        abort_unless($extension, 415, 'Unsupported voice format.');
        $maxBytes = 16 * 1024 * 1024;
        abort_if((int) $media->header('Content-Length') > $maxBytes, 413);
        $stream = $media->toPsrResponse()->getBody();
        $audio = '';
        try {
            while (! $stream->eof() && strlen($audio) <= $maxBytes) {
                $chunk = $stream->read(min(65536, $maxBytes + 1 - strlen($audio)));
                abort_if($chunk === '' && ! $stream->eof(), 502, 'Meta audio download stalled.');
                $audio .= $chunk;
            }
        } catch (\RuntimeException) {
            abort(502, 'Meta audio download interrupted.');
        } finally {
            $stream->close();
        }
        abort_unless(is_string($audio) && $audio !== '', 502, 'Meta returned no audio.');
        abort_if(strlen($audio) > $maxBytes, 413);

        return response($audio, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'attachment; filename="voice.' . $extension . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function isMetaMediaUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        return ($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ($parts['port'] ?? 443) === 443
            && (str_ends_with($host, '.fbcdn.net') || str_ends_with($host, '.fbsbx.com'));
    }

    private function integration(): array
    {
        return AutomationWorkspace::integration(AutomationWorkspace::query()->where('key', 'techwave')->first());
    }

    private function metaWorkspace(?int $clientWorkspace): ?AutomationWorkspace
    {
        return $clientWorkspace === null
            ? AutomationWorkspace::query()->where('key', 'techwave')->first()
            : AutomationWorkspace::query()->where('key', 'like', 'client-setup-%')->findOrFail($clientWorkspace);
    }

    private function recordDelivery(int $workspaceId, string $platform, string $account, string $messageId, string $status): void
    {
        $previous = match ($status) {
            'sent', 'failed' => ['accepted'],
            'delivered' => ['accepted', 'sent'],
            'read' => ['accepted', 'sent', 'delivered'],
            default => [],
        };
        if ($messageId === '' || $previous === []) {
            return;
        }

        $conversations = DB::table('automation_conversations')->select('automation_conversations.id')
            ->join('automation_channels', 'automation_channels.id', '=', 'automation_conversations.channel_id')
            ->where('automation_channels.workspace_id', $workspaceId)
            ->where('automation_channels.platform', $platform)->where('automation_channels.external_id', $account);

        DB::table('automation_messages')->whereIn('conversation_id', $conversations)
            ->where('direction', 'outgoing')->where('external_id', $messageId)->whereIn('status', $previous)
            ->update(['status' => $status, 'failure_reason' => $status === 'failed' ? 'Delivery failed after Meta accepted the reply.' : null, 'updated_at' => now()]);
    }

    private function storeMessage(int $workspaceId, string $platform, string $account, string $sender, string $externalId, string $body, ?string $voiceReference = null, ?string $displayName = null): void
    {
        if ($sender === '' || $externalId === '') {
            return;
        }

        $channel = DB::table('automation_channels')->where('workspace_id', $workspaceId)->where('platform', $platform)->where('external_id', $account)
            ->where('current_connection', true)->first();
        if (! $channel) {
            return;
        }

        if ($voiceReference !== null && blank($body)) {
            $body = 'Voice message';
        }

        DB::transaction(function () use ($channel, $sender, $externalId, $body, $voiceReference, $displayName, $platform): void {
            $now = now();
            DB::table('automation_conversations')->insertOrIgnore([
                'channel_id' => $channel->id,
                'sender_id' => $sender,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $conversation = DB::table('automation_conversations')->where('channel_id', $channel->id)
                ->where('sender_id', $sender)->lockForUpdate()->first();
            $messages = DB::table('automation_messages')->where('conversation_id', $conversation->id);
            if ((clone $messages)->where('external_id', $externalId)->exists()) {
                return;
            }

            $id = $messages->insertGetId([
                'conversation_id' => $conversation->id,
                'external_id' => $externalId,
                'direction' => 'incoming',
                'voice_reference' => $voiceReference === null ? null : encrypt($voiceReference),
                'body' => $body,
                'status' => 'received',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $updates = ['updated_at' => $now];
            if (filled($displayName)) {
                $updates['display_name'] = mb_substr(trim($displayName), 0, 255);
            }
            DB::table('automation_conversations')->where('id', $conversation->id)->update($updates);
            DB::afterCommit(fn() => rescue(fn() => event(new AutomationConversationChanged($channel->workspace_id))));
            if ($channel->enabled && ! $conversation->paused && filled($body)) {
                ProcessAutomationMessage::dispatch($id)->afterCommit();
            }
            if ($platform === 'messenger' && ! in_array(config('queue.default'), ['sync', 'null'], true)) {
                DB::afterCommit(function () use ($conversation): void {
                    rescue(function () use ($conversation): void {
                        if (! Cache::has('automation:messenger-profile:' . $conversation->id)) {
                            FetchMessengerProfile::dispatch($conversation->id);
                        }
                    });
                });
            }
        });
    }
}
