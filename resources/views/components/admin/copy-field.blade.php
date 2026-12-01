@props(['label'])

<div x-data="{ status: '', copied: false, resetTimer: null }">
    <div class="relative">
        <div class="min-w-0 [&_input]:pr-12 [&_pre]:pr-12" x-ref="value">{{ $slot }}</div>
        <button type="button" aria-label="Copy {{ $label }}" title="Copy {{ $label }}"
            class="absolute inset-y-0 right-1 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded text-primary hover:bg-primary/10 focus-visible:outline-2 focus-visible:outline-primary"
            x-on:click="
                clearTimeout(resetTimer);
                copied = false;
                const input = $refs.value.querySelector('input');
                const value = input ? input.value : $refs.value.querySelector('code').textContent;
                if (!value.trim()) {
                    status = 'There is no value to copy.';
                    return;
                }
                try {
                    await navigator.clipboard.writeText(value);
                    copied = true;
                    status = 'Copied.';
                    resetTimer = setTimeout(() => status = '', 1800);
                } catch {
                    input?.select();
                    status = 'Clipboard access is unavailable. Copy the value manually.';
                }
            ">
            <span class="material-symbols-outlined text-xl" aria-hidden="true">content_copy</span>
        </button>
        <p x-cloak x-show="status" role="status" x-text="status"
            x-bind:class="copied ? 'bg-emerald-700 text-white' : 'bg-slate-800 text-white'"
            class="pointer-events-none absolute right-1 bottom-full z-10 mb-1 max-w-64 rounded-md px-2.5 py-1.5 text-xs font-medium shadow-sm"></p>
    </div>
</div>
