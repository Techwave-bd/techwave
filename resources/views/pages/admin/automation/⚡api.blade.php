<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin-app')] #[Title('Automation API Reference')] class extends Component {};
?>

<div class="mx-auto w-full min-w-0 space-y-6">
    <header class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-h1 font-h1 text-on-surface">Automation API Reference</h1>
            <p class="mt-1 text-body-md font-body-md text-secondary">Check the authentication, request and response for each Laravel endpoint and n8n event.</p>
        </div>
        <a href="{{ route('admin.automation.integration') }}" wire:navigate
            class="inline-flex items-center gap-2 rounded-lg border border-outline-variant bg-white px-4 py-2 text-label-md text-on-surface hover:bg-slate-50">
            <span class="material-symbols-outlined text-xl text-primary" aria-hidden="true">integration_instructions</span>
            API Integration
        </a>
    </header>
    @php
        $webhook = route('automation.webhook');
        $revision = '55b419c0-7f20-4858-b6ab-938f86d49c30';
        $endpoints = [
            'context' => [
                'method' => 'GET',
                'title' => 'Inspect a client setup in Postman',
                'url' => route('automation.setup.context', 1),
                'auth' => 'Open the three-dot Action menu in Customer Setups, choose View details, open Postman access and choose Get Postman token. Copy the displayed URL and set Authorization to Bearer Token. Use the generated token within 15 minutes.',
                'note' => 'Replace 1 with the setup ID. The token only reads that setup. Generating another token revokes the previous one. This request performs no AI calls and sends no messages. If knowledge.status is missing_chunks, re-index the listed sources. If unavailable, check your PostgreSQL connection.',
                'response' => [
                    'setup_id' => 1, 'workspace_id' => 3, 'order_id' => 9, 'plan_id' => 5,
                    'service_option' => 'e-commerce-automation', 'core_prompt' => 'Use verified business facts.',
                    'service_settings' => ['behavior' => 'Help customers choose products.', 'reply_instructions' => 'Ask one question at a time.'],
                    'plan_instructions' => 'Offer order collection.',
                    'client_prompt' => 'Ask for the order number before helping with a delivery issue.',
                    'features' => ['messenger' => true, 'whatsapp' => true, 'voice' => true, 'order_collection' => true, 'appointment_booking' => false, 'crm_integration' => false],
                    'reply_settings' => ['assistant_name' => 'Rafi', 'assistant_designation' => 'Sales agent', 'reply_language' => 'Bangla', 'reply_tone' => 'Friendly', 'reply_instructions' => 'Keep answers short.'],
                    'feature_fallbacks' => \App\Services\Automation\ClientAutomation::DEFAULT_FALLBACKS,
                    'minimum_similarity' => 0.3, 'subscription_active' => true, 'paused' => false,
                    'knowledge' => ['status' => 'ready', 'indexed_sources' => 1, 'eligible_chunks' => 18, 'missing_source_ids' => []],
                    'sources' => [['id' => 5, 'enabled' => true, 'status' => 'indexed', 'indexed_revision' => $revision]],
                ],
                'status' => '200 returns saved settings and indexing status. 401 means a missing, expired, revoked or mismatched token. 404 means an unavailable setup or unsupported service. A setup without a workspace returns a null workspace_id.',
            ],
            'verify' => [
                'method' => 'GET',
                'title' => 'Verify the Meta webhook',
                'url' => $webhook,
                'auth' => 'Match the verify token from Credentials or the client’s Meta App Settings.',
                'request' => 'hub.mode=subscribe&hub.verify_token=YOUR_VERIFY_TOKEN&hub.challenge=12345',
                'response' => '12345',
                'status' => '200 echoes the challenge as plain text. 403 means verification failed.',
            ],
            'receive' => [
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
                'status' => '200 acknowledges receipt even if the account is unmatched or the event is ignored. 403 means the signature was missing or invalid.',
            ],
            'adminVoice' => [
                'method' => 'GET',
                'title' => 'Download signed Techwave audio',
                'url' => route('automation.admin.voice', 'MESSAGE_ID').'?expires=EXPIRES&signature=SIGNATURE',
                'auth' => 'Use the complete signed audio_url from admin.automation.transcribe within five minutes.',
                'note' => 'Keep the path and query unchanged. Download binary data without an Authorization header.',
                'status' => '200 audio · 403 expired or invalid signature · 404 unavailable message or channel',
            ],
            'clientVoice' => [
                'method' => 'GET',
                'title' => 'Download client voice audio',
                'url' => route('automation.client.voice', ['clientWorkspace' => 'WORKSPACE_ID', 'message' => 'MESSAGE_ID']).'?expires=EXPIRES&signature=SIGNATURE',
                'auth' => 'Use the complete signed audio_url from client.automation.transcribe within five minutes. No bearer token is needed.',
                'note' => 'Keep the path and query unchanged. Laravel checks channel, conversation, subscription and voice access again. Download as binary data, up to 16 MiB.',
                'status' => '200 audio · 403 invalid signature, expired link or denied access · 404 unavailable message or channel · 413 too large · 415 unsupported format · 502 media unavailable',
            ],
        ];
        $profile = array_diff_key($endpoints['context']['response'], array_flip(['subscription_active', 'paused', 'knowledge', 'sources']));
        $session = ['workspace_id' => 3, 'setup_id' => 1, 'channel' => 'whatsapp'];
        $question = [
            'business_data' => (object) [],
            'message' => 'How long does delivery take?',
            'knowledge_context' => [[
                'source_id' => 5, 'source_revision' => $revision, 'chunk_index' => 0,
                'text' => 'Delivery takes two business days.', 'similarity' => 0.91,
            ]],
        ];
        $preview = 'c2dbcbf1-06fe-487a-83f6-35bd410a6ed5';
        $reply = ['reply' => 'Delivery takes two business days.', 'usage' => ['total_tokens' => 150, 'cost_usd' => 0.00012]];
        $events = [
            [
                'Client message', 'client.automation.message', 20,
                ['event' => 'client.automation.message', 'event_id' => 'message-42', 'conversation_id' => 7,
                    'memory_key' => 'client:3:1:whatsapp:7', 'history' => [['direction' => 'incoming', 'body' => 'Hello']]]
                    + $session + $profile + $question, $reply,
            ],
            [
                'Client preview', 'client.automation.preview', 20,
                ['event' => 'client.automation.preview', 'event_id' => $preview, 'memory_key' => 'preview:1:whatsapp:'.$preview,
                    'history' => []] + $session + $profile + $question, $reply,
            ],
            [
                'Client transcription', 'client.automation.transcribe', 25,
                ['event' => 'client.automation.transcribe', 'event_id' => 'message-42-transcribe', 'conversation_id' => 7,
                    'audio_url' => route('automation.client.voice', [3, 42]).'?expires=EXPIRES&signature=SIGNATURE'] + $session,
                ['transcript' => 'How long does delivery take?'],
            ],
            [
                'Techwave text message', 'No event or setup_id', 40,
                ['event_id' => 'message-49', 'workspace_id' => 1, 'channel' => 'messenger', 'conversation_id' => 8,
                    'memory_key' => 'admin:1:messenger:8', 'message' => 'Do you offer hosting?', 'history' => [],
                    'instructions' => 'Use the catalog', 'fallback' => null, 'products' => [], 'services' => [],
                    'knowledge_context' => [['text' => 'We offer hosting.', 'similarity' => 0.92]]],
                ['reply' => 'Yes, we offer hosting.'],
            ],
            [
                'Techwave voice transcription', 'admin.automation.transcribe', 25,
                ['event_id' => 'message-50-transcribe', 'event' => 'admin.automation.transcribe',
                    'workspace_id' => 1, 'channel' => 'messenger', 'conversation_id' => 8,
                    'audio_url' => route('automation.admin.voice', 50).'?expires=EXPIRES&signature=SIGNATURE'],
                ['transcript' => 'Do you offer hosting?'],
            ],
        ];
        $groups = [
            'Voice downloads' => ['adminVoice', 'clientVoice'],
            'Meta callback methods' => ['verify', 'receive'],
            'Postman access' => ['context'],
        ];
    @endphp

    @php
        $cardClass = 'min-w-0 space-y-4 rounded-xl border border-slate-200 bg-white p-5 text-sm leading-6 text-secondary shadow-sm sm:p-6 [&_strong]:text-on-surface [&_a]:font-semibold [&_a]:text-primary [&_a:hover]:underline [&_code]:break-words';
        $exampleClass = 'rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs leading-6 text-slate-800 sm:text-sm';
        $codeClass = 'block max-h-96 overflow-auto whitespace-pre-wrap break-words [overflow-wrap:anywhere]';
    @endphp

    <section class="{{ $cardClass }}">
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">webhook</span>
            Shared n8n webhook
        </h2>
        <p>Laravel sends a POST to the configured production URL. Clients use their dedicated workflow first, then the service override, then the shared client default. A dedicated workflow uses its own saved token. The webhook verifies the n8n bearer token. Return one HTTP 200 JSON object. Laravel handles delivery.</p>
        <div class="min-w-0 space-y-2">
            <p class="text-sm font-semibold text-on-surface">Example production POST URL</p>
            <x-automation.copy-field label="Example production POST URL">
                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">https://n8n.example.com/webhook/techwave-replies-v2</code></pre>
            </x-automation.copy-field>
        </div>
        <p>Live messages and client previews use the saved URL directly. Publish the workflow before testing a client. Only Credentials → Send test request switches to <code>/webhook-test/</code> and requires <strong>Listen for test event</strong> in n8n.</p>
        <p><strong>404 · Webhook not registered</strong> — Check the selected URL and publication status. For 401 or 403, verify the matching <code>Authorization: Bearer YOUR_WEBHOOK_TOKEN</code> header.</p>
        <div class="min-w-0 space-y-2">
            <p class="text-sm font-semibold text-on-surface">Text reply for either channel</p>
            <x-automation.copy-field label="Text reply for either channel">
                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{"reply":"How can I help you?"}</code></pre>
            </x-automation.copy-field>
        </div>
        <p>Check <code>body.setup_id</code> to identify client requests. Both channels use the same format. Use <code>memory_key</code> for live sessions and <code>event_id</code> to deduplicate actions within a workspace.</p>
        <div class="divide-y divide-slate-100 rounded-lg border border-slate-200">
            @foreach ($events as [$title, $event, $seconds, $request, $response])
                <details>
                    <summary class="cursor-pointer px-4 py-3 font-semibold text-on-surface">
                        <span class="float-right rounded-md bg-blue-50 px-2 text-xs leading-6 text-primary">{{ $seconds }} s</span>
                        {{ $title }}
                    </summary>
                    <div class="min-w-0 space-y-3 px-4 pb-4">
                        <p class="break-words font-mono text-primary">{{ $event }}</p>
                        <div class="min-w-0 space-y-2">
                            <p class="text-sm font-semibold text-on-surface">Laravel request body</p>
                            <x-automation.copy-field label="Laravel request body">
                                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{{ json_encode($request, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
                            </x-automation.copy-field>
                        </div>
                        <div class="min-w-0 space-y-2">
                            <p class="text-sm font-semibold text-on-surface">n8n response</p>
                            <x-automation.copy-field label="n8n response">
                                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{{ json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
                            </x-automation.copy-field>
                        </div>
                    </div>
                </details>
            @endforeach
        </div>
        <p>For a live client message, return <code>{"action":"order_collection"}</code> or <code>{"action":"appointment_booking"}</code> to start collection. Laravel collects contact details, then address and product or date and time. Only confirmed requests appear on the client dashboard. Previews never save requests.</p>
        <p>For disabled order collection, booking or CRM actions, return <code>{"blocked_feature":"order_collection"}</code>, substituting appointment_booking or crm_integration as needed. Laravel checks the plan and uses the matching feature_fallbacks text.</p>
        <p>For both voice events, return the transcript first. Laravel retrieves matching excerpts and sends a separate text request with a 20-second reply timeout.</p>
        <p>Live history contains up to 12 earlier messages. Previews use isolated sessions. Client responses can report <code>usage.total_tokens</code> and optional <code>usage.cost_usd</code> once per event.</p>
    </section>

    <section class="{{ $cardClass }}">
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">hub</span>
            Meta callback URL
        </h2>
        <p>Use the same callback for Facebook Messenger and WhatsApp in each workspace. Copy the client’s actual URL from Meta App Settings. The path uses the workspace ID.</p>
        <div class="min-w-0 space-y-2">
            <p class="text-sm font-semibold text-on-surface">Techwave</p>
            <x-automation.copy-field label="Techwave">
                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{{ route('automation.webhook') }}</code></pre>
            </x-automation.copy-field>
        </div>
        <div class="min-w-0 space-y-2">
            <p class="text-sm font-semibold text-on-surface">Client URL pattern</p>
            <x-automation.copy-field label="Client URL pattern">
                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{{ route('automation.client.webhook', 'WORKSPACE_ID') }}</code></pre>
            </x-automation.copy-field>
        </div>
    </section>

    <section class="{{ $cardClass }}">
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">code</span>
            Laravel endpoints
        </h2>
        <p>Expand an endpoint for authentication, parameters and examples. Laravel supplies both branches with knowledge excerpts and includes the catalog only for Techwave. The workflow uses signed downloads for audio.</p>
        @foreach ($groups as $group => $keys)
            <div class="space-y-2">
                <h3 class="font-semibold text-on-surface">{{ $group }}</h3>
                <div class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                    @foreach ($keys as $key)
                        @php($endpoint = $endpoints[$key])
                        <details>
                            <summary class="cursor-pointer px-4 py-3 text-on-surface hover:bg-slate-50">
                                <span @class(['mx-1 inline-block w-14 rounded-md text-center font-mono text-xs font-semibold leading-6',
                                    'bg-blue-50 text-blue-700' => $endpoint['method'] === 'GET',
                                    'bg-emerald-50 text-emerald-700' => $endpoint['method'] === 'POST',
                                    'bg-amber-50 text-amber-700' => $endpoint['method'] === 'PATCH'])>{{ $endpoint['method'] }}</span>
                                {{ $endpoint['title'] }}
                            </summary>
                            <div class="min-w-0 space-y-3 px-4 pb-4">
                                <div class="min-w-0 space-y-2">
                                    <p class="text-sm font-semibold text-on-surface">{{ $endpoint['title'].' URL' }}</p>
                                    <x-automation.copy-field :label="$endpoint['title'].' URL'">
                                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{{ $endpoint['url'] }}</code></pre>
                                    </x-automation.copy-field>
                                </div>
                                <p><strong>Authentication</strong> · {{ $endpoint['auth'] }}</p>
                                @isset($endpoint['note']) <p>{{ $endpoint['note'] }}</p> @endisset
                                @foreach (['request' => 'Example request', 'response' => 'Example response'] as $field => $label)
                                    @isset($endpoint[$field])
                                        <div class="min-w-0 space-y-2">
                                            <p class="text-sm font-semibold text-on-surface">{{ $label }}</p>
                                            <x-automation.copy-field :label="$label">
                                                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{{ is_array($endpoint[$field]) ? json_encode($endpoint[$field], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $endpoint[$field] }}</code></pre>
                                            </x-automation.copy-field>
                                        </div>
                                    @endisset
                                @endforeach
                                <p class="border-t border-slate-100 pt-3 text-xs leading-5">{{ $endpoint['status'] }}</p>
                            </div>
                        </details>
                    @endforeach
                </div>
            </div>
        @endforeach
        <p>Except for Meta callbacks, Laravel limits these routes to 120 requests per minute. On HTTP 429, wait for Retry-After before retrying.</p>
    </section>
</div>
