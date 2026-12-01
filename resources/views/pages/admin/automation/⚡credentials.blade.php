<?php

use App\Models\AutomationWorkspace;
use Illuminate\Support\Facades\DB;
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

    private function workspace(): AutomationWorkspace
    {
        $role = auth()->user()?->role;
        abort_unless(($role->value ?? $role) === 'admin', 403);

        return AutomationWorkspace::techwave();
    }

    public function mount(): void
    {
        $workspace = $this->workspace();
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
        abort_unless(in_array($key, ['api_token', 'n8n_token', 'meta_app_secret', 'meta_verify_token'], true), 404);

        $value = $this->workspace()->integration_settings[$key] ?? null;

        return filled($value) ? $value : null;
    }

    public function with(): array
    {
        $settings = $this->workspace()->integration_settings ?? [];

        return ['savedIntegrationKeys' => array_keys(array_filter($settings, fn($value) => filled($value)))];
    }
};
?>

<div class="mx-auto w-full space-y-8">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-h1 font-h1 text-on-surface">Automation Credentials</h1>
            <p class="mt-1 text-body-md font-body-md text-secondary">
                Manage the n8n connection, Meta app details, and secret tokens used by automated replies.
            </p>
        </div>
        <a href="{{ route('admin.automation.integration') }}" wire:navigate
            class="inline-flex shrink-0 items-center gap-2 self-start rounded-lg border border-outline-variant bg-white px-3 py-2 text-label-md text-on-surface transition-colors hover:bg-slate-50">
            <span class="material-symbols-outlined text-[20px] text-primary"
                aria-hidden="true">integration_instructions</span>
            Setup guide
        </a>
    </div>

    @php
        $fieldClass = 'w-full rounded border border-outline-variant px-4 py-2.5 text-on-surface';
        $labelClass = 'block font-label-md text-on-surface';
    @endphp

    <form wire:submit="saveIntegration" class="space-y-6">
        <div class="rounded-xl border border-slate-200 bg-white p-8 shadow-sm">
            <h3 class="mb-2 flex items-center gap-2 text-h3 font-h2 text-on-surface">
                <span class="material-symbols-outlined text-primary" aria-hidden="true">link</span>
                Connection settings
            </h3>
            <p class="mb-6 text-body-sm font-body-sm text-secondary">
                Add the HTTPS webhook URL and the Graph API version used by your Meta app.
            </p>

            <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                <div class="space-y-2">
                    <label for="automation-n8n-url" class="{{ $labelClass }}">n8n production webhook URL</label>
                    <x-admin.copy-field label="n8n production webhook URL">
                        <input id="automation-n8n-url" type="url" wire:model="integration.n8n_url" required
                            placeholder="https://n8n.example.com/webhook/automation" class="{{ $fieldClass }}">
                    </x-admin.copy-field>
                    @error('integration.n8n_url')
                        <p class="text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <label for="automation-meta-version" class="{{ $labelClass }}">Meta Graph API version</label>
                    <x-admin.copy-field label="Meta Graph API version">
                        <input id="automation-meta-version" wire:model="integration.meta_version" required
                            placeholder="v20.0" class="{{ $fieldClass }}">
                    </x-admin.copy-field>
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
                    <div class="space-y-2" x-data="{ visible: false, savedToken: '', loadingToken: false }"
                        x-on:automation-credentials-saved.window="visible = false; savedToken = ''">
                        <label for="automation-{{ $key }}"
                            class="{{ $labelClass }}">{{ $label }}</label>
                        <div class="relative">
                            <input id="automation-{{ $key }}" x-ref="secret" x-show="!savedToken"
                                type="password" x-bind:type="visible ? 'text' : 'password'"
                                wire:model="integration.{{ $key }}" autocomplete="new-password"
                                placeholder="{{ $saved ? '••••••••••••••••' : 'Enter ' . $label }}"
                                class="{{ $fieldClass }} pr-12">
                            <input x-cloak x-show="savedToken" x-bind:value="savedToken" readonly
                                aria-label="Saved {{ $label }}" class="{{ $fieldClass }} pr-12">
                            <button type="button" x-bind:disabled="loadingToken"
                                x-bind:aria-label="visible ? 'Hide {{ $label }}' : 'Show {{ $label }}'"
                                x-bind:title="visible ? 'Hide {{ $label }}' : 'Show {{ $label }}'"
                                x-bind:aria-pressed="visible ? 'true' : 'false'"
                                x-on:click="
                                    if (visible) {
                                        visible = false;
                                        savedToken = '';
                                        return;
                                    }
                                    loadingToken = true;
                                    try {
                                        if (!$refs.secret.value && {{ $saved ? 'true' : 'false' }}) {
                                            savedToken = await $wire.revealIntegrationSecret('{{ $key }}') || '';
                                        }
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

        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-body-sm font-body-sm text-secondary">Changes apply to the shared Techwave automation
                workspace.</p>
            <button type="submit" wire:loading.attr="disabled" wire:target="saveIntegration"
                class="inline-flex cursor-pointer items-center justify-center gap-2 rounded-lg bg-primary px-6 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-60">
                <span wire:loading.remove wire:target="saveIntegration" class="material-symbols-outlined text-[20px]"
                    aria-hidden="true">save</span>
                <span wire:loading.remove wire:target="saveIntegration">Save integration settings</span>
                <span wire:loading wire:target="saveIntegration" class="inline-flex items-center gap-2">
                    <span class="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                    Saving...
                </span>
            </button>
        </div>
    </form>
</div>
