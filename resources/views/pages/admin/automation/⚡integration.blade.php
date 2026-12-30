<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin-app')] #[Title('Automation API Integration')] class extends Component {};
?>

<div class="mx-auto w-full min-w-0 space-y-6">
    <header class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-h1 font-h1 text-on-surface">Automation API Integration</h1>
            <p class="mt-1 text-body-md font-body-md text-secondary">One n8n workflow for Techwave and all client
                workspaces.</p>
        </div>
        <a href="{{ route('admin.automation.api') }}" wire:navigate
            class="inline-flex items-center gap-2 rounded-lg border border-outline-variant bg-white px-4 py-2 text-label-md text-on-surface hover:bg-slate-50">
            <span class="material-symbols-outlined text-xl text-primary" aria-hidden="true">code</span>
            API Reference
        </a>
    </header>

    @php
        $cardClass =
            'min-w-0 space-y-4 rounded-xl border border-slate-200 bg-white p-5 text-sm leading-6 text-secondary shadow-sm sm:p-6 [&_strong]:text-on-surface [&_a]:font-semibold [&_a]:text-primary [&_a:hover]:underline [&_code]:break-words';
        $exampleClass =
            'rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs leading-6 text-slate-800 sm:text-sm';
        $codeClass = 'block max-h-96 overflow-auto whitespace-pre-wrap break-words [overflow-wrap:anywhere]';
    @endphp

    <section class="{{ $cardClass }}">
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">webhook</span>
            1. Use one n8n webhook
        </h2>
        <p>Keep your existing Techwave workflow. Laravel saves incoming messages, asks n8n for a reply and sends it back
            on the original channel.</p>
        <ol class="list-decimal space-y-2 pl-5 marker:font-semibold marker:text-primary">
            <li>In n8n, use one POST node named <strong>Laravel Webhook</strong>. Set Header Auth to
                <code>Authorization</code> with <code>Bearer YOUR_WEBHOOK_TOKEN</code>. Choose Respond to Webhook for
                the response.</li>
            <li>Copy the Webhook node’s <strong>Production URL</strong> (for example, <code
                    class="break-all">https://n8n.example.com/webhook/techwave-replies-v2</code>). Save it in <a
                    wire:navigate href="{{ route('admin.automation.credentials') }}">Credentials</a> with the raw token,
                without the Bearer prefix.</li>
            <li>In <a wire:navigate href="{{ route('admin.automation.clients') }}">Client Automation Setups</a>, paste
                those same values into Default client webhook URL and Client n8n bearer token. Save the raw token
                without the Bearer prefix. Leave service overrides blank to share the workflow. Service overrides use
                the client token. The client default is saved separately from Credentials.</li>
        </ol>
        <p><strong>Dedicated workflow</strong> · For one client, open Customer Setups → View details → n8n workflow.
            Enable the dedicated workflow, enter its HTTPS production URL and matching bearer token, then save. It takes
            priority over the service and default URLs for both channels, previews and voice. Use the same client event
            formats. To restore default routing, turn off the toggle and save.</p>
        <p class="rounded-lg bg-blue-50 px-4 py-3 text-blue-900">Laravel sends the catalog and knowledge excerpts
            directly. Both branches use the n8n webhook token. Voice downloads use signed links that expire after five
            minutes.</p>
    </section>

    <section class="{{ $cardClass }}">
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">forum</span>
            2. Connect Messenger and WhatsApp
        </h2>
        <p>Use one callback for both channels in each workspace. Meta calls Laravel directly. Each client has a separate
            workspace URL for their own Meta app.</p>
        <div class="min-w-0 space-y-2">
            <p class="text-sm font-semibold text-on-surface">Techwave callback for both channels</p>
            <x-automation.copy-field label="Techwave callback for both channels">
                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{{ route('automation.webhook') }}</code></pre>
            </x-automation.copy-field>
        </div>
        <p><strong>Techwave</strong> · Save the Graph API version, app secret and verify token in Credentials. Connect
            your Page and WhatsApp number in <a wire:navigate href="{{ route('admin.automation') }}">Overview →
                Channels</a>.</p>
        <p><strong>Client</strong> · Save Assistant Profile, then enter the shared Meta credentials in Meta App
            Settings. Copy the callback shown there for both channels. Save the Facebook Page ID and Page token, then
            the WhatsApp phone number ID and access token.</p>
        <p>Verify the callback in Meta with the matching verify token. Subscribe both accounts to messages and enable
            live replies.</p>
    </section>

    <section class="{{ $cardClass }}">
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">alt_route</span>
            3. Route messages inside the same workflow
        </h2>
        <p>Validate the Laravel Webhook request before routing it. Keep the trusted HTTPS origin in Validate and route
            aligned with APP_URL. Use the same origin for signed audio downloads.</p>
        <details class="rounded-lg border border-slate-200">
            <summary class="cursor-pointer bg-slate-50 px-4 py-3 font-semibold text-on-surface">Voice transcription for
                both workspaces</summary>
            <div class="space-y-3 p-4">
                <p>For <code>admin.automation.transcribe</code> and <code>client.automation.transcribe</code>, download
                    the signed audio_url within five minutes. Use GET with no authentication, redirects disabled and
                    binary output in data. Preserve the path and query.</p>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Return transcript within 25 seconds</p>
                    <x-automation.copy-field label="Return transcript within 25 seconds">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">@{{ {
    transcript: $json.transcript
} }}</code></pre>
                    </x-automation.copy-field>
                </div>
                <p>End this execution here. Laravel saves the transcript, searches that workspace and sends a separate
                    text request. Use Gemini credentials on transcription and both chat models.</p>
            </div>
        </details>
        <div class="min-w-0 space-y-2">
            <p class="text-sm font-semibold text-on-surface">Is client automation?</p>
            <x-automation.copy-field label="Is client automation?">
                <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">@{{ !!$json.body?.setup_id }}</code></pre>
            </x-automation.copy-field>
        </div>
        <details class="rounded-lg border border-slate-200">
            <summary class="cursor-pointer bg-slate-50 px-4 py-3 font-semibold text-on-surface">Client workflow
            </summary>
            <div class="space-y-3 p-4">
                <p>Route client.automation.message and client.automation.preview to Client profile and PDFs. Pass
                    reply_settings, history and knowledge_context to the Client Basic LLM Chain. Respect core_prompt,
                    service_settings, plan_instructions and features. Read the customer-specific prompt from
                    <code>body.client_prompt</code>. Use only the supplied client excerpts for business facts.</p>
                <p>Parse reply and action as structured output. Format Laravel reply checks the requested action against
                    permissions. Keep previews free of external actions and persistent memory. Return within 20 seconds.
                </p>
            </div>
        </details>
        <details class="rounded-lg border border-slate-200">
            <summary class="cursor-pointer bg-slate-50 px-4 py-3 font-semibold text-on-surface">Techwave workflow
            </summary>
            <div class="space-y-3 p-4">
                <p>Admin context reads services, products, instructions, fallback, history and knowledge_context
                    directly from the Laravel request. Use only these facts and exact catalog URLs in the Admin Basic
                    LLM Chain. Return a JSON reply within 40 seconds for text or 20 seconds after transcription.</p>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Knowledge excerpts from Laravel</p>
                    <x-automation.copy-field label="Knowledge excerpts from Laravel">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">@{{ JSON.stringify($json.body.knowledge_context ?? []) }}</code></pre>
                    </x-automation.copy-field>
                </div>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Admin response from the chain</p>
                    <x-automation.copy-field label="Admin response from the chain">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">@{{ {
    reply: $json.text
} }}</code></pre>
                    </x-automation.copy-field>
                </div>
            </div>
        </details>
    </section>

    <section class="{{ $cardClass }}">
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">fact_check</span>
            4. Verify the result
        </h2>
        <ol class="list-decimal space-y-2 pl-5 marker:font-semibold marker:text-primary">
            <li>Keep the Production URL saved. In n8n, click <strong>Listen for test event</strong>, then click
                <strong>Send test request</strong> in Credentials. Laravel changes /webhook/ to /webhook-test/ for this
                request only. Confirm a text reply, then publish the workflow.</li>
            <li>Client previews use the saved URL directly. In the client dashboard, run Test Facebook reply and Test
                WhatsApp reply against the published workflow. Ask for the assistant’s name and a fact from an indexed
                PDF. Previews stay in the dashboard.</li>
            <li>Send real text and voice messages. Check <a wire:navigate
                    href="{{ route('admin.automation', ['tab' => 'conversations']) }}">Overview → Conversations</a> for
                Techwave and <a wire:navigate href="{{ route('admin.automation.customer-setups') }}">Customer
                    Setups</a> → View details → Conversations for clients.</li>
        </ol>
        <details class="rounded-lg border border-slate-200">
            <summary class="cursor-pointer bg-slate-50 px-4 py-3 font-semibold text-on-surface">Knowledge indexing and
                queue workers</summary>
            <div class="min-w-0 space-y-3 border-t border-slate-200 p-4">
                <p>Configure <a wire:navigate
                        href="{{ route('admin.automation.credentials', ['tab' => 'openai']) }}">OpenAI embeddings</a>
                    for both Techwave and client indexing. Techwave accepts PDF, DOCX or a public website URL. Clients
                    upload PDFs. The file limit is 20 MiB. The worker needs pdftotext for readable PDFs.</p>
                <p>Laravel extracts text, creates embeddings and writes them to PostgreSQL with pgvector. Run both
                    workers separately and wait for Indexed. For database queues, set retry_after above the 480-second
                    indexing timeout.</p>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Messages and profile updates</p>
                    <x-automation.copy-field label="Messages and profile updates">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">php artisan queue:work</code></pre>
                    </x-automation.copy-field>
                </div>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Knowledge indexing</p>
                    <x-automation.copy-field label="Knowledge indexing">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">php artisan queue:work --queue=knowledge --timeout=480</code></pre>
                    </x-automation.copy-field>
                </div>
                <p>For previously external sources, use Re-index in Overview to move them to Laravel indexing.</p>
            </div>
        </details>
        <details class="rounded-lg border border-slate-200">
            <summary class="cursor-pointer bg-slate-50 px-4 py-3 font-semibold text-on-surface">Memory, plan permissions
                and usage</summary>
            <div class="min-w-0 space-y-3 border-t border-slate-200 p-4">
                <p>Use the complete key for live chats. Skip persistent memory and external actions for previews. A
                    setup can have many conversations.</p>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Live session key</p>
                    <x-automation.copy-field label="Live session key">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">@{{ $('Laravel Webhook').first().json.body.memory_key }}</code></pre>
                    </x-automation.copy-field>
                </div>
                <p>Laravel handles direct ORDER and BOOK requests. For other wording, pass the action name from Client
                    Reply in reply or action. Laravel checks permissions, collects each field, and waits for YES before
                    saving. CANCEL discards the draft. Do not create a second order or booking in n8n.</p>
                <p>Laravel sends disabled channel and voice messages directly on connected, enabled channels. For a
                    requested action that fails its permission check, skip the action and return the feature key below.
                    Use appointment_booking or crm_integration for the other actions. Laravel supplies the saved message
                    for both live chats and previews.</p>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Disabled order collection · Respond to Webhook</p>
                    <x-automation.copy-field label="Disabled order collection · Respond to Webhook">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{"blocked_feature":"order_collection"}</code></pre>
                    </x-automation.copy-field>
                </div>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Order permission</p>
                    <x-automation.copy-field label="Order permission">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">@{{ $('Laravel Webhook').first().json.body.event === 'client.automation.message' && $('Laravel Webhook').first().json.body.features?.order_collection === true }}</code></pre>
                    </x-automation.copy-field>
                </div>
                <p>Optionally return actual provider usage beside reply or transcript. Omit unknown costs. Customer
                    Setups reports n8n usage separately from Laravel embeddings.</p>
                <div class="min-w-0 space-y-2">
                    <p class="text-sm font-semibold text-on-surface">Example response with usage</p>
                    <x-automation.copy-field label="Example response with usage">
                        <pre class="{{ $exampleClass }}"><code class="{{ $codeClass }}">{"reply":"Hello","usage":{"total_tokens":150,"cost_usd":0.00012}}</code></pre>
                    </x-automation.copy-field>
                </div>
            </div>
        </details>
        <details class="rounded-lg border border-slate-200">
            <summary class="cursor-pointer bg-slate-50 px-4 py-3 font-semibold text-on-surface">Troubleshoot a missing
                reply</summary>
            <div class="min-w-0 space-y-3 border-t border-slate-200 p-4">
                <dl class="divide-y divide-slate-100">
                    @foreach ([
        'Empty inbox' => 'Check the public callback, verify token, app secret, Meta subscription and saved account ID. Laravel stores matching incoming messages before it calls n8n.',
        'n8n 404 · Webhook not registered' => 'Check the URL selected for this customer, starting with the dedicated workflow, then the service override and client default. Match the host and path to the published POST webhook. Replace any saved /webhook-test/ URL with the Production URL. For a Credentials test, start the test listener again.',
        'n8n 401 or 403' => 'Check the selected workflow’s Header Auth. Use Authorization with Bearer followed by a space and the token. Save only the token in Laravel.',
        'Incoming message only' => 'Check the default queue worker, live replies, conversation pause, setup pause, paid service period and plan flags. Confirm the production webhook URL and its matching token.',
        'No knowledge matches' => 'Check the knowledge worker and the OpenAI key. For no_indexed_sources, enable and index a PDF. For missing_chunks, re-index the listed IDs. For unavailable, check PostgreSQL. If ready, review the question and similarity threshold.',
        'Voice download failed' => 'Set APP_URL to the reachable HTTPS origin and restart queue workers after config changes. Check the tunnel, trusted origin, signed query and expiry for both channels.',
        'Missing prompt or no_reply' => 'Choose Define below. Inspect the output field and return a JSON object with a nonempty reply or transcript. Check the branch timeout and processing_failed jobs.',
        'Accepted, retrying or unknown' => 'Accepted means Meta accepted the request. Check delivery updates separately. Temporary failures can retry the stored reply. For unknown delivery, verify the channel before resending to avoid duplicates.',
    ] as $symptom => $fix)
                        <div class="grid gap-1 py-3 sm:grid-cols-[13rem_1fr] sm:gap-5">
                            <dt class="font-semibold text-on-surface">{{ $symptom }}</dt>
                            <dd>{{ $fix }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </details>
    </section>
</div>
