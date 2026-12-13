<?php

namespace App\Http\Controllers\Automation;

use App\Events\AutomationConversationChanged;
use App\Http\Controllers\Controller;
use App\Jobs\FetchMessengerProfile;
use App\Jobs\ProcessAutomationMessage;
use App\Services\Knowledge\KnowledgeEmbeddings;
use App\Models\AutomationWorkspace;
use App\Models\Product;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class AutomationController extends Controller
{
    public function verify(Request $request, ?int $clientWorkspace = null)
    {
        $token = $this->metaWorkspace($clientWorkspace)?->integration_settings['meta_verify_token']
            ?? ($clientWorkspace === null ? ($this->integration()['meta_verify_token'] ?? null) : null);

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

    public function receive(Request $request, ?int $clientWorkspace = null)
    {
        $workspace = $this->metaWorkspace($clientWorkspace);
        $secret = $clientWorkspace === null
            ? ($this->integration()['meta_app_secret'] ?? null)
            : ($workspace?->integration_settings['meta_app_secret'] ?? null);
        abort_unless(is_string($secret) && $secret !== ''
            && hash_equals(
                'sha256=' . hash_hmac('sha256', $request->getContent(), $secret),
                (string) $request->header('X-Hub-Signature-256')
            ), 403);

        abort_unless($workspace, 404);
        if ($clientWorkspace !== null && $request->input('object') !== 'page') {
            return response('EVENT_RECEIVED');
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

    public function manifest(Request $request)
    {
        $workspace = $this->workspace($request);
        $sources = DB::table('automation_sources')->where('workspace_id', $workspace->id)
            ->where('enabled', true)->get(['id', 'title', 'url', 'filename', 'revision', 'status', 'indexing_driver', 'updated_at'])
            ->map(fn($source) => (array) $source + [
                'download_url' => $source->filename ? route('automation.download', $source->id) : null,
                'indexing_url' => route('automation.indexing', $source->id),
            ]);

        return response()->json([
            'workspace_id' => $workspace->id,
            'instructions' => $workspace->instructions,
            'fallback' => $workspace->fallback,
            'sources' => $sources,
            'services' => Service::query()->where('is_active', true)->get(['id', 'slug', 'card_title', 'short_description'])
                ->each(fn($service) => $service->url = route('client.services.details', $service->slug)),
            'products' => Product::query()->where('is_published', true)->get(['id', 'slug', 'name'])
                ->each(fn($product) => $product->url = route('client.products.show', $product->slug)),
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

    public function voice(Request $request, int $message)
    {
        return $this->downloadVoice($this->workspace($request), $message);
    }

    public function clientVoice(int $clientWorkspace, int $message)
    {
        return $this->downloadVoice($this->metaWorkspace($clientWorkspace), $message, true);
    }

    private function downloadVoice(AutomationWorkspace $workspace, int $message, bool $client = false)
    {
        $voice = DB::table('automation_messages as messages')
            ->join('automation_conversations as conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->join('automation_channels as channels', 'channels.id', '=', 'conversations.channel_id')
            ->where('channels.workspace_id', $workspace->id)
            ->where('messages.id', $message)->where('messages.direction', 'incoming')
            ->whereNotNull('messages.voice_reference')
            ->when($client, fn($query) => $query->where('channels.enabled', true)
                ->where('channels.current_connection', true)->where('channels.platform', 'messenger')
                ->where('conversations.paused', false))
            ->first(['messages.voice_reference', 'channels.platform', 'channels.external_id', 'channels.access_token']);
        abort_unless($voice, 404);

        $url = decrypt($voice->voice_reference);
        $client = Http::withoutRedirecting()->connectTimeout(4)->timeout(12);
        try {
            if ($voice->platform === 'whatsapp') {
                $client->withToken(decrypt($voice->access_token));
                $version = AutomationWorkspace::integration($workspace)['meta_version'];
                $metadata = $client->get('https://graph.facebook.com/' . $version . '/' . $url, [
                    'phone_number_id' => $voice->external_id,
                ]);
                $url = $metadata->successful() ? $metadata->json('url') : null;
            }
            abort_unless(is_string($url) && $this->isMetaMediaUrl($url), 502, 'Meta audio URL unavailable.');
            $media = $client->withOptions(['stream' => true, 'read_timeout' => 5])->get($url);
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

    public function indexing(Request $request, int $source)
    {
        $workspace = $this->workspace($request);
        $data = $request->validate(['revision' => 'required|uuid', 'status' => 'required|in:processing,indexed,failed']);
        $sourceQuery = DB::table('automation_sources')->where('workspace_id', $workspace->id)
            ->where('enabled', true)->where('indexing_driver', 'external')
            ->where('revision', $data['revision'])->where('id', $source);
        abort_unless($sourceQuery->exists(), 409);
        $sourceQuery->update(['status' => $data['status']]);

        return response()->noContent();
    }

    public function ingestKnowledge(Request $request)
    {
        $workspace = $this->knowledgeWorkspace($request);
        $data = $request->validate([
            'source_id' => 'required|integer|min:1',
            'source_revision' => 'required|uuid',
            'chunks' => 'required|array|list|max:100',
            'chunks.*' => 'required|array:chunk_index,text,metadata,embedding',
            'chunks.*.chunk_index' => 'required|integer|min:0|max:2147483647|distinct',
            'chunks.*.text' => 'required|string|max:12000',
            'chunks.*.metadata' => 'sometimes|array|max:30',
            'chunks.*.embedding' => $this->embeddingRules(),
        ]);

        DB::transaction(function () use ($workspace, $data): void {
            $source = DB::table('automation_sources')->where('workspace_id', $workspace->id)
                ->where('enabled', true)->where('id', $data['source_id']);
            $current = (clone $source)->lockForUpdate()->first();
            abort_unless($current, 404);
            abort_unless($current->indexing_driver === 'external', 409, 'This source is indexed by Laravel.');
            abort_unless(strtolower($current->revision) === strtolower($data['source_revision']), 409, 'Source revision has changed.');

            $knowledge = DB::connection('knowledge');
            $knowledge->transaction(function () use ($knowledge, $workspace, $current, $data): void {
                $knowledge->table('knowledge.chunks')->where('workspace_id', $workspace->id)
                    ->where('source_id', $current->id)->delete();

                $knowledge->table('knowledge.chunks')->insert(array_map(
                    fn(array $chunk) => [
                        'workspace_id' => $workspace->id,
                        'source_id' => $current->id,
                        'source_revision' => $current->revision,
                        'chunk_index' => $chunk['chunk_index'],
                        'content' => $chunk['text'],
                        'metadata' => json_encode((object) ($chunk['metadata'] ?? []), JSON_THROW_ON_ERROR),
                        'embedding' => $this->vector($chunk['embedding']),
                    ],
                    $data['chunks'],
                ));
            });

            $source->update(['status' => 'indexed']);
        });

        return response()->json(['status' => 'indexed', 'chunks' => count($data['chunks'])]);
    }

    public function searchKnowledge(Request $request)
    {
        $workspace = $this->knowledgeWorkspace($request);
        $data = $request->validate([
            'query' => 'required|string|max:4000',
            'embedding' => ['sometimes', ...$this->embeddingRules()],
            'source_id' => 'sometimes|integer|min:1',
            'source_revision' => 'sometimes|uuid',
            'limit' => 'sometimes|integer|min:1|max:30',
        ]);

        $local = ! isset($data['embedding']);
        $embeddings = app(KnowledgeEmbeddings::class);
        if ($local) {
            try {
                $data['embedding'] = $embeddings->embed([$data['query']], $workspace)[0];
            } catch (\RuntimeException $exception) {
                report($exception);
                abort(503, 'Knowledge embedding is temporarily unavailable.');
            }
        }

        $matches = DB::transaction(function () use ($workspace, $data, $local, $embeddings) {
            $revisionColumn = $local ? 'indexed_revision' : 'revision';
            $sources = DB::table('automation_sources')->where('workspace_id', $workspace->id)
                ->where('enabled', true)->where('indexing_driver', $local ? 'laravel' : 'external');
            if ($local) {
                $sources->whereNotNull($revisionColumn);
            } else {
                $sources->where('status', 'indexed');
            }
            if (isset($data['source_id'])) {
                $sources->where('id', $data['source_id']);
            }
            if (isset($data['source_revision'])) {
                $sources->where($revisionColumn, strtolower($data['source_revision']));
            }
            $current = $sources->sharedLock()->get(['id', $revisionColumn . ' as revision']);
            if ($current->isEmpty()) {
                return [];
            }

            return DB::connection('knowledge')->table('knowledge.chunks')
                ->where('workspace_id', $workspace->id)
                ->when($local, fn($query) => $query->whereRaw("metadata->>'embedding_model' = ?", [$embeddings->model()]))
                ->whereRaw('vector_dims(embedding) = ?', [count($data['embedding'])])
                ->where(function ($query) use ($current): void {
                    foreach ($current as $source) {
                        $query->orWhere(fn($pair) => $pair
                            ->where('source_id', $source->id)->where('source_revision', $source->revision));
                    }
                })
                ->select(['source_id', 'source_revision', 'chunk_index', 'content as text', 'metadata'])
                ->selectRaw('1 - (embedding <=> CAST(? AS vector)) AS similarity', [$this->vector($data['embedding'])])
                ->orderByDesc('similarity')->orderBy('source_id')->orderBy('chunk_index')
                ->limit($data['limit'] ?? 5)->get()->map(function ($chunk) {
                    $chunk->metadata = json_decode($chunk->metadata, false, 512, JSON_THROW_ON_ERROR);
                    $chunk->similarity = (float) $chunk->similarity;

                    return $chunk;
                });
        });

        return response()->json(['matches' => $matches])->header('Cache-Control', 'private, no-store');
    }

    private function knowledgeWorkspace(Request $request): AutomationWorkspace
    {
        $workspace = $this->workspace($request);
        $data = $request->validate(['workspace_id' => 'required|integer|min:1']);
        abort_unless((int) $data['workspace_id'] === (int) $workspace->id, 403);

        return $workspace;
    }

    private function embeddingRules(): array
    {
        return [
            'bail',
            'required',
            'array',
            'list',
            'size:' . config('automation.knowledge_dimensions'),
            function (string $attribute, array $values, \Closure $fail): void {
                $hasSignal = false;
                foreach ($values as $value) {
                    if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || abs($value) > 1e15) {
                        $fail('The :attribute must contain finite JSON numbers within ±1e15.');

                        return;
                    }
                    $hasSignal = $hasSignal || abs($value) >= 1e-15;
                }
                if (! $hasSignal) {
                    $fail('The :attribute must have a nonzero magnitude.');
                }
            },
        ];
    }

    private function vector(array $embedding): string
    {
        return json_encode($embedding, JSON_THROW_ON_ERROR);
    }

    private function workspace(Request $request): AutomationWorkspace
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
            ->update(['status' => $status, 'updated_at' => now()]);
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
