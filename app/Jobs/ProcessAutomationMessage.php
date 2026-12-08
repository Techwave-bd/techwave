<?php

namespace App\Jobs;

use App\Events\AutomationConversationChanged;
use App\Models\AutomationWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProcessAutomationMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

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
        if ($conversation->paused || ! $channel->enabled) {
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

        $result = Http::withToken($integration['n8n_token'])->withoutRedirecting()->timeout(40)
            ->post($integration['n8n_url'], $payload)->throw();
        if ($message->voice_reference !== null) {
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
            || ! DB::table('automation_channels')->where('id', $channel->id)->value('enabled')) {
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
