<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin-app')] #[Title('Automation API Reference')] class extends Component {};
?>

<div class="mx-auto space-y-6">
    @php
        $webhook = route('automation.webhook');
        $revision = '55b419c0-7f20-4858-b6ab-938f86d49c30';
        $download = route('automation.download', ['source' => 12]);
        $endpoints = [
            [
                'method' => 'GET',
                'title' => 'Verify the Meta webhook',
                'url' => $webhook,
                'auth' => 'Meta sends the verify token saved in Automation Credentials.',
                'request' => 'hub.mode=subscribe&hub.verify_token=YOUR_VERIFY_TOKEN&hub.challenge=12345',
                'response' => '12345',
                'status' => '200 echoes the challenge as plain text. 403 means verification failed.',
            ],
            [
                'method' => 'POST',
                'title' => 'Receive Messenger and WhatsApp events',
                'url' => $webhook,
                'auth' =>
                    'Meta sends X-Hub-Signature-256, an HMAC-SHA256 signature of the raw body using your Meta App Secret.',
                'request' => [
                    'object' => 'page',
                    'entry' => [
                        [
                            'id' => 'PAGE_ID',
                            'messaging' => [
                                [
                                    'sender' => ['id' => 'SENDER_ID'],
                                    'message' => ['mid' => 'MESSAGE_ID', 'text' => 'Do you offer hosting?'],
                                ],
                            ],
                        ],
                    ],
                ],
                'note' =>
                    'Messenger sends object page. WhatsApp sends object whatsapp_business_account and provides the phone number ID under entry[].changes[].value.metadata.phone_number_id. Meta calls this endpoint directly.',
                'response' => 'EVENT_RECEIVED',
                'status' => '200 acknowledges the event. 403 means the signature was missing or invalid.',
            ],
            [
                'method' => 'GET',
                'title' => 'Get knowledge sources and catalog',
                'url' => route('automation.manifest'),
                'auth' => 'Authorization: Bearer YOUR_LARAVEL_API_TOKEN',
                'response' => [
                    'workspace_id' => 1,
                    'instructions' => null,
                    'fallback' => null,
                    'sources' => [
                        [
                            'id' => 12,
                            'title' => 'Hosting FAQs',
                            'url' => null,
                            'filename' => 'hosting.pdf',
                            'revision' => $revision,
                            'status' => 'indexed',
                            'updated_at' => '2026-11-28 10:00:00',
                            'download_url' => $download,
                            'indexing_url' => route('automation.indexing', ['source' => 12]),
                        ],
                    ],
                    'services' => [
                        [
                            'id' => 8,
                            'slug' => 'hosting',
                            'card_title' => 'Hosting',
                            'short_description' => 'Website hosting',
                            'url' => route('client.services.details', 'hosting'),
                        ],
                    ],
                    'products' => [],
                ],
                'note' =>
                    'Read source IDs from sources[].id. Use download_url directly for uploaded files. Website sources return their address in url.',
                'status' =>
                    '200 returns JSON. 401 means the bearer token is missing or invalid. 404 means the automation workspace is unavailable.',
            ],
            [
                'method' => 'GET',
                'title' => 'Download a private document',
                'url' => route('automation.download', ['source' => 'SOURCE_ID']),
                'auth' => 'Authorization: Bearer YOUR_LARAVEL_API_TOKEN',
                'note' => 'Use the download_url returned by the manifest. In n8n, set Response Format to File.',
                'status' =>
                    '200 streams the file. 401 means authentication failed. 404 means the source is unavailable, disabled, or has no file.',
            ],
            [
                'method' => 'GET',
                'title' => 'Download a private voice message',
                'url' => route('automation.voice', ['message' => 'MESSAGE_ID']),
                'auth' => 'Authorization: Bearer YOUR_LARAVEL_API_TOKEN',
                'note' =>
                    'Use audio_url from the incoming n8n webhook body. Set Response Format to File and output field to data. Return transcript with reply so Laravel can save it to conversation history.',
                'status' =>
                    '200 returns audio. 401 means authentication failed. 404 means the voice message is unavailable. 502 means Meta did not provide the audio.',
            ],
            [
                'method' => 'POST',
                'title' => 'Ingest externally indexed knowledge chunks',
                'url' => route('automation.knowledge.ingest'),
                'auth' => 'Authorization: Bearer YOUR_LARAVEL_API_TOKEN',
                'request' => [
                    'workspace_id' => 1,
                    'source_id' => 12,
                    'source_revision' => $revision,
                    'chunks' => [
                        [
                            'chunk_index' => 0,
                            'text' => 'Website development details',
                            'metadata' => ['page' => 1],
                            'embedding' => [0.12, 0.34],
                        ],
                    ],
                ],
                'response' => ['status' => 'indexed', 'chunks' => 1],
                'note' =>
                    'Send all chunks for one source revision in a single request, up to 100 chunks. A retry replaces that source snapshot without duplicates. The example embedding is abbreviated. Send the full vector from n8n.',
                'status' =>
                    '200 confirms storage and marks the source indexed. 401 means invalid credentials, 403 means a workspace mismatch, 404 means the source is unavailable, 409 means the revision changed, and 422 means invalid input.',
            ],
            [
                'method' => 'POST',
                'title' => 'Search indexed knowledge',
                'url' => route('automation.knowledge.search'),
                'auth' => 'Authorization: Bearer YOUR_LARAVEL_API_TOKEN',
                'request' => [
                    'workspace_id' => 1,
                    'query' => 'Do you build e-commerce sites?',
                    'embedding' => [0.12, 0.34],
                    'source_id' => 12,
                    'source_revision' => $revision,
                    'limit' => 5,
                ],
                'response' => [
                    'matches' => [
                        [
                            'source_id' => 12,
                            'source_revision' => $revision,
                            'chunk_index' => 0,
                            'text' => 'Website development details',
                            'metadata' => ['page' => 1],
                            'similarity' => 0.92,
                        ],
                    ],
                ],
                'note' =>
                    'Omit embedding to let Laravel embed the query and search Laravel-indexed sources. Supply a full embedding to search externally indexed sources. Source ID and revision filters are optional. Use matches as knowledge_context.',
                'status' =>
                    '200 returns cosine similarity results for enabled sources in this workspace at their searchable revision. No matches returns an empty array. 401 means invalid credentials, 403 means a workspace mismatch, and 422 means invalid input.',
            ],
            [
                'method' => 'PATCH',
                'title' => 'Report indexing status',
                'url' => route('automation.indexing', ['source' => 'SOURCE_ID']),
                'auth' => 'Authorization: Bearer YOUR_LARAVEL_API_TOKEN',
                'request' => ['revision' => $revision, 'status' => 'indexed'],
                'note' =>
                    'Use the indexing_url returned by the manifest and that source’s exact revision. Allowed statuses are processing, indexed, and failed. Send Content-Type and Accept as application/json.',
                'status' =>
                    '204 confirms the update with an empty body. 401 means authentication failed. 409 means the source is missing, disabled, or stale. 422 means the JSON fields are invalid.',
            ],
        ];
    @endphp

    <header>
        <h1 class="text-h1 font-h1 text-on-surface">Automation API Reference</h1>
        <p class="mt-1 text-sm text-secondary">Laravel endpoints for Meta and n8n. The bearer token comes from
            <a href="{{ route('admin.automation.credentials') }}" wire:navigate
                class="font-semibold text-primary hover:underline">Automation Credentials</a>.
            For setup, see <a href="{{ route('admin.automation.integration') }}" wire:navigate
                class="font-semibold text-primary hover:underline">API Integration</a>.
        </p>
    </header>

    <p class="text-sm text-secondary">Use your live HTTPS domain from the n8n VPS. Laravel limits the three
        bearer-authenticated routes to 120 requests per minute. A rate-limited request returns 429.</p>

    @foreach ($endpoints as $endpoint)
        <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
            <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                <span
                    class="rounded bg-primary/10 px-2 py-1 font-mono text-xs text-primary">{{ $endpoint['method'] }}</span>
                {{ $endpoint['title'] }}
            </h2>
            <x-automation.copy-field :label="$endpoint['title'] . ' URL'">
                <input readonly aria-label="{{ $endpoint['title'] }} URL" value="{{ $endpoint['url'] }}"
                    class="block w-full rounded border border-outline-variant bg-white px-4 py-2.5 font-mono text-sm text-on-surface">
            </x-automation.copy-field>
            <p class="text-sm text-secondary"><strong>Authentication</strong> {{ $endpoint['auth'] }}</p>
            @if (isset($endpoint['note']))
                <p class="text-sm text-secondary">{{ $endpoint['note'] }}</p>
            @endif
            @foreach (['request' => 'Example request', 'response' => 'Example response'] as $key => $label)
                @if (isset($endpoint[$key]))
                    <details class="space-y-2">
                        <summary class="cursor-pointer text-sm font-semibold text-on-surface">{{ $label }}
                        </summary>
                        <x-automation.copy-field :label="strtolower($label)">
                            <pre class="overflow-x-auto rounded border border-outline-variant bg-surface p-3 text-sm"><code>{{ is_array($endpoint[$key]) ? json_encode($endpoint[$key], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : $endpoint[$key] }}</code></pre>
                        </x-automation.copy-field>
                    </details>
                @endif
            @endforeach
            <p class="text-sm text-secondary">{{ $endpoint['status'] }}</p>
        </section>
    @endforeach

    <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <h2 class="text-h3 font-h2 text-on-surface">Laravel → n8n webhook</h2>
        <p class="text-sm text-secondary">Laravel sends a POST to the n8n Production URL saved in Credentials with the
            n8n webhook bearer token. The JSON body contains <code>event_id</code>, <code>workspace_id</code>,
            <code>channel</code>, <code>conversation_id</code>, <code>message</code>, and <code>history</code>. Each
            history item contains <code>direction</code> and <code>body</code>.
        </p>
        <p class="text-sm text-secondary">Return HTTP 200 with this JSON within 40 seconds. The reply value should
            contain your workflow's generated text.</p>
        <x-automation.copy-field label="n8n reply JSON">
            <pre class="overflow-x-auto rounded border border-outline-variant bg-surface p-3 text-sm"><code>{"reply":"Here is the hosting service that fits your needs."}</code></pre>
        </x-automation.copy-field>
    </section>
</div>
