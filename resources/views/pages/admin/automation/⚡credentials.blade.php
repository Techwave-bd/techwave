<?php

use App\Models\AutomationWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin-app')] #[Title('Automation Credentials')] class extends Component {
    public array $integration = [
        'n8n_url' => '',
        'meta_version' => '',
        'api_token' => '',
        'n8n_token' => '',
        'meta_app_secret' => '',
        'meta_verify_token' => '',
    ];

    #[Locked]
    public ?string $testReply = null;

    #[Locked]
    public string $activeTab = 'integration';

    public string $openAiKey = '';

    private function workspace(): AutomationWorkspace
    {
        $role = auth()->user()?->role;
        abort_unless(($role->value ?? $role) === 'admin', 403);

        return AutomationWorkspace::techwave();
    }

    public function mount(): void
    {
        $workspace = $this->workspace();
        $this->activeTab = request()->query('tab') === 'openai' ? 'openai' : 'integration';
        $settings = AutomationWorkspace::integration($workspace);
        $this->integration['n8n_url'] = $settings['n8n_url'] ?? '';
        $this->integration['meta_version'] = $settings['meta_version'] ?? '';
    }

    public function saveIntegration(): void
    {
        $workspace = $this->workspace();
        $data = $this->validate([
            'integration.n8n_url' => 'required|url:https|max:2048',
            'integration.meta_version' => ['required', 'regex:/^v[0-9]+\.[0-9]+$/'],
            'integration.api_token' => 'nullable|string|regex:/^\S+$/|max:4096',
            'integration.n8n_token' => 'nullable|string|regex:/^\S+$/|max:4096',
            'integration.meta_app_secret' => 'nullable|string|regex:/^\S+$/|max:4096',
            'integration.meta_verify_token' => 'nullable|string|regex:/^\S+$/|max:4096',
        ])['integration'];

        DB::transaction(function () use ($workspace, $data): void {
            $current = AutomationWorkspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $current->integration_settings = array_filter($data, fn($value) => filled($value)) + ($current->integration_settings ?? []);
            $current->save();
        });

        foreach (['api_token', 'n8n_token', 'meta_app_secret', 'meta_verify_token'] as $key) {
            $this->integration[$key] = '';
        }

        $this->dispatch('automation-credentials-saved');
        $this->dispatch('toast', message: 'Integration settings saved.', type: 'success');
    }

    public function revealIntegrationSecret(string $key): ?string
    {
        abort_unless(in_array($key, ['api_token', 'n8n_token', 'meta_app_secret', 'meta_verify_token', 'knowledge_openai_key'], true), 404);

        $value = $this->workspace()->integration_settings[$key] ?? null;

        return filled($value) ? $value : null;
    }

    public function saveOpenAiKey(): void
    {
        $workspace = $this->workspace();
        $data = $this->validate(
            ['openAiKey' => 'required|string|regex:/^\S+$/|max:4096'],
            [],
            [
                'openAiKey' => 'OpenAI API key',
            ],
        );

        DB::transaction(function () use ($workspace, $data): void {
            $current = AutomationWorkspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $current->integration_settings = ['knowledge_openai_key' => $data['openAiKey']] + ($current->integration_settings ?? []);
            $current->save();
        });

        $this->reset('openAiKey');
        $this->dispatch('automation-openai-key-saved');
        $this->dispatch('toast', message: 'OpenAI API key saved.', type: 'success');
    }

    public function sendTestRequest(): void
    {
        $workspace = $this->workspace();
        $this->reset('testReply');
        try {
            $input = $this->validate([
                'integration.n8n_url' => 'required|url:https|max:2048',
                'integration.n8n_token' => 'nullable|string|regex:/^\S+$/|max:4096',
            ])['integration'];
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->dispatch('toast', message: $exception->getMessage(), type: 'error');
            throw $exception;
        }

        $url = Uri::of($input['n8n_url']);
        $path = preg_replace('~/webhook/~', '/webhook-test/', parse_url($input['n8n_url'], PHP_URL_PATH) ?? '', 1);
        if (!preg_match('~/webhook-test/.+~', $path)) {
            $this->dispatch('toast', message: 'Enter the Production URL or Test URL copied from your n8n Webhook node.', type: 'error');
            return;
        }

        $settings = AutomationWorkspace::integration($workspace);
        $token = $input['n8n_token'] ?? '';
        if (blank($token)) {
            $savedUrl = Uri::of($settings['n8n_url'] ?? '');
            if ($url->host() === $savedUrl->host() && $url->port() === $savedUrl->port()) {
                $token = $settings['n8n_token'] ?? '';
            }
        }
        if (blank($token)) {
            $this->dispatch('toast', message: 'Enter the n8n webhook bearer token for this URL.', type: 'error');
            return;
        }

        $rateKey = 'automation-webhook-test:' . auth()->id();
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            $this->dispatch('toast', message: 'Too many test requests. Try again in a minute.', type: 'error');
            return;
        }
        RateLimiter::hit($rateKey, 60);

        try {
            $result = Http::withToken($token)
                ->withoutRedirecting()
                ->timeout(40)
                ->post((string) $url->withPath($path), [
                    'event_id' => 'test-' . Str::uuid(),
                    'workspace_id' => $workspace->id,
                    'channel' => 'messenger',
                    'conversation_id' => null,
                    'message' => 'Do you offer website design and development?',
                    'history' => [],
                ]);
        } catch (ConnectionException) {
            $this->dispatch('toast', message: 'Could not reach n8n or the request timed out.', type: 'error');
            return;
        }

        $error = match ($result->status()) {
            401, 403 => 'n8n rejected the webhook token. Check the Webhook node’s Header Auth credential.',
            404 => 'The test webhook is not listening. Click Listen for test event in n8n and try again.',
            default => $result->successful() ? null : "n8n returned HTTP {$result->status()}. Check the n8n execution.",
        };
        if ($error !== null) {
            $this->dispatch('toast', message: $error, type: 'error');
            return;
        }

        $reply = $result->json('reply');
        if (!is_string($reply) || blank($reply)) {
            $this->dispatch('toast', message: 'n8n responded without a reply. Check the Respond to Webhook node.', type: 'error');
            return;
        }

        $this->testReply = Str::limit(str_replace($token, '[redacted]', $reply), 4000);
        $this->dispatch('toast', message: 'n8n webhook test passed.', type: 'success');
    }

    public function with(): array
    {
        $workspace = $this->workspace();
        $settings = $workspace->integration_settings ?? [];

        return [
            'savedIntegrationKeys' => array_keys(array_filter($settings, fn($value) => filled($value))),
            'embeddingTokens' => (int) ($workspace->openai_embedding_tokens ?? 0),
            'embeddingCost' => (int) ($workspace->openai_embedding_cost_nanos ?? 0) / 1_000_000_000,
            'unpricedEmbeddingTokens' => (int) ($workspace->openai_embedding_unpriced_tokens ?? 0),
        ];
    }
};
?>

<div class="mx-auto w-full space-y-8">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-h1 font-h1 text-on-surface">Automation Credentials</h1>
            <p class="mt-1 text-body-md font-body-md text-secondary">
                Manage n8n, Meta, and OpenAI credentials for automation.
            </p>
        </div>
        <a href="{{ route('admin.automation.integration') }}" wire:navigate
            class="inline-flex shrink-0 items-center gap-2 self-start rounded-lg border border-outline-variant bg-white px-3 py-2 text-label-md text-on-surface transition-colors hover:bg-slate-50">
            <span class="material-symbols-outlined text-[20px] text-primary"
                aria-hidden="true">integration_instructions</span>
            Setup guide
        </a>
    </div>

    <nav aria-label="Automation credential sections"
        class="flex flex-wrap gap-2 rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
        @foreach ([
        'integration' => ['label' => 'n8n & Meta', 'icon' => 'hub'],
        'openai' => ['label' => 'OpenAI', 'icon' => 'key'],
    ] as $tab => $details)
            <a href="{{ route('admin.automation.credentials', ['tab' => $tab]) }}" wire:navigate
                @if ($activeTab === $tab) aria-current="page" @endif @class([
                    'inline-flex items-center gap-2 rounded-lg px-4 py-2.5 text-sm font-semibold transition',
                    'bg-primary text-white shadow-sm' => $activeTab === $tab,
                    'text-slate-600 hover:bg-slate-50 hover:text-primary' =>
                        $activeTab !== $tab,
                ])>
                <span class="material-symbols-outlined text-[20px]" aria-hidden="true">{{ $details['icon'] }}</span>
                {{ $details['label'] }}
            </a>
        @endforeach
    </nav>

    @php
        $fieldClass = 'w-full rounded border border-outline-variant px-4 py-2.5 text-on-surface';
        $labelClass = 'block font-label-md text-on-surface';
    @endphp

    @if ($activeTab === 'integration')
        <form wire:submit="saveIntegration" class="space-y-6">
            <div class="rounded-xl border border-slate-200 bg-white p-8 shadow-sm">
                <h3 class="mb-2 flex items-center gap-2 text-h3 font-h2 text-on-surface">
                    <span class="material-symbols-outlined text-primary" aria-hidden="true">link</span>
                    Connection settings
                </h3>
                <p class="mb-6 text-body-sm font-body-sm text-secondary">
                    Configure the n8n webhook and copy the callback URL into your Meta app.
                </p>

                <div class="mb-6 space-y-2">
                    <label for="automation-meta-webhook" class="{{ $labelClass }}">Meta webhook URL</label>
                    <x-automation.copy-field label="Meta webhook URL">
                        <input id="automation-meta-webhook" readonly value="{{ route('automation.webhook') }}"
                            class="{{ $fieldClass }}">
                    </x-automation.copy-field>
                </div>

                <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                    <div class="space-y-2">
                        <label for="automation-n8n-url" class="{{ $labelClass }}">n8n production webhook URL</label>
                        <x-automation.copy-field label="n8n production webhook URL">
                            <input id="automation-n8n-url" type="url" wire:model="integration.n8n_url" required
                                placeholder="https://n8n.example.com/webhook/automation" class="{{ $fieldClass }}">
                        </x-automation.copy-field>
                        @error('integration.n8n_url')
                            <p class="text-sm text-red-500">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <label for="automation-meta-version" class="{{ $labelClass }}">Meta Graph API version</label>
                        <x-automation.copy-field label="Meta Graph API version">
                            <input id="automation-meta-version" wire:model="integration.meta_version" required
                                placeholder="v20.0" class="{{ $fieldClass }}">
                        </x-automation.copy-field>
                        @error('integration.meta_version')
                            <p class="text-sm text-red-500">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-8 shadow-sm">
                <h3 class="mb-2 flex items-center gap-2 text-h3 font-h2 text-on-surface">
                    <span class="material-symbols-outlined text-primary" aria-hidden="true">key</span>
                    Tokens and secrets
                </h3>
                <p class="mb-6 text-body-sm font-body-sm text-secondary">
                    Saved secrets are encrypted and hidden. Leave a secret field blank to keep its current value.
                </p>

                <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                    @foreach (['api_token' => 'Laravel API bearer token', 'n8n_token' => 'n8n webhook bearer token', 'meta_app_secret' => 'Meta app secret', 'meta_verify_token' => 'Meta webhook verify token'] as $key => $label)
                        @php($saved = in_array($key, $savedIntegrationKeys, true))
                        <div class="space-y-2" x-data="{
                            visible: false,
                            savedToken: '',
                            loadingToken: false,
                            enteredToken() { return document.getElementById('automation-{{ $key }}').value; },
                            secretToCopy() {
                                return this.enteredToken() || this.savedToken || ({{ $saved ? 'true' : 'false' }} ? this.fetchToken() : '');
                            },
                            async fetchToken() {
                                this.loadingToken = true;
                                try {
                                    this.savedToken = await this.$wire.revealIntegrationSecret('{{ $key }}') || '';
                                    return this.savedToken;
                                } finally {
                                    this.loadingToken = false;
                                }
                            },
                        }"
                            x-on:automation-credentials-saved.window="visible = false; savedToken = ''">
                            <label for="automation-{{ $key }}"
                                class="{{ $labelClass }}">{{ $label }}</label>
                            <x-automation.copy-field :label="$label" value-expression="secretToCopy()"
                                :with-trailing-action="true">
                                <div class="relative">
                                    <input id="automation-{{ $key }}"
                                        x-show="!(visible && savedToken && !enteredToken())" type="password"
                                        x-bind:type="visible ? 'text' : 'password'"
                                        wire:model="integration.{{ $key }}" autocomplete="new-password"
                                        placeholder="{{ $saved ? '••••••••••••••••' : 'Enter ' . $label }}"
                                        class="{{ $fieldClass }} pr-24">
                                    <input x-cloak x-show="visible && savedToken && !enteredToken()"
                                        x-bind:value="visible && !enteredToken() ? savedToken : ''" readonly
                                        aria-label="Saved {{ $label }}" class="{{ $fieldClass }} pr-24">
                                    <button type="button" x-bind:disabled="loadingToken"
                                        x-bind:aria-label="visible ? 'Hide {{ $label }}' : 'Show {{ $label }}'"
                                        x-bind:title="visible ? 'Hide {{ $label }}' : 'Show {{ $label }}'"
                                        x-bind:aria-pressed="visible ? 'true' : 'false'"
                                        x-on:click="
                                        if (visible) {
                                            visible = false;
                                            return;
                                        }
                                        if (enteredToken() || savedToken || !{{ $saved ? 'true' : 'false' }}) {
                                            visible = true;
                                            return;
                                        }
                                        await fetchToken();
                                        visible = true;
                                    "
                                        class="absolute inset-y-0 right-11 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded text-primary hover:bg-primary/10 focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-50">
                                        <span class="material-symbols-outlined text-xl" aria-hidden="true"
                                            x-text="visible ? 'visibility_off' : 'visibility'">visibility</span>
                                    </button>
                                </div>
                            </x-automation.copy-field>
                            @if ($saved)
                                <p class="text-xs text-secondary">Saved. Leave blank to keep it or enter a new value to
                                    replace it.</p>
                            @endif
                            @error('integration.' . $key)
                                <p class="text-sm text-red-500">{{ $message }}</p>
                            @enderror
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="text-h3 font-h2 text-on-surface">Test n8n webhook</h2>
                <p class="mb-6 text-body-sm font-body-sm text-secondary">Enter your n8n test webhook URL and token
                    above, then click <strong>Listen for
                        test event</strong> in n8n.</p>
                <button type="button" wire:click="sendTestRequest" wire:loading.attr="disabled"
                    wire:target="sendTestRequest"
                    class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-outline-variant bg-white px-4 py-2 text-sm font-semibold text-on-surface hover:bg-slate-50 disabled:opacity-60">
                    <span class="material-symbols-outlined text-lg text-primary" aria-hidden="true">send</span>
                    <span wire:loading.remove wire:target="sendTestRequest">Send test request</span>
                    <span wire:loading wire:target="sendTestRequest">Waiting for n8n…</span>
                </button>
                @if ($testReply)
                    <div class="space-y-1 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-on-surface">
                        <p class="font-semibold">Reply from n8n</p>
                        <p class="whitespace-pre-wrap wrap-break-word">{{ $testReply }}</p>
                    </div>
                @endif
            </div>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-body-sm font-body-sm text-secondary">Changes apply to the shared Techwave automation
                    workspace.</p>
                <button type="submit" wire:loading.attr="disabled" wire:target="saveIntegration"
                    class="inline-flex cursor-pointer items-center justify-center gap-2 rounded-lg bg-primary px-6 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                    <span wire:loading.remove wire:target="saveIntegration"
                        class="material-symbols-outlined text-[20px]" aria-hidden="true">save</span>
                    <span wire:loading.remove wire:target="saveIntegration">Save integration settings</span>
                    <span wire:loading wire:target="saveIntegration" class="inline-flex items-center gap-2">
                        <span class="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                        Saving...
                    </span>
                </button>
            </div>
        </form>
    @else
        <section aria-labelledby="openai-usage-title"
            class="space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 id="openai-usage-title" class="text-h3 font-h2 text-on-surface">Embedding usage</h2>
            <dl class="grid grid-cols-2 gap-3">
                <div>
                    <dt class="text-sm text-secondary">Embedding tokens used</dt>
                    <dd class="font-semibold tabular-nums text-on-surface">{{ number_format($embeddingTokens) }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-secondary">Estimated cost (USD)</dt>
                    <dd class="font-semibold tabular-nums text-on-surface">{{ number_format($embeddingCost, 8) }}</dd>
                </div>
                @if ($unpricedEmbeddingTokens > 0)
                    <div class="col-span-2 text-xs text-secondary">
                        <dt class="sr-only">Estimate coverage</dt>
                        <dd>No rate is configured for {{ number_format($unpricedEmbeddingTokens) }} of these tokens.
                        </dd>
                    </div>
                @endif
            </dl>
        </section>

        <form wire:submit="saveOpenAiKey" class="space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-h3 font-h2 text-on-surface">OpenAI embeddings</h2>
            @php($openAiKeySaved = in_array('knowledge_openai_key', $savedIntegrationKeys, true))
            <div class="space-y-2" x-data="{ visible: false, savedToken: '', loadingToken: false }"
                x-on:automation-openai-key-saved.window="visible = false; savedToken = ''">
                <label for="automation-openai-key" class="{{ $labelClass }}">
                    OpenAI API key
                </label>
                <div class="relative">
                    <input id="automation-openai-key" x-ref="secret"
                        x-show="!(visible && savedToken && !$refs.secret.value)" type="password"
                        x-bind:type="visible ? 'text' : 'password'" wire:model="openAiKey" autocomplete="new-password"
                        spellcheck="false"
                        placeholder="{{ $openAiKeySaved ? '••••••••••••••••' : 'Enter OpenAI API key' }}"
                        class="{{ $fieldClass }} pr-12">
                    <input x-cloak x-show="visible && savedToken && !$refs.secret.value"
                        x-bind:value="visible && !$refs.secret.value ? savedToken : ''" readonly
                        aria-label="Saved OpenAI API key" class="{{ $fieldClass }} pr-12">
                    <button type="button" x-bind:disabled="loadingToken"
                        x-bind:aria-label="visible ? 'Hide OpenAI API key' : 'Show OpenAI API key'"
                        x-bind:title="visible ? 'Hide OpenAI API key' : 'Show OpenAI API key'"
                        x-bind:aria-pressed="visible ? 'true' : 'false'"
                        x-on:click="
                        if (visible) {
                            visible = false;
                            return;
                        }
                        if ($refs.secret.value || savedToken || !{{ $openAiKeySaved ? 'true' : 'false' }}) {
                            visible = true;
                            return;
                        }
                        loadingToken = true;
                        try {
                            savedToken = await $wire.revealIntegrationSecret('knowledge_openai_key') || '';
                            visible = true;
                        } finally {
                            loadingToken = false;
                        }
                    "
                        class="absolute inset-y-0 right-1 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded text-primary hover:bg-primary/10 focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-50">
                        <span class="material-symbols-outlined text-xl" aria-hidden="true"
                            x-text="visible ? 'visibility_off' : 'visibility'">visibility</span>
                    </button>
                </div>
                @error('openAiKey')
                    <p class="text-sm text-red-500">{{ $message }}</p>
                @enderror
            </div>
            <button type="submit" wire:loading.attr="disabled" wire:target="saveOpenAiKey"
                class="rounded bg-primary px-4 py-2.5 font-semibold text-on-primary disabled:opacity-60">
                Save API key
            </button>
        </form>
    @endif
</div>
