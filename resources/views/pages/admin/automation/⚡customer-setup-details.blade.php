<?php

use App\Models\AutomationIntake;
use App\Models\AutomationWorkspace;
use App\Models\ClientAutomationSetup;
use App\Services\Automation\SetupContextToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin-app')] #[Title('Customer Setup Details')] class extends Component {
    use withPagination;

    #[Locked]
    public int $setupId;

    public string $clientPrompt = '';

    public bool $useDedicatedWorkflow = false;

    public string $workflowUrl = '';

    public string $workflowToken = '';

    public function boot(): void
    {
        $role = auth()->user()?->role;
        abort_unless(($role->value ?? $role) === 'admin', 403);
    }

    public function mount(int $setup): void
    {
        $this->setupId = $setup;
        $workspace = AutomationWorkspace::where('key', 'client-setup-'.$setup)->first();
        $this->clientPrompt = $workspace?->instructions ?? '';
        $dedicated = $workspace?->integration_settings['dedicated_workflow'] ?? null;
        $this->useDedicatedWorkflow = $dedicated !== null;
        $this->workflowUrl = $dedicated['url'] ?? '';
    }

    public function saveWorkflow(): void
    {
        $this->workflowUrl = trim($this->workflowUrl);
        $this->workflowToken = trim($this->workflowToken);
        if ($this->useDedicatedWorkflow) {
            $this->validate([
                'workflowUrl' => ['required', 'url:https', 'max:2048', function ($attribute, $value, $fail) {
                    $parts = parse_url($value);
                    if (! isset($parts['host']) || isset($parts['user']) || isset($parts['fragment'])
                        || str_contains($parts['path'] ?? '', '/webhook-test/')) {
                        $fail('Enter the production HTTPS webhook URL without credentials or a fragment.');
                    }
                }],
                'workflowToken' => ['nullable', 'string', 'max:4096', 'regex:/^\S+$/D'],
            ]);
        }

        DB::transaction(function () {
            ClientAutomationSetup::lockForUpdate()->findOrFail($this->setupId);
            $key = 'client-setup-'.$this->setupId;
            if ($this->useDedicatedWorkflow) {
                AutomationWorkspace::firstOrCreate(['key' => $key]);
            }
            $workspace = AutomationWorkspace::where('key', $key)->lockForUpdate()->first();
            if (! $workspace) {
                return;
            }

            $settings = $workspace->integration_settings ?? [];
            if ($this->useDedicatedWorkflow) {
                $saved = $settings['dedicated_workflow'] ?? [];
                $token = $this->workflowToken;
                if (blank($token) && ($saved['url'] ?? null) === $this->workflowUrl) {
                    $token = $saved['token'] ?? null;
                }
                if (blank($token)) {
                    throw ValidationException::withMessages([
                        'workflowToken' => 'Enter the bearer token for this webhook URL.',
                    ]);
                }
                $settings['dedicated_workflow'] = ['url' => $this->workflowUrl, 'token' => $token];
            } else {
                unset($settings['dedicated_workflow']);
            }
            $workspace->integration_settings = $settings;
            $workspace->save();
        });

        $this->reset('workflowToken');
        if (! $this->useDedicatedWorkflow) {
            $this->reset('workflowUrl');
        }
        $this->resetValidation(['workflowUrl', 'workflowToken']);
        $this->dispatch('automation-credentials-saved');
        $this->dispatch('toast', message: $this->useDedicatedWorkflow ? 'Dedicated workflow saved.' : 'Default routing restored.', type: 'success');
    }

    public function revealIntegrationSecret(string $key): ?string
    {
        abort_unless($key === 'dedicated_workflow_token', 404);
        ClientAutomationSetup::findOrFail($this->setupId);

        return AutomationWorkspace::where('key', 'client-setup-'.$this->setupId)
            ->value('integration_settings')['dedicated_workflow']['token'] ?? null;
    }

    public function saveClientPrompt(): void
    {
        $this->validate(['clientPrompt' => 'nullable|string|max:8000']);
        ClientAutomationSetup::findOrFail($this->setupId);

        $this->clientPrompt = trim($this->clientPrompt);
        $key = 'client-setup-'.$this->setupId;
        if ($this->clientPrompt === '') {
            AutomationWorkspace::where('key', $key)->update(['instructions' => null]);
        } else {
            AutomationWorkspace::updateOrCreate(['key' => $key], ['instructions' => $this->clientPrompt]);
        }

        $this->dispatch('toast', message: $this->clientPrompt === '' ? 'Client prompt cleared.' : 'Client prompt saved.', type: 'success');
    }

    public function issueContextToken(): string
    {
        ClientAutomationSetup::findOrFail($this->setupId);

        return SetupContextToken::issue($this->setupId);
    }

    public function revokeContextToken(): void
    {
        SetupContextToken::revoke($this->setupId);
        $this->dispatch('toast', message: 'Context token revoked.', type: 'success');
    }

    public function with(): array
    {
        $setup = ClientAutomationSetup::with([
            'order.user:id,name,email',
            'order.servicePlan:id,name,service_option_id',
            'order.servicePlan.serviceOption:id,card_title',
        ])->findOrFail($this->setupId, ['id', 'order_id', 'paused', 'created_at']);

        $workspace = AutomationWorkspace::where('key', 'client-setup-'.$setup->id)->first(['id', 'integration_settings']);

        return [
            'setup' => $setup,
            'dedicatedSaved' => isset($workspace?->integration_settings['dedicated_workflow']),
            'intakes' => AutomationIntake::where('setup_id', $setup->id)->whereNotNull('confirmed_at')
                ->latest('confirmed_at')->latest('id')->paginate(10, ['*'], 'requests'),
            'workspaceId' => $workspace?->id,
        ];
    }
};
?>

<div class="mx-auto w-full space-y-6">
    <header class="space-y-3">
        <a href="{{ route('admin.automation.customer-setups') }}" wire:navigate
            class="inline-flex items-center gap-1.5 rounded-sm text-sm font-semibold text-primary transition-colors duration-150 hover:text-blue-600 hover:no-underline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary">
            <span class="material-symbols-outlined text-[18px]" aria-hidden="true">arrow_back</span>
            Customer Setups
        </a>
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-xl font-semibold text-on-surface md:text-h1 md:font-h1">Customer setup #{{ $setup->id }}</h1>
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
                'bg-amber-50 text-amber-700' => $setup->paused,
                'bg-emerald-50 text-emerald-700' => !$setup->paused,
            ])>
                <span class="size-1.5 rounded-full bg-current" aria-hidden="true"></span>
                {{ $setup->paused ? 'Paused' : 'Active' }}
            </span>
        </div>
    </header>

    @php
        $tabs = [
            'details' => ['label' => 'Setup details', 'icon' => 'badge'],
            'workflow' => ['label' => 'n8n workflow', 'icon' => 'account_tree'],
            'prompt' => ['label' => 'Client prompt', 'icon' => 'psychology'],
            'postman' => ['label' => 'Postman access', 'icon' => 'key'],
            'conversations' => ['label' => 'Conversations', 'icon' => 'forum'],
            'requests' => ['label' => 'Orders and appointments', 'icon' => 'assignment'],
        ];
    @endphp

    <div class="space-y-6" x-data="{
        section: @js(array_key_first($tabs)),
        init() {
            const tab = new URLSearchParams(window.location.search).get('tab');
            if (@js(array_keys($tabs)).includes(tab)) this.section = tab;
        },
        selectSection(section) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', section);
            window.history.replaceState(window.history.state, '', url);
            this.section = section;
        }
    }">
        <div class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
            <nav aria-label="Automation sections" class="flex flex-wrap gap-2">
                @foreach ($tabs as $section => $tab)
                    <button type="button" aria-controls="automation-{{ $section }}"
                        x-on:click="selectSection('{{ $section }}')"
                        x-bind:aria-current="section === '{{ $section }}' ? 'true' : null"
                        x-bind:class="section === '{{ $section }}' ? 'bg-primary text-white shadow-sm' :
                            'text-slate-600 hover:bg-slate-50 hover:text-primary'"
                        class="inline-flex cursor-pointer items-center gap-2 rounded-lg px-4 py-2.5 text-sm font-semibold transition">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">{{ $tab['icon'] }}</span>
                        {{ $tab['label'] }}
                    </button>
                @endforeach
            </nav>
        </div>
    <section id="automation-details" x-cloak x-show="section === 'details'" class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8">
        <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">badge</span>
            Setup details
        </h2>
        <dl class="mt-5 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ([
                'Customer' => $setup->order?->user?->name,
                'Email' => $setup->order?->user?->email,
                'Created' => $setup->created_at?->format('M d, Y'),
                'Service' => $setup->order?->servicePlan?->serviceOption?->card_title,
                'Plan' => $setup->order?->servicePlan?->name ?: $setup->order?->plan_name,
                'Workspace ID' => $workspaceId ?? 'No workspace yet',
                'n8n workflow' => $dedicatedSaved ? 'Dedicated workflow' : 'Default routing',
            ] as $label => $value)
                <div class="min-w-0">
                    <dt class="text-sm text-secondary">{{ $label }}</dt>
                    <dd class="mt-1 break-words font-medium text-on-surface">{{ $value ?: 'Unavailable' }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    <form id="automation-workflow" x-cloak x-show="section === 'workflow'" wire:submit="saveWorkflow"
        class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <header class="flex items-center justify-between gap-4 p-5 sm:px-8 sm:py-6">
            <div class="flex min-w-0 items-center gap-3">
                <span class="hidden size-11 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary sm:flex">
                    <span class="material-symbols-outlined" aria-hidden="true">account_tree</span>
                </span>
                <div>
                    <h2 id="workflow-title" class="text-lg font-semibold text-on-surface sm:text-h3">Dedicated workflow</h2>
                    <p id="workflow-scope" class="mt-1 text-sm text-secondary">Use a separate n8n webhook for customer setup #{{ $setupId }}.</p>
                </div>
            </div>
            <button type="button" role="switch" aria-labelledby="workflow-title" aria-describedby="workflow-scope"
                aria-controls="workflow-credentials" x-bind:aria-checked="$wire.useDedicatedWorkflow ? 'true' : 'false'"
                x-on:click="$wire.useDedicatedWorkflow = !$wire.useDedicatedWorkflow"
                wire:loading.attr="disabled" wire:target="saveWorkflow"
                class="inline-flex h-11 shrink-0 cursor-pointer items-center gap-3 rounded-lg focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary disabled:opacity-60">
                <span class="hidden text-sm font-semibold sm:inline" aria-hidden="true"
                    x-bind:class="$wire.useDedicatedWorkflow ? 'text-primary' : 'text-secondary'"
                    x-text="$wire.useDedicatedWorkflow ? 'On' : 'Off'"></span>
                <span aria-hidden="true" class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors"
                    x-bind:class="$wire.useDedicatedWorkflow ? 'bg-primary' : 'bg-slate-300'">
                    <span class="absolute left-0.5 size-5 rounded-full bg-white shadow-sm transition-transform motion-reduce:transition-none"
                        x-bind:class="$wire.useDedicatedWorkflow ? 'translate-x-full' : 'translate-x-0'"></span>
                </span>
            </button>
        </header>

        <div class="border-t border-slate-100 p-5 sm:px-8 sm:py-6">
            <div x-show="!$wire.useDedicatedWorkflow" class="space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-slate-200 bg-slate-50 p-4">
                    <div class="min-w-0">
                        <h3 class="text-sm font-semibold text-on-surface">Default routing</h3>
                        <p class="mt-1 text-sm text-secondary">Use the service webhook when configured. Otherwise, use the shared client webhook.</p>
                    </div>
                    <a href="{{ route('admin.automation.clients') }}" wire:navigate
                        class="inline-flex items-center gap-1.5 rounded-sm text-sm font-semibold text-primary transition-colors duration-150 hover:text-blue-600 hover:no-underline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary">
                        Manage defaults
                        <span class="material-symbols-outlined text-lg" aria-hidden="true">arrow_forward</span>
                    </a>
                </div>
                @if ($dedicatedSaved)
                    <p role="status" class="flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
                        <span class="material-symbols-outlined text-lg" aria-hidden="true">warning</span>
                        Saving will remove this customer’s dedicated URL and bearer token.
                    </p>
                @endif
            </div>

            <fieldset id="workflow-credentials" x-show="$wire.useDedicatedWorkflow" x-bind:disabled="!$wire.useDedicatedWorkflow"
                class="min-w-0 space-y-5">
                <legend class="sr-only">Dedicated n8n credentials</legend>
                <div class="grid min-w-0 gap-5 lg:grid-cols-2">
                    <div class="min-w-0 space-y-2">
                        <label for="dedicated-url" class="block font-label-md text-on-surface">Production webhook URL</label>
                        <x-automation.copy-field label="Production webhook URL">
                            <input id="dedicated-url" type="url" wire:model="workflowUrl" maxlength="2048" required
                                placeholder="https://n8n.example.com/webhook/client-{{ $setupId }}"
                                class="w-full rounded border border-outline-variant px-4 py-2.5 text-on-surface focus:border-primary focus:ring-2 focus:ring-primary/10">
                        </x-automation.copy-field>
                        @error('workflowUrl') <p role="alert" class="text-sm text-red-500">{{ $message }}</p> @enderror
                        <p class="text-xs leading-5 text-secondary">Copy the production URL from the n8n Webhook node.</p>
                    </div>
                    <div class="min-w-0 space-y-2">
                        <label for="dedicated-token" class="block font-label-md text-on-surface">n8n bearer token</label>
                        <x-automation.secret-field id="dedicated-token" label="Dedicated n8n bearer token" model="workflowToken"
                            secret-key="dedicated_workflow_token" :saved="$dedicatedSaved" placeholder="Enter the token without Bearer" />
                        <p class="text-xs leading-5 text-secondary">Enter the matching token whenever you change the URL.</p>
                    </div>
                </div>
                <p class="flex items-start gap-2 text-sm text-secondary">
                    <span class="material-symbols-outlined text-lg text-primary" aria-hidden="true">info</span>
                    This webhook handles Messenger, WhatsApp, voice transcription and dashboard previews.
                </p>
            </fieldset>
        </div>

        <footer class="flex flex-wrap items-center justify-between gap-3 rounded-b-xl border-t border-slate-100 bg-slate-50/60 px-5 py-4 sm:px-8">
            <p class="text-sm text-secondary">
                Saved routing
                <span class="ml-1 font-semibold text-on-surface">{{ $dedicatedSaved ? 'Dedicated workflow' : 'Default routing' }}</span>
            </p>
            <div class="flex w-full flex-wrap items-center gap-3 sm:w-auto">
                <span wire:dirty wire:target="useDedicatedWorkflow,workflowUrl,workflowToken" class="text-xs font-medium text-amber-700">Unsaved changes</span>
                <button type="submit" wire:loading.attr="disabled" wire:target="saveWorkflow"
                    class="inline-flex w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-primary px-5 py-2.5 text-sm font-semibold text-on-primary shadow-sm hover:opacity-90 disabled:opacity-60 sm:w-auto">
                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">save</span>
                    <span wire:loading.remove wire:target="saveWorkflow">Save workflow</span>
                    <span wire:loading wire:target="saveWorkflow">Saving…</span>
                </button>
            </div>
        </footer>
    </form>

    <form id="automation-prompt" x-cloak x-show="section === 'prompt'"
        wire:submit="saveClientPrompt" class="space-y-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8">
        <div class="relative flex items-center gap-2">
            <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                <span class="material-symbols-outlined text-primary" aria-hidden="true">psychology</span>
                <label for="client-prompt">Client prompt</label>
            </h2>
            <span class="group/help inline-flex sm:relative">
                <button type="button" aria-label="Help for Client prompt" aria-describedby="client-prompt-help"
                    class="inline-flex cursor-help rounded-full text-primary focus-visible:outline-2 focus-visible:outline-primary"
                    @click="$el.focus()" @keydown.escape="$el.blur()">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                        viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                        stroke-linecap="round" stroke-linejoin="round" class="size-[18px]" aria-hidden="true">
                        <circle cx="12" cy="12" r="10" />
                        <path d="M9 9.5a3 2.5 0 0 1 6 0c0 2-2 2-3 3.5" />
                        <path d="M12 17h.01" />
                    </svg>
                </button>
                <span id="client-prompt-help" role="tooltip"
                    class="pointer-events-none absolute left-0 top-full z-10 mt-2 w-72 max-w-full rounded-lg bg-slate-900 px-3 py-2 text-xs font-normal text-white opacity-0 shadow-lg transition-opacity group-hover/help:opacity-100 group-focus-within/help:opacity-100 sm:left-1/2 sm:max-w-none sm:-translate-x-1/2">
                    n8n receives these instructions as <code>body.client_prompt</code> for setup #{{ $setup->id }} only.
                    They supplement the core, service and plan rules for previews and live replies.
                    Save a blank field to clear the prompt.
                </span>
            </span>
        </div>
        <textarea id="client-prompt" wire:model="clientPrompt" rows="5" maxlength="8000"
            aria-describedby="client-prompt-help"
            placeholder="For example, ask for the order number before helping with a delivery issue."
            class="block w-full rounded-lg border border-outline-variant bg-white px-4 py-2.5 text-body-md text-on-surface outline-none transition-all placeholder:text-secondary focus:border-primary focus:ring-2 focus:ring-primary/10"></textarea>
        @error('clientPrompt')
            <p role="alert" class="text-sm text-red-500">{{ $message }}</p>
        @enderror
        <div class="flex justify-end">
            <button type="submit" wire:loading.attr="disabled" wire:target="saveClientPrompt"
                class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-primary px-4 py-2.5 text-sm font-semibold text-on-primary hover:opacity-90 disabled:opacity-60">
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">save</span>
                <span wire:loading.remove wire:target="saveClientPrompt">Save prompt</span>
                <span wire:loading wire:target="saveClientPrompt">Saving...</span>
            </button>
        </div>
    </form>

    <section id="automation-postman" x-cloak x-show="section === 'postman'"
        class="space-y-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8"
        x-data="{
            token: '', visible: false, timer: null,
            clearToken() {
                clearTimeout(this.timer);
                this.token = '';
                this.visible = false;
            },
            async issue() {
                this.clearToken();
                this.token = await this.$wire.issueContextToken();
                this.timer = setTimeout(() => this.clearToken(), 15 * 60 * 1000);
            },
            destroy() { this.clearToken(); },
        }" x-on:livewire:navigating.document="clearToken()">
        <div>
            <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                <span class="material-symbols-outlined text-primary" aria-hidden="true">key</span>
                Postman access
            </h2>
            <p class="mt-2 text-sm text-secondary">
                Use Bearer Token authorization to read this setup in Postman. Each token lasts 15 minutes and replaces the previous token for this setup.
            </p>
        </div>
        <div class="space-y-2">
            <label for="setup-context-url" class="block font-label-md text-on-surface">GET request URL</label>
            <x-automation.copy-field label="Setup context URL">
                <input id="setup-context-url" readonly value="{{ route('automation.setup.context', $setup->id) }}"
                    class="w-full rounded border border-outline-variant px-4 py-2.5 font-mono text-sm text-on-surface">
            </x-automation.copy-field>
        </div>
        <div class="flex flex-wrap gap-3">
            <button type="button" x-on:click="issue()" wire:loading.attr="disabled"
                class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-primary px-4 py-2.5 text-sm font-semibold text-on-primary hover:opacity-90 disabled:opacity-60">
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">key</span>
                Get Postman token
            </button>
            <button type="button" x-on:click="await $wire.revokeContextToken(); clearToken()" wire:loading.attr="disabled"
                class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-rose-200 px-4 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-60">
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">block</span>
                Revoke token
            </button>
        </div>
        <div x-cloak x-show="token" class="space-y-2">
            <label for="setup-context-token" class="block font-label-md text-on-surface">Bearer token</label>
            <x-automation.copy-field label="Setup bearer token" :with-trailing-action="true">
                <div class="relative">
                    <input id="setup-context-token" type="password" readonly autocomplete="off"
                        x-bind:type="visible ? 'text' : 'password'" x-bind:value="token"
                        class="w-full rounded border border-outline-variant px-4 py-2.5 font-mono text-sm text-on-surface">
                    <button type="button" x-on:click="visible = !visible"
                        x-bind:aria-label="visible ? 'Hide bearer token' : 'Show bearer token'"
                        class="absolute inset-y-0 right-11 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded text-primary hover:bg-primary/10">
                        <span class="material-symbols-outlined text-xl" aria-hidden="true"
                            x-text="visible ? 'visibility_off' : 'visibility'">visibility</span>
                    </button>
                </div>
            </x-automation.copy-field>
        </div>
    </section>

    <section id="automation-requests" x-cloak x-show="section === 'requests'"
        class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 p-5">
            <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                <span class="material-symbols-outlined text-primary" aria-hidden="true">assignment</span>
                Orders and appointments
                <span class="rounded-full bg-slate-100 px-2 py-1 text-xs text-secondary">{{ $intakes->total() }}</span>
            </h2>
            <button type="button" wire:click="$refresh" wire:loading.attr="disabled"
                class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-outline-variant px-3 py-2 text-sm font-semibold text-primary hover:bg-slate-50">
                <span class="material-symbols-outlined text-lg" aria-hidden="true">refresh</span>
                Refresh
            </button>
        </div>
        <div class="divide-y divide-slate-100 border-t border-slate-100">
            @forelse ($intakes as $entry)
                @php($contact = $entry->details)
                <details wire:key="admin-intake-{{ $entry->id }}" class="text-sm text-on-surface">
                    <summary class="cursor-pointer px-5 py-4 hover:bg-slate-50">
                        <span class="font-semibold text-primary">{{ $entry->appointment_at ? 'Appointment' : 'Order' }} #{{ $entry->id }}</span>
                        <span class="ml-2 break-words font-medium">{{ $contact['name'] }}</span>
                        <span class="ml-2 break-words text-secondary">{{ $entry->appointment_at ? $entry->appointment_at->format('M j, Y g:i A').' '.config('app.timezone') : $contact['product'] }}</span>
                        <span class="ml-2 inline-flex rounded-full px-2 py-1 text-xs font-medium {{ $entry->channel === 'messenger' ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700' }}">
                            {{ $entry->channel === 'messenger' ? 'Messenger' : 'WhatsApp' }}
                        </span>
                    </summary>
                    <dl class="grid gap-4 bg-slate-50 px-5 py-4 sm:grid-cols-2 lg:grid-cols-4">
                        @foreach (['Email' => $contact['email'], 'Phone' => $contact['phone'], 'Delivery address' => $contact['address'] ?? null, 'Confirmed' => $entry->confirmed_at->format('M j, Y g:i A').' '.config('app.timezone')] as $label => $value)
                            @if ($value !== null)
                                <div class="min-w-0">
                                    <dt class="text-xs text-secondary">{{ $label }}</dt>
                                    <dd class="mt-1 break-words font-medium">{{ $value }}</dd>
                                </div>
                            @endif
                        @endforeach
                    </dl>
                </details>
            @empty
                <p class="px-5 py-12 text-center text-sm text-secondary">No confirmed orders or appointments for this setup yet.</p>
            @endforelse
        </div>
        @if ($intakes->hasPages())
            <div class="flex items-center justify-between border-t border-slate-100 px-5 py-4 text-sm">
                <button type="button" wire:click="previousPage('requests')" @disabled($intakes->onFirstPage())
                    class="cursor-pointer font-medium text-primary disabled:cursor-default disabled:opacity-40">Previous</button>
                <span class="text-secondary">Page {{ $intakes->currentPage() }} of {{ $intakes->lastPage() }}</span>
                <button type="button" wire:click="nextPage('requests')" @disabled(!$intakes->hasMorePages())
                    class="cursor-pointer font-medium text-primary disabled:cursor-default disabled:opacity-40">Next</button>
            </div>
        @endif
    </section>

    @if ($workspaceId)
        <livewire:automation.inbox :workspace-id="$workspaceId" :key="'inbox-'.$workspaceId" />
    @else
        <section id="automation-conversations" x-cloak x-show="section === 'conversations'"
            class="rounded-xl border border-slate-200 bg-white p-8 text-center shadow-sm">
            <span class="material-symbols-outlined text-primary" aria-hidden="true">forum</span>
            <h2 class="mt-2 font-semibold text-on-surface">No conversations yet</h2>
            <p class="mt-1 text-sm text-secondary">Chats will appear here once this setup starts receiving messages.</p>
        </section>
    @endif
    </div>
</div>
