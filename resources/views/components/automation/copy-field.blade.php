@props(['label', 'valueExpression' => null, 'withTrailingAction' => false])

<div x-data="{
    status: '', copied: false, copying: false, resetTimer: null,
    destroy() { clearTimeout(this.resetTimer); },
}">
    <div class="relative">
        <div @class(['min-w-0 [&_pre]:pr-12', '[&_input]:pr-24' => $withTrailingAction, '[&_input]:pr-12' => !$withTrailingAction])
            x-ref="value">{{ $slot }}</div>
        <button type="button" aria-label="Copy {{ $label }}" title="Copy {{ $label }}"
            x-bind:disabled="copying"
            class="absolute inset-y-0 right-1 my-auto inline-flex size-9 cursor-pointer items-center justify-center rounded text-primary hover:bg-primary/10 focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-50"
            x-on:click="
                clearTimeout(resetTimer);
                status = '';
                copied = false;
                const input = $refs.value.querySelector('input');
                copying = true;
                try {
                    const value = {{ $valueExpression ?? 'input?.value ?? $refs.value.querySelector("code")?.textContent ?? ""' }};
                    if (!value) {
                        status = 'There is no value to copy.';
                        return;
                    }
                    if (typeof value !== 'string' && typeof ClipboardItem === 'function' && navigator.clipboard?.write) {
                        const item = new ClipboardItem({
                            'text/plain': Promise.resolve(value).then(text => {
                                if (!text?.trim()) throw new Error('Empty clipboard value');
                                return new Blob([text], { type: 'text/plain' });
                            }),
                        });
                        await navigator.clipboard.write([item]);
                    } else {
                        const text = typeof value === 'string' ? value : await value;
                        if (!text?.trim()) {
                            status = 'There is no value to copy.';
                            return;
                        }
                        await navigator.clipboard.writeText(text);
                    }
                    copied = true;
                    status = 'Copied.';
                } catch {
                    status = 'Clipboard access is unavailable. Copy the value manually.';
                } finally {
                    copying = false;
                    resetTimer = setTimeout(() => status = '', 1800);
                }
            ">
            <span class="material-symbols-outlined text-xl" aria-hidden="true">content_copy</span>
        </button>
        <p x-cloak x-show="status" role="status" x-text="status"
            x-bind:class="copied ? 'bg-emerald-700 text-white' : 'bg-slate-800 text-white'"
            class="pointer-events-none absolute right-1 bottom-full z-10 mb-1 max-w-64 rounded-md px-2.5 py-1.5 text-xs font-medium shadow-sm"></p>
    </div>
</div>
