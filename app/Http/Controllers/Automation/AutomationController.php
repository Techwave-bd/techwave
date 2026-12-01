<?php

namespace App\Http\Controllers\Automation;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessAutomationMessage;
use App\Models\AutomationWorkspace;
use App\Models\Product;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AutomationController extends Controller
{
    public function verify(Request $request)
    {
        $token = $this->integration()['meta_verify_token'] ?? null;

        $mode = $request->query('hub_mode') ?? $request->query('hub.mode');
        $provided = $request->query('hub_verify_token') ?? $request->query('hub.verify_token');
        if (! is_string($token) || $token === '' || $mode !== 'subscribe'
            || ! is_string($provided) || ! hash_equals($token, $provided)) {
            return response('Forbidden', 403)->header('Content-Type', 'text/plain');
        }

        return response((string) ($request->query('hub_challenge') ?? $request->query('hub.challenge')), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request)
    {
        $secret = $this->integration()['meta_app_secret'] ?? null;
        abort_unless(is_string($secret) && $secret !== ''
            && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret),
                (string) $request->header('X-Hub-Signature-256')), 403);

        foreach ($request->input('entry', []) as $entry) {
            if ($request->input('object') === 'page') {
                foreach ($entry['messaging'] ?? [] as $event) {
                    foreach ($event['delivery']['mids'] ?? [] as $messageId) {
                        $this->recordDelivery('messenger', $entry['id'] ?? '', $messageId, 'delivered');
                    }
                    if (! ($event['message']['is_echo'] ?? false)) {
                        $this->storeMessage('messenger', $entry['id'] ?? '', $event['sender']['id'] ?? '', $event['message']['mid'] ?? '', $event['message']['text'] ?? '');
                    }
                }
            } elseif ($request->input('object') === 'whatsapp_business_account') {
                foreach ($entry['changes'] ?? [] as $change) {
                    $value = $change['value'] ?? [];
                    foreach ($value['statuses'] ?? [] as $status) {
                        $this->recordDelivery('whatsapp', $value['metadata']['phone_number_id'] ?? '', $status['id'] ?? '', $status['status'] ?? '');
                    }
                    foreach ($value['messages'] ?? [] as $message) {
                        $this->storeMessage('whatsapp', $value['metadata']['phone_number_id'] ?? '', $message['from'] ?? '', $message['id'] ?? '', $message['text']['body'] ?? '');
                    }
                }
            }
        }

        return response('EVENT_RECEIVED');
    }

    public function manifest(Request $request)
    {
        $workspace = $this->workspace($request);
        $sources = DB::table('automation_sources')->where('workspace_id', $workspace->id)
            ->where('enabled', true)->get(['id', 'title', 'url', 'filename', 'revision', 'status', 'updated_at'])
            ->map(fn ($source) => (array) $source + [
                'download_url' => $source->filename ? route('automation.download', $source->id) : null,
                'indexing_url' => route('automation.indexing', $source->id),
            ]);

        return response()->json([
            'workspace_id' => $workspace->id,
            'instructions' => $workspace->instructions,
            'fallback' => $workspace->fallback,
            'sources' => $sources,
            'services' => Service::query()->where('is_active', true)->get(['id', 'slug', 'card_title', 'short_description'])
                ->each(fn ($service) => $service->url = route('client.services.details', $service->slug)),
            'products' => Product::query()->where('is_published', true)->get(['id', 'slug', 'name'])
                ->each(fn ($product) => $product->url = route('client.products.show', $product->slug)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, int $source)
    {
        $workspace = $this->workspace($request);
        $document = DB::table('automation_sources')->where('workspace_id', $workspace->id)
            ->where('enabled', true)->whereNotNull('path')->find($source);
        abort_unless($document, 404);

        return Storage::disk('automation_private')->download($document->path, $document->filename, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function indexing(Request $request, int $source)
    {
        $workspace = $this->workspace($request);
        $data = $request->validate(['revision' => 'required|uuid', 'status' => 'required|in:processing,indexed,failed']);
        $sourceQuery = DB::table('automation_sources')->where('workspace_id', $workspace->id)
            ->where('enabled', true)->where('revision', $data['revision'])->where('id', $source);
        abort_unless($sourceQuery->exists(), 409);
        $sourceQuery->update(['status' => $data['status']]);

        return response()->noContent();
    }

    private function workspace(Request $request): object
    {
        $workspace = AutomationWorkspace::query()->where('key', 'techwave')->first();
        $token = AutomationWorkspace::integration($workspace)['api_token'] ?? null;
        abort_unless(is_string($token) && $token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);

        abort_unless($workspace, 404);

        return $workspace;
    }

    private function integration(): array
    {
        return AutomationWorkspace::integration(AutomationWorkspace::query()->where('key', 'techwave')->first());
    }

    private function recordDelivery(string $platform, string $account, string $messageId, string $status): void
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
            ->where('automation_channels.platform', $platform)->where('automation_channels.external_id', $account);

        DB::table('automation_messages')->whereIn('conversation_id', $conversations)
            ->where('direction', 'outgoing')->where('external_id', $messageId)->whereIn('status', $previous)
            ->update(['status' => $status, 'updated_at' => now()]);
    }

    private function storeMessage(string $platform, string $account, string $sender, string $externalId, string $body): void
    {
        if ($sender === '' || $externalId === '') {
            return;
        }

        $channel = DB::table('automation_channels')->where('platform', $platform)->where('external_id', $account)
            ->where('current_connection', true)->first();
        if (! $channel) {
            return;
        }

        DB::transaction(function () use ($channel, $sender, $externalId, $body): void {
            $now = now();
            DB::table('automation_conversations')->insertOrIgnore([
                'channel_id' => $channel->id, 'sender_id' => $sender, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $conversation = DB::table('automation_conversations')->where('channel_id', $channel->id)
                ->where('sender_id', $sender)->lockForUpdate()->first();
            $messages = DB::table('automation_messages')->where('conversation_id', $conversation->id);
            if ((clone $messages)->where('external_id', $externalId)->exists()) {
                return;
            }

            $id = $messages->insertGetId([
                'conversation_id' => $conversation->id, 'external_id' => $externalId, 'direction' => 'incoming',
                'body' => $body, 'status' => 'received', 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('automation_conversations')->where('id', $conversation->id)->update(['updated_at' => $now]);
            if ($channel->enabled && ! $conversation->paused && filled($body)) {
                ProcessAutomationMessage::dispatch($id)->afterCommit();
            }
        });
    }
}
