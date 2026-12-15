<?php

use App\Enums\UserRole;
use App\Models\SiteSetting;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin-app')] #[Title('Tracking Integrations')] class extends Component {
    public string $gtm = '';
    public string $pixel = '';
    public bool $gtmEnabled = false;
    public bool $pixelEnabled = false;

    public function boot(): void
    {
        abort_unless(auth()->user()?->role === UserRole::ADMIN, 403);
    }

    public function mount(): void
    {
        $settings = SiteSetting::current();
        $this->gtm = $settings->gtm_id ?? '';
        $this->pixel = $settings->pixel_id ?? '';
        $this->gtmEnabled = (bool) $settings->gtm_enabled;
        $this->pixelEnabled = (bool) $settings->pixel_enabled;
    }

    public function save(): void
    {
        $this->gtm = strtoupper(trim($this->gtm));
        $this->pixel = trim($this->pixel);

        $this->validate(
            [
                'gtm' => [$this->gtmEnabled ? 'required' : 'nullable', 'regex:/^GTM-[A-Z0-9]{4,36}$/'],
                'pixel' => [$this->pixelEnabled ? 'required' : 'nullable', 'regex:/^[0-9]{5,20}$/'],
            ],
            [
                'gtm.*' => 'Enter only the container ID, for example GTM-ABC12345.',
                'pixel.*' => 'Enter only the numeric pixel ID, for example 123456789012345.',
            ],
        );

        SiteSetting::current()->update([
            'gtm_id' => $this->gtm ?: null,
            'pixel_id' => $this->pixel ?: null,
            'gtm_enabled' => $this->gtmEnabled,
            'pixel_enabled' => $this->pixelEnabled,
        ]);

        $this->dispatch('toast', message: 'Tracking settings saved.', type: 'success');
    }
};
?>

<form wire:submit="save" class="mx-auto w-full space-y-6">
    <div>
        <h1 class="text-h1 font-h1 text-on-surface">Tracking Integrations</h1>
        <p class="mt-1 text-body-md text-secondary">Choose which tracking tags load on public pages.</p>
    </div>
    @foreach ([
        'gtm' => ['Google Tag Manager', 'Container ID', 'GTM-XXXXXXX', 'Publish your container in Google Tag Manager to activate its tags.'],
        'pixel' => ['Meta Pixel', 'Pixel ID', '123456789012345', 'Sends PageView events. Leave this off if your Google Tag Manager container already loads this pixel.'],
    ] as $key => [$name, $label, $example, $hint])
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8"
            wire:key="tracking-{{ $key }}">
            <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                <h2 class="flex items-center gap-2 text-h3 font-h2 text-on-surface">
                    @if ($key === 'gtm')
                        <svg class="size-7 shrink-0" aria-hidden="true" fill="#246FDB" viewBox="0 0 24 24"
                            xmlns="http://www.w3.org/2000/svg">
                            <title>Google Tag Manager</title>
                            <path
                                d="M12.003 0a3 3 0 0 0-2.121 5.121l6.865 6.865-4.446 4.541 1.745 1.836a3.432 3.432 0 0 1 .7.739l.012.011-.001.002a3.432 3.432 0 0 1 .609 1.953 3.432 3.432 0 0 1-.09.78l7.75-7.647c.031-.029.067-.05.098-.08.023-.023.038-.052.06-.076a2.994 2.994 0 0 0-.06-4.166l-9-9A2.99 2.99 0 0 0 12.003 0zM8.63 2.133L.88 9.809a2.998 2.998 0 0 0 0 4.238l7.7 7.75a3.432 3.432 0 0 1-.077-.729 3.432 3.432 0 0 1 3.431-3.431 3.432 3.432 0 0 1 .826.101l-5.523-5.81 4.371-4.373-2.08-2.08c-.903-.904-1.193-2.183-.898-3.342zm3.304 16.004a2.932 2.932 0 0 0-2.931 2.931A2.932 2.932 0 0 0 11.934 24a2.932 2.932 0 0 0 2.932-2.932 2.932 2.932 0 0 0-2.932-2.931z" />
                        </svg>
                    @else
                        <svg class="size-7 shrink-0" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                            viewBox="0 0 1024 1024">
                            <circle cx="512" cy="512" r="512" style="fill:#0467df" />
                            <path
                                d="M634.78 314.6c-46.25 0-82.4 34.83-115.12 79.08-45-57.26-82.58-79.08-127.59-79.08C300.31 314.6 230 434 230 560.42c0 79.09 38.26 129 102.36 129 46.13 0 79.31-21.75 138.29-124.85 0 0 24.59-43.42 41.5-73.32q8.89 14.35 18.73 30.93l27.66 46.53c53.86 90.13 83.88 120.69 138.27 120.69 62.44 0 97.19-50.57 97.19-131.31 0-132.34-71.89-243.49-159.22-243.49Zm-209.11 222c-47.82 75-64.36 91.76-91 91.76-27.4 0-43.68-24.05-43.68-66.95 0-91.76 45.75-185.59 100.29-185.59 29.53 0 54.22 17.06 92 71.18-35.87 55.1-57.61 89.64-57.61 89.64Zm180.47-9.44L573.07 472q-13.42-21.83-25.8-40.19c29.8-46 54.39-68.92 83.63-68.92 60.74 0 109.34 89.43 109.34 199.29 0 41.87-13.72 66.17-42.13 66.17-27.24.05-40.25-17.94-91.97-101.15Z"
                                style="fill:#fff" />
                        </svg>
                    @endif
                    {{ $name }}
                </h2>
                <label class="inline-flex cursor-pointer items-center py-2">
                    <input type="checkbox" role="switch" wire:model="{{ $key }}Enabled" class="peer sr-only"
                        aria-label="Enable {{ $name }}">
                    <span aria-hidden="true"
                        class="relative h-6 w-11 rounded-full bg-slate-200 transition-colors after:absolute after:left-0.5 after:top-0.5 after:h-5 after:w-5 after:rounded-full after:border after:border-gray-300 after:bg-white after:transition-transform after:content-[''] peer-checked:bg-primary peer-checked:after:translate-x-full peer-checked:after:border-white peer-focus-visible:ring-2 peer-focus-visible:ring-primary peer-focus-visible:ring-offset-2"></span>
                </label>
            </div>
            <label for="{{ $key }}" class="text-label-md font-label-md">{{ $label }}</label>
            <input type="text" id="{{ $key }}" wire:model="{{ $key }}" spellcheck="false"
                placeholder="{{ $example }}" inputmode="{{ $key === 'pixel' ? 'numeric' : 'text' }}"
                maxlength="{{ $key === 'pixel' ? 20 : 40 }}"
                class="mt-2 block w-full rounded-lg border border-outline-variant p-3 font-mono text-sm focus:border-primary focus:ring-1 focus:ring-primary">
            @error($key)
                <p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p>
            @enderror
            <p class="mt-2 text-sm text-secondary">{{ $hint }}</p>
            <details class="group mt-4 rounded-lg border border-slate-200 bg-slate-50 text-sm">
                <summary class="flex cursor-pointer list-none items-center gap-2 px-4 py-3 font-medium text-primary">
                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">help_outline</span>
                    {{ $key === 'gtm' ? 'Where do I find my container ID?' : 'Where do I find my pixel ID?' }}
                    <span class="material-symbols-outlined ml-auto transition-transform group-open:rotate-180"
                        aria-hidden="true">expand_more</span>
                </summary>
                <ol
                    class="list-decimal space-y-2 px-5 pb-4 pl-10 leading-6 text-secondary marker:font-semibold marker:text-primary">
                    @if ($key === 'gtm')
                        <li>Open <a href="https://tagmanager.google.com/" target="_blank" rel="noopener noreferrer"
                                class="font-medium text-primary underline">Google Tag Manager</a> and select the account
                            and web container for this site.</li>
                        <li>If you don’t have a container, create one for your website and choose <strong>Web</strong>
                            as the target platform.</li>
                        <li>In <strong>Workspace</strong>, copy the container ID beginning with <strong>GTM-</strong>
                            near the top of the page.</li>
                    @else
                        <li>Open <a href="https://business.facebook.com/events_manager2/" target="_blank"
                                rel="noopener noreferrer" class="font-medium text-primary underline">Meta Events
                                Manager</a> and select the business that owns this website.</li>
                        <li>Under <strong>Data sources</strong>, select your website’s pixel or dataset. If you’re
                            setting one up for the first time, choose <strong>Connect data → Web</strong> and follow the
                            Meta Pixel setup steps.</li>
                        <li>Open <strong>Settings</strong> and copy the numeric <strong>Pixel ID</strong> or
                            <strong>Dataset ID</strong> for that web pixel.</li>
                    @endif
                    <li>Paste the ID above, switch on {{ $name }}, then click <strong>Save settings</strong>.
                    </li>
                </ol>
            </details>
        </section>
    @endforeach
    <div class="flex flex-wrap items-center gap-4">
        <button type="submit" wire:loading.attr="disabled"
            class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-primary px-5 py-2.5 text-label-md font-label-md text-white shadow-sm hover:opacity-90 disabled:opacity-60">
            <span wire:loading.remove>Save settings</span>
            <span wire:loading.inline-flex class="items-center gap-2"><span
                    class="size-4 animate-spin rounded-full border-2 border-white border-t-transparent"></span>Saving…</span>
        </button>
    </div>
</form>
