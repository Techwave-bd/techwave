<?php

namespace App\Jobs;

use App\Events\AutomationConversationChanged;
use App\Models\AutomationWorkspace;
use App\Models\ClientAutomationSetup;
use App\Models\Order;
use App\Services\Automation\ClientAutomation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class ProcessAutomationMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 85;

    public array $backoff = [15, 60];

    /**
     * Create a new job instance.
     */
    public function __construct(public int $messageId)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $messages = DB::table('automation_messages');
        $message = (clone $messages)->find($this->messageId);
        if (! $message || (clone $messages)->where('reply_to', $this->messageId)->exists()) {
            return;
        }

        $conversation = DB::table('automation_conversations')->find($message->conversation_id);
        $channel = DB::table('automation_channels')->find($conversation->channel_id);
        if ($conversation->paused || ! $channel->enabled || ! $channel->current_connection) {
            return;
        }

        $history = (clone $messages)->where('conversation_id', $conversation->id)->where('id', '<', $message->id)
            ->latest('id')->limit(12)->get(['direction', 'body'])->reverse()->values();
        $workspace = AutomationWorkspace::query()->findOrFail($channel->workspace_id);
        $integration = AutomationWorkspace::integration($workspace);
        $payload = [
            'event_id' => 'message-'.$message->id,
            'workspace_id' => $channel->workspace_id,
            'channel' => $channel->platform,
            'conversation_id' => $conversation->id,
            'message' => $message->body,
            'history' => $history,
        ];
        if ($message->voice_reference !== null) {
            $payload['audio_url'] = route('automation.voice', $message->id);
        }

        $client = str_starts_with($workspace->key, 'client-setup-');
        $setup = null;
        $url = $integration['n8n_url'] ?? null;
        $token = $integration['n8n_token'] ?? null;
        if ($client) {
            $automation = app(ClientAutomation::class);
            $setup = ClientAutomationSetup::query()->find(substr($workspace->key, strlen('client-setup-')));
            $order = $this->eligibleClientOrder($setup, $automation);
            if (! $order || blank($message->body)) {
                return;
            }
            $settings = $automation->settings();
            [$url, $token] = $automation->workflow($order, $settings);
            if (blank($url) || blank($token)) {
                return;
            }
            $question = $message->body;
            if ($message->voice_reference !== null) {
                $audioPath = URL::temporarySignedRoute('automation.client.voice', now()->addMinutes(5), [
                    'clientWorkspace' => $workspace->id,
                    'message' => $message->id,
                ], absolute: false);
                $voice = Http::acceptJson()->withToken($token)->withoutRedirecting()->timeout(25)->post($url, [
                    'event_id' => $payload['event_id'].'-transcribe',
                    'event' => 'client.automation.transcribe',
                    'setup_id' => $setup->id,
                    'audio_url' => rtrim(config('app.url'), '/').$audioPath,
                ])->throw()->json('transcript');

                if (! is_string($voice) || blank($voice)) {
                    (clone $messages)->where('id', $message->id)->update(['status' => 'no_reply', 'updated_at' => now()]);
                    rescue(fn () => event(new AutomationConversationChanged($channel->workspace_id)));

                    return;
                }

                $question = mb_substr(trim($voice), 0, 10000);
                (clone $messages)->where('id', $message->id)->update(['body' => $question, 'updated_at' => now()]);
                unset($payload['audio_url']);
                $payload['message'] = $question;
            }
            $payload += ['event' => 'client.automation.message'] + $automation->payload($setup, $order, $settings, $workspace, $question);
        }

        $result = Http::withToken($token)->withoutRedirecting()->timeout($client ? 20 : 40)
            ->post($url, $payload)->throw();
        if (! $client && $message->voice_reference !== null) {
            $transcript = $result->json('transcript');
            if (is_string($transcript) && filled($transcript)) {
                (clone $messages)->where('id', $message->id)->update([
                    'body' => mb_substr(trim($transcript), 0, 10000), 'updated_at' => now(),
                ]);
            } else {
                // Older text-only workflows may respond to the voice placeholder.
                $result = null;
            }
        }
        $reply = $result?->json('reply');
        $reply = is_string($reply) && filled($reply) ? $reply : $workspace->fallback;
        if (blank($reply)) {
            (clone $messages)->where('id', $message->id)->update(['status' => 'no_reply', 'updated_at' => now()]);
            rescue(fn () => event(new AutomationConversationChanged($channel->workspace_id)));

            return;
        }
        if (DB::table('automation_conversations')->where('id', $conversation->id)->value('paused')
            || ! DB::table('automation_channels')->where('id', $channel->id)->where('current_connection', true)->value('enabled')
            || ($client && ! $this->eligibleClientOrder($setup->fresh(), $automation))) {
            return;
        }

        $inserted = $messages->insertOrIgnore([
            'conversation_id' => $conversation->id, 'reply_to' => $message->id,
            'direction' => 'outgoing', 'body' => $reply, 'status' => 'sending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! $inserted) {
            return;
        }
        DB::table('automation_conversations')->where('id', $conversation->id)->update(['updated_at' => now()]);

        $outgoing = DB::table('automation_messages')->where('reply_to', $message->id);
        $payload = $channel->platform === 'messenger'
            ? ['recipient' => ['id' => $conversation->sender_id], 'messaging_type' => 'RESPONSE', 'message' => ['text' => $reply]]
            : ['messaging_product' => 'whatsapp', 'to' => $conversation->sender_id, 'type' => 'text', 'text' => ['body' => $reply]];
        $version = $integration['meta_version'];
        try {
            $response = Http::withToken(decrypt($channel->access_token))->timeout(15)
                ->post('https://graph.facebook.com/'.$version.'/'.$channel->external_id.'/messages', $payload);
            $outgoing->update([
                'status' => $response->successful() ? 'accepted' : 'failed',
                'external_id' => $response->json('message_id') ?? $response->json('messages.0.id'),
                'updated_at' => now(),
            ]);
            if (! $response->successful()) {
                Log::warning('Meta rejected an automation reply.', [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'platform' => $channel->platform,
                    'http_status' => $response->status(),
                    'meta_code' => (int) $response->json('error.code'),
                    'meta_subcode' => (int) $response->json('error.error_subcode'),
                ]);
            }
        } catch (\Throwable $exception) {
            $outgoing->update(['status' => 'unknown', 'updated_at' => now()]);
            throw $exception;
        } finally {
            rescue(fn () => event(new AutomationConversationChanged($channel->workspace_id)));
        }
    }

    private function eligibleClientOrder(?ClientAutomationSetup $setup, ClientAutomation $automation): ?Order
    {
        if (! $setup || $setup->paused) {
            return null;
        }

        $order = Order::query()->with(['renewals', 'service', 'servicePlan.serviceOption'])->find($setup->order_id);
        if (! $order || $order->service?->slug !== 'business-automation'
            || ! in_array($order->servicePlan?->serviceOption?->slug, ClientAutomation::SERVICE_OPTIONS, true)
            || ! $automation->entitled($order)) {
            return null;
        }

        return $order;
    }

    public function failed(): void
    {
        $updated = DB::table('automation_messages')->where('id', $this->messageId)->update([
            'status' => 'processing_failed', 'updated_at' => now(),
        ]);
        if ($updated) {
            $workspaceId = DB::table('automation_messages')
                ->join('automation_conversations', 'automation_conversations.id', '=', 'automation_messages.conversation_id')
                ->join('automation_channels', 'automation_channels.id', '=', 'automation_conversations.channel_id')
                ->where('automation_messages.id', $this->messageId)->value('automation_channels.workspace_id');
            if ($workspaceId !== null) {
                rescue(fn () => event(new AutomationConversationChanged($workspaceId)));
            }
        }
    }
}
