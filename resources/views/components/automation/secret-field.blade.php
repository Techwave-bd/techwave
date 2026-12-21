@props(['id', 'label', 'model', 'secretKey', 'saved', 'placeholder' => null])

<div wire:key="{{ $id }}-{{ $saved ? 'saved' : 'empty' }}" x-data="{
    visible: false,
    savedToken: '',
    loadingToken: false,
    enteredToken() { return document.getElementById('{{ $id }}').value; },
    secretToCopy() {
        return this.enteredToken() || this.savedToken || ({{ $saved ? 'true' : 'false' }} ? this.fetchToken() : '');
    },
    async fetchToken() {
        this.loadingToken = true;
        try {
            this.savedToken = await this.$wire.revealIntegrationSecret('{{ $secretKey }}') || '';
            return this.savedToken;
        } finally {
            this.loadingToken = false;
        }
    },
}" x-on:automation-credentials-saved.window="visible = false; savedToken = ''">
    <x-automation.copy-field :label="$label" value-expression="secretToCopy()" :with-trailing-action="true">
        <div class="relative">
            <input id="{{ $id }}" type="password" autocomplete="new-password" wire:model="{{ $model }}"
                x-show="!(visible && savedToken && !enteredToken())"
                x-bind:type="visible ? 'text' : 'password'"
                placeholder="{{ $saved ? '••••••••••••••••' : ($placeholder ?? 'Enter ' . $label) }}"
                class="w-full rounded border border-outline-variant px-4 py-2.5 pr-24 text-on-surface">
            <input x-cloak x-show="visible && savedToken && !enteredToken()"
                x-bind:value="visible && !enteredToken() ? savedToken : ''" readonly
                aria-label="Saved {{ $label }}"
                class="w-full rounded border border-outline-variant px-4 py-2.5 pr-24 text-on-surface">
            <button type="button" x-bind:disabled="loadingToken"
                x-bind:aria-label="visible ? 'Hide {{ $label }}' : 'Show {{ $label }}'"
                x-bind:title="visible ? 'Hide {{ $label }}' : 'Show {{ $label }}'"
                x-bind:aria-pressed="visible ? 'true' : 'false'"
                x-on:click="
                    if (visible) {
                        visible = false;
                        return;
                    }
                    if (!enteredToken() && !savedToken && {{ $saved ? 'true' : 'false' }}) {
                        await fetchToken();
                    }
                    visible = true;
                "
                class="absolute inset-y-0 right-11 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded text-primary hover:bg-primary/10 focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-50">
                <span class="material-symbols-outlined text-xl" aria-hidden="true"
                    x-text="visible ? 'visibility_off' : 'visibility'">visibility</span>
            </button>
        </div>
    </x-automation.copy-field>
    @if ($saved)
        <p class="mt-2 text-xs text-secondary">Saved. Leave blank to keep it or enter a new value to replace it.</p>
    @endif
    @error($model)
        <p class="mt-2 text-sm text-red-500">{{ $message }}</p>
    @enderror
</div>
