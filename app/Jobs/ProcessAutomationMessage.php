<?php

namespace App\Jobs;

use App\Events\AutomationConversationChanged;
use App\Models\AutomationWorkspace;
use App\Models\ClientAutomationSetup;
use App\Services\Automation\AdminAutomation;
use App\Services\Automation\ClientAutomation;
use App\Services\Automation\ConversationIntake;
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
        if (! $message || $message->direction !== 'incoming') {
            return;
        }

        $outgoing = (clone $messages)->where('reply_to', $this->messageId)->first();
        if ($outgoing) {
            if (in_array($outgoing->status, ['queued', 'retrying'], true)) {
                $this->deliver($message);
            }

            return;
        }

        $conversation = DB::table('automation_conversations')->find($message->conversation_id);
        $channel = DB::table('automation_channels')->find($conversation->channel_id);
        if ($conversation->paused || ! $channel->enabled || ! $channel->current_connection) {
            return;
        }

        $history = (clone $messages)->where('conversation_id', $conversation->id)->where('id', '<', $message->id)
            ->where('is_intake', false)
            ->whereNotIn('status', ['failed', 'unknown', 'retrying', 'sending', 'queued', 'cancelled'])
            ->latest('id')->limit(12)->get(['direction', 'body'])->reverse()->values();
        $workspace = AutomationWorkspace::query()->findOrFail($channel->workspace_id);
        $integration = AutomationWorkspace::integration($workspace);
        $payload = [
            'event_id' => 'message-' . $message->id,
            'workspace_id' => $channel->workspace_id,
            'channel' => $channel->platform,
            'memory_key' => "admin:{$workspace->id}:{$channel->platform}:{$conversation->id}",
            'conversation_id' => $conversation->id,
            'message' => $message->body,
            'history' => $history,
        ];
        $automation = app(ClientAutomation::class);
        $client = str_starts_with($workspace->key, 'client-setup-');
        $url = $integration['n8n_url'] ?? null;
        $token = $integration['n8n_token'] ?? null;
        if ($client) {
            $setup = ClientAutomationSetup::query()->find(substr($workspace->key, strlen('client-setup-')));
            $order = $automation->eligibleOrder($setup);
            if (! $order || blank($message->body)) {
                return;
            }
            $settings = $automation->settings();
            $blocked = $automation->blockedInput($order, $settings, $channel->platform, $message->voice_reference !== null);
            if ($blocked !== null) {
                $fallback = $automation->fallbacks($order, $settings)[$blocked] ?? null;
                if ($fallback !== null) {
                    $this->queueReply($message, $fallback, $blocked);
                }

                return;
            }
            $payload['memory_key'] = "client:{$workspace->id}:{$setup->id}:{$channel->platform}:{$conversation->id}";
            [$url, $token] = $automation->workflow($order, $settings, $setup, $workspace);
        } elseif ($workspace->key !== 'techwave') {
            return;
        }

        if ((! $client || $message->voice_reference !== null) && (blank($url) || blank($token))) {
            return;
        }
        $question = $message->body;
        if ($message->voice_reference !== null) {
            $audioPath = URL::temporarySignedRoute($client ? 'automation.client.voice' : 'automation.admin.voice', now()->addMinutes(5), $client ? [
                'clientWorkspace' => $workspace->id,
                'message' => $message->id,
            ] : ['message' => $message->id], absolute: false);
            $transcription = Http::acceptJson()->withToken($token)->withoutRedirecting()->timeout(25)->post($url, [
                'event_id' => $payload['event_id'] . '-transcribe',
                'event' => $client ? 'client.automation.transcribe' : 'admin.automation.transcribe',
                'workspace_id' => $workspace->id,
                'channel' => $channel->platform,
                'conversation_id' => $conversation->id,
                ...($client ? ['setup_id' => $setup->id] : []),
                'audio_url' => rtrim(config('app.url'), '/') . $audioPath,
            ])->throw();
            $automation->recordWorkflowUsage($workspace, $payload['event_id'] . '-transcribe', $transcription->json('usage'));
            $voice = $transcription->json('transcript');

            if (! is_string($voice) || blank($voice)) {
                if (! $client && filled($workspace->fallback)) {
                    $this->queueReply($message, $workspace->fallback);

                    return;
                }
                (clone $messages)->where('id', $message->id)->update(['status' => 'no_reply', 'updated_at' => now()]);
                rescue(fn() => event(new AutomationConversationChanged($channel->workspace_id)));

                return;
            }

            $question = mb_substr(trim($voice), 0, 10000);
            (clone $messages)->where('id', $message->id)->update(['body' => $question, 'updated_at' => now()]);
            $payload['message'] = $question;
        }

        if ($client) {
            $intake = app(ConversationIntake::class);
            if ($intake->handle($setup, $message, $channel, $question)) {
                $this->deliver($message);

                return;
            }
            if (blank($url) || blank($token)) {
                return;
            }
            $payload += ['event' => 'client.automation.message'] + $automation->payload($setup, $order, $settings, $workspace, $question);
        } else {
            $payload += app(AdminAutomation::class)->context($workspace, $question);
        }

        $timeout = ($client || $message->voice_reference !== null) ? 20 : 40;
        $result = Http::withToken($token)->withoutRedirecting()->timeout($timeout)
            ->post($url, $payload)->throw();
        if ($client) {
            $automation->recordWorkflowUsage($workspace, $payload['event_id'], $result->json('usage'));
            $action = $result->json('action') ?? $result->json('reply');
            if (
                in_array($action, ['order_collection', 'appointment_booking'], true)
                && $intake->handle($setup, $message, $channel, $question, $action)
            ) {
                $this->deliver($message);

                return;
            }
            $blocked = $automation->blockedAction($order, $settings, $result->json('blocked_feature'));
            if ($blocked !== null) {
                $this->queueReply($message, $automation->fallbacks($order, $settings)[$blocked], $blocked);

                return;
            }
        }
        $reply = $result->json('reply');
        $reply = is_string($reply) && filled($reply) ? $reply : $workspace->fallback;
        if (blank($reply)) {
            (clone $messages)->where('id', $message->id)->update(['status' => 'no_reply', 'updated_at' => now()]);
            rescue(fn() => event(new AutomationConversationChanged($channel->workspace_id)));

            return;
        }
        $this->queueReply($message, $reply);
    }

    private function queueReply(object $message, string $reply, ?string $feature = null): void
    {
        $inserted = DB::table('automation_messages')->insertOrIgnore([
            'fallback_feature' => $feature,
            'conversation_id' => $message->conversation_id,
            'reply_to' => $message->id,
            'direction' => 'outgoing',
            'body' => $reply,
            'status' => 'queued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if (! $inserted) {
            return;
        }
        DB::table('automation_conversations')->where('id', $message->conversation_id)->update(['updated_at' => now()]);

        $this->deliver($message);
    }

    private function deliver(object $message): void
    {
        $outgoing = DB::table('automation_messages')->where('reply_to', $message->id);
        $conversation = DB::table('automation_conversations')->find($message->conversation_id);
        if (! $conversation) {
            return;
        }
        $channel = DB::table('automation_channels')->find($conversation->channel_id);
        $workspace = AutomationWorkspace::findOrFail($channel->workspace_id);
        $client = str_starts_with($workspace->key, 'client-setup-');
        $allowed = ! $conversation->paused && $channel->current_connection && $channel->enabled;
        if ($client) {
            $automation = app(ClientAutomation::class);
            $setup = ClientAutomationSetup::find(substr($workspace->key, strlen('client-setup-')));
            $order = $automation->eligibleOrder($setup);
            $allowed = $allowed && $order !== null;
            if ($allowed) {
                $settings = $automation->settings();
                $feature = $outgoing->value('fallback_feature');
                $blocked = $automation->blockedInput($order, $settings, $channel->platform, $message->voice_reference !== null);
                // Only the matching fallback may pass a disabled permission, including on retries.
                $allowed = $feature === ($blocked ?? $automation->blockedAction($order, $settings, $feature));
            }
        }

        // Only one worker can claim the stored reply. Never resend an ambiguous delivery.
        $pending = (clone $outgoing)->whereIn('status', ['queued', 'retrying']);
        if (! $allowed) {
            $pending->update(['status' => 'cancelled', 'failure_reason' => 'Automation or channel no longer enabled.', 'updated_at' => now()]);

            return;
        }
        $reply = $outgoing->value('body');
        $integration = AutomationWorkspace::integration($workspace);
        $payload = $channel->platform === 'messenger'
            ? ['recipient' => ['id' => $conversation->sender_id], 'messaging_type' => 'RESPONSE', 'message' => ['text' => $reply]]
            : ['messaging_product' => 'whatsapp', 'to' => $conversation->sender_id, 'type' => 'text', 'text' => ['body' => $reply]];
        $version = $client && $channel->platform === 'whatsapp'
            ? $integration['whatsapp_meta']['meta_version'] : $integration['meta_version'];
        $token = decrypt($channel->access_token);
        if (! $pending->update(['status' => 'sending', 'failure_reason' => null, 'updated_at' => now()])) {
            return;
        }
        try {
            $response = Http::withToken($token)->withoutRedirecting()->timeout(15)
                ->post('https://graph.facebook.com/' . $version . '/' . $channel->external_id . '/messages', $payload);
            $code = (int) $response->json('error.code');
            $retry = ! $response->successful() && $this->attempts() < $this->tries
                && ($response->status() === 429 || $response->serverError() || $response->json('error.is_transient') === true);
            $reason = $response->successful() ? null : "Meta HTTP {$response->status()}" . ($code ? " (code $code)" : '');
            $outgoing->update([
                'status' => $response->successful() ? 'accepted' : ($retry ? 'retrying' : 'failed'),
                'failure_reason' => $reason,
                'external_id' => $response->json('message_id') ?? $response->json('messages.0.id'),
                'updated_at' => now(),
            ]);
            if ($retry) {
                $delay = max($this->backoff[$this->attempts() - 1], min(900, (int) $response->header('Retry-After')));
                $this->release($delay);
            } elseif (! $response->successful()) {
                Log::warning('Meta rejected an automation reply.', [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'platform' => $channel->platform,
                    'http_status' => $response->status(),
                    'meta_code' => $code,
                    'meta_subcode' => (int) $response->json('error.error_subcode'),
                ]);
            }
        } catch (\Throwable $exception) {
            $outgoing->where('status', 'sending')->update([
                'status' => 'unknown',
                'failure_reason' => 'No delivery confirmation. Check the channel before resending.',
                'updated_at' => now(),
            ]);
            throw $exception;
        } finally {
            rescue(fn() => event(new AutomationConversationChanged($channel->workspace_id)));
        }
    }

    public function failed(): void
    {
        $reply = DB::table('automation_messages')->where('reply_to', $this->messageId);
        if ($reply->exists()) {
            $reply->whereIn('status', ['queued', 'retrying'])->update([
                'status' => 'failed',
                'failure_reason' => 'Reply delivery attempts exhausted.',
                'updated_at' => now(),
            ]);

            return;
        }
        $updated = DB::table('automation_messages')->where('id', $this->messageId)->update([
            'status' => 'processing_failed',
            'updated_at' => now(),
        ]);
        if ($updated) {
            $workspaceId = DB::table('automation_messages')
                ->join('automation_conversations', 'automation_conversations.id', '=', 'automation_messages.conversation_id')
                ->join('automation_channels', 'automation_channels.id', '=', 'automation_conversations.channel_id')
                ->where('automation_messages.id', $this->messageId)->value('automation_channels.workspace_id');
            if ($workspaceId !== null) {
                rescue(fn() => event(new AutomationConversationChanged($workspaceId)));
            }
        }
    }
}
