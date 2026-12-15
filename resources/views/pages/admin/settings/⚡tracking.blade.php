<?php

use App\Enums\UserRole;
use App\Models\TrackingSetting;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin-app')] #[Title('Tracking Integrations')] class extends Component {
    public const PROVIDERS = [
        'Google' => ['gtm', 'analytics'],
        'Meta' => ['pixel', 'capi', 'capiVersion'],
        'Microsoft' => ['clarity'],
    ];

    public string $activeTab = 'Google';
    public string $gtm = '';
    public string $pixel = '';
    public bool $gtmEnabled = false;
    public bool $pixelEnabled = false;
    public string $analytics = '';
    public string $clarity = '';
    public string $capi = '';
    public string $capiVersion = TrackingSetting::DEFAULT_CAPI_VERSION;
    public bool $analyticsEnabled = false;
    public bool $clarityEnabled = false;
    public bool $capiEnabled = false;

    public function boot(): void
    {
        abort_unless(auth()->user()?->role === UserRole::ADMIN, 403);
    }

    public function mount(): void
    {
        $settings = TrackingSetting::current();
        $this->gtm = $settings->gtm_id ?? '';
        $this->pixel = $settings->pixel_id ?? '';
        $this->gtmEnabled = (bool) $settings->gtm_enabled;
        $this->pixelEnabled = (bool) $settings->pixel_enabled;
        $this->analytics = $settings->analytics_id ?? '';
        $this->clarity = $settings->clarity_id ?? '';
        $this->analyticsEnabled = (bool) $settings->analytics_enabled;
        $this->clarityEnabled = (bool) $settings->clarity_enabled;
        $this->capiEnabled = (bool) $settings->capi_enabled;
        $this->capiVersion = $settings->capi_version ?? TrackingSetting::DEFAULT_CAPI_VERSION;
    }

    public function save(): void
    {
        $this->gtm = strtoupper(trim($this->gtm));
        $this->pixel = trim($this->pixel);
        $this->analytics = strtoupper(trim($this->analytics));
        $this->clarity = trim($this->clarity);
        $this->capi = trim($this->capi);
        $this->capiVersion = strtolower(trim($this->capiVersion));
        $settings = TrackingSetting::current();

        $this->withValidator(function ($validator) {
            $validator->after(function ($validator) {
                $errors = $validator->errors();
                if ($errors->hasAny(self::PROVIDERS[$this->activeTab] ?? [])) {
                    return;
                }
                foreach (self::PROVIDERS as $provider => $fields) {
                    if ($errors->hasAny($fields)) {
                        $this->activeTab = $provider;
                        break;
                    }
                }
            });
        });

        $this->validate(
            [
                'gtm' => [$this->gtmEnabled ? 'required' : 'nullable', 'regex:/^GTM-[A-Z0-9]{4,36}$/'],
                'pixel' => [$this->pixelEnabled || $this->capiEnabled ? 'required' : 'nullable', 'regex:/^[0-9]{5,20}$/'],
                'analytics' => [$this->analyticsEnabled ? 'required' : 'nullable', 'regex:/^G-[A-Z0-9]{4,38}$/'],
                'capiVersion' => ['required', 'max:12', 'regex:/^v[1-9][0-9]*\.[0-9]+$/'],
                'clarity' => [$this->clarityEnabled ? 'required' : 'nullable', 'regex:/^[a-zA-Z0-9]{4,40}$/'],
                'capi' => [$this->capiEnabled && !$settings->capi_token ? 'required' : 'nullable', 'regex:/^[A-Za-z0-9._~+\/=-]{20,4096}$/'],
            ],
            [
                'gtm.*' => 'Enter only the container ID, for example GTM-ABC12345.',
                'pixel.*' => 'Enter only the numeric pixel ID, for example 123456789012345.',
                'analytics.*' => 'Enter a GA4 measurement ID beginning with G-.',
                'clarity.*' => 'Enter only the alphanumeric Clarity project ID.',
                'capi.*' => 'Enter a Meta Conversions API access token without spaces.',
                'capiVersion.*' => 'Enter a Graph API version such as v27.0.',
            ],
        );

        $settings->update([
            'analytics_id' => $this->analytics ?: null,
            'clarity_id' => $this->clarity ?: null,
            'analytics_enabled' => $this->analyticsEnabled,
            'clarity_enabled' => $this->clarityEnabled,
            'capi_enabled' => $this->capiEnabled,
            'capi_version' => $this->capiVersion,
            ...$this->capi !== '' ? ['capi_token' => $this->capi] : [],
            'gtm_id' => $this->gtm ?: null,
            'pixel_id' => $this->pixel ?: null,
            'gtm_enabled' => $this->gtmEnabled,
            'pixel_enabled' => $this->pixelEnabled,
        ]);

        $this->reset('capi');
        $this->dispatch('toast', message: 'Tracking settings saved.', type: 'success');
    }
};
?>

<form wire:submit="save" class="mx-auto w-full space-y-6">
    <div>
        <h1 class="text-h1 font-h1 text-on-surface">Tracking Integrations</h1>
        <p class="mt-1 text-body-md text-secondary">Choose which tracking tags load on public pages.</p>
    </div>
    <div class="mt-8 rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
        <div class="flex flex-wrap gap-2" role="group" aria-label="Tracking providers">
            @foreach ($this::PROVIDERS as $provider => $fields)
                <button type="button" x-on:click="$wire.activeTab = '{{ $provider }}'"
                    :aria-pressed="$wire.activeTab === '{{ $provider }}'"
                    :class="$wire.activeTab === '{{ $provider }}' ? 'bg-primary text-white shadow-sm' :
                        'text-slate-600 hover:bg-slate-50 hover:text-primary'"
                    class="inline-flex items-center gap-2 rounded-lg px-4 py-2.5 text-sm font-semibold transition cursor-pointer">
                    @if ($provider === 'Google')
                        <svg class="size-5 shrink-0 rounded-full bg-white p-0.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path fill="#4285F4"
                                d="M23.52 12.27c0-.85-.08-1.67-.22-2.45H12v4.64h6.46a5.52 5.52 0 0 1-2.4 3.62v3.01h3.88c2.27-2.09 3.58-5.17 3.58-8.82Z" />
                            <path fill="#34A853"
                                d="M12 24c3.24 0 5.96-1.08 7.94-2.91l-3.88-3.01c-1.08.72-2.46 1.15-4.06 1.15a7.2 7.2 0 0 1-6.76-4.98H1.23v3.1A12 12 0 0 0 12 24Z" />
                            <path fill="#FBBC05" d="M5.24 14.25a7.25 7.25 0 0 1 0-4.5v-3.1H1.23a12 12 0 0 0 0 10.7Z" />
                            <path fill="#EA4335"
                                d="M12 4.77c1.76 0 3.34.6 4.58 1.8l3.44-3.44A11.52 11.52 0 0 0 12 0 12 12 0 0 0 1.23 6.65l4.01 3.1A7.2 7.2 0 0 1 12 4.77Z" />
                        </svg>
                    @elseif ($provider === 'Meta')
                        <svg class="size-5 shrink-0 rounded-full bg-white" viewBox="155 155 714 714" aria-hidden="true">
                            <path fill="#0467df"
                                d="M634.78 314.6c-46.25 0-82.4 34.83-115.12 79.08-45-57.26-82.58-79.08-127.59-79.08C300.31 314.6 230 434 230 560.42c0 79.09 38.26 129 102.36 129 46.13 0 79.31-21.75 138.29-124.85 0 0 24.59-43.42 41.5-73.32q8.89 14.35 18.73 30.93l27.66 46.53c53.86 90.13 83.88 120.69 138.27 120.69 62.44 0 97.19-50.57 97.19-131.31 0-132.34-71.89-243.49-159.22-243.49Zm-209.11 222c-47.82 75-64.36 91.76-91 91.76-27.4 0-43.68-24.05-43.68-66.95 0-91.76 45.75-185.59 100.29-185.59 29.53 0 54.22 17.06 92 71.18-35.87 55.1-57.61 89.64-57.61 89.64Zm180.47-9.44L573.07 472q-13.42-21.83-25.8-40.19c29.8-46 54.39-68.92 83.63-68.92 60.74 0 109.34 89.43 109.34 199.29 0 41.87-13.72 66.17-42.13 66.17-27.24.05-40.25-17.94-91.97-101.15Z" />
                        </svg>
                    @else
                        <svg class="size-5 shrink-0 rounded-sm bg-white p-0.5" viewBox="0 0 21 21" aria-hidden="true">
                            <path fill="#F25022" d="M0 0h10v10H0z" />
                            <path fill="#7FBA00" d="M11 0h10v10H11z" />
                            <path fill="#00A4EF" d="M0 11h10v10H0z" />
                            <path fill="#FFB900" d="M11 11h10v10H11z" />
                        </svg>
                    @endif
                    {{ $provider }}
                    @if ($errors->hasAny($fields))
                        <span class="material-symbols-outlined text-[18px]" aria-label="Needs attention">error</span>
                    @endif
                </button>
            @endforeach
        </div>
    </div>
    @php
        $integrations = [
            'gtm' => [
                'Google Tag Manager',
                'Container ID',
                'GTM-XXXXXXX',
                'Publish your container in Google Tag Manager to activate its tags.',
            ],
            'analytics' => [
                'Google Analytics 4',
                'Measurement ID',
                'G-XXXXXXXXXX',
                'Leave this off if Tag Manager already loads Google Analytics.',
            ],
            'clarity' => [
                'Microsoft Clarity',
                'Project ID',
                'abc123def4',
                'Enables session recordings and heatmaps. Skip this if Tag Manager already loads Clarity.',
            ],
            'pixel' => [
                'Meta Pixel',
                'Pixel ID',
                '123456789012345',
                'Sends PageView events. Leave this off if your Google Tag Manager container already loads this pixel.',
            ],
            'capi' => [
                'Meta Conversions API',
                'Access token',
                TrackingSetting::current()->capi_token
                    ? 'Token saved — leave blank to keep it'
                    : 'Paste your access token',
                'Sends PageView events with page path, IP address and browser information. Enter the Pixel ID above even if browser tracking is off.',
            ],
        ];
    @endphp
    @foreach ($this::PROVIDERS as $provider => $fields)
        <div wire:key="provider-{{ $provider }}" x-cloak x-show="$wire.activeTab === '{{ $provider }}'"
            role="region" aria-label="{{ $provider }} integrations" class="space-y-6">
            @foreach ($fields as $key)
                @continue(!isset($integrations[$key]))
                @php([$name, $label, $example, $hint] = $integrations[$key])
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
                            @elseif ($key === 'analytics')
                                <svg class="size-7 shrink-0" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                                    xml:space="preserve" viewBox="0 0 2195.9 2430.9">
                                    <path
                                        d="M2195.9 2126.7c.9 166.9-133.7 302.8-300.5 303.7-12.4.1-24.9-.6-37.2-2.1-154.8-22.9-268.2-157.6-264.4-314V316.1c-3.7-156.6 110-291.3 264.9-314 165.7-19.4 315.8 99.2 335.2 264.9 1.4 12.2 2.1 24.4 2 36.7z"
                                        style="fill:#f9ab00" />
                                    <path
                                        d="M301.1 1828.7c166.3 0 301.1 134.8 301.1 301.1s-134.8 301.1-301.1 301.1S0 2296.1 0 2129.8s134.8-301.1 301.1-301.1m792.2-912.5c-167.1 9.2-296.7 149.3-292.8 316.6v808.7c0 219.5 96.6 352.7 238.1 381.1 163.3 33.1 322.4-72.4 355.5-235.7 4.1-20 6.1-40.3 6-60.7v-907.4c.3-166.9-134.7-302.4-301.6-302.7-1.7 0-3.5 0-5.2.1"
                                        style="fill:#e37400" />
                                </svg>
                            @elseif ($key === 'clarity')
                                <svg class="size-7 shrink-0" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                                    viewBox="0 0 32 32">
                                    <path fill="#00BCF2" d="M6 19 14.4 4.4a1.85 1.85 0 0 1 3.2 0L24 15Z" />
                                    <path fill="#0078D4" d="M6 19 24 15l6.1 10.6a1.85 1.85 0 0 1-.6 2.5Z" />
                                    <path fill="#004578" d="M6 19 29.5 28.1q-.45.3-1 .3h-25a1.85 1.85 0 0 1-1.6-2.8Z" />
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
                            <input type="checkbox" role="switch" wire:model="{{ $key }}Enabled"
                                class="peer sr-only" aria-label="Enable {{ $name }}">
                            <span aria-hidden="true"
                                class="relative h-6 w-11 rounded-full bg-slate-200 transition-colors after:absolute after:left-0.5 after:top-0.5 after:h-5 after:w-5 after:rounded-full after:border after:border-gray-300 after:bg-white after:transition-transform after:content-[''] peer-checked:bg-primary peer-checked:after:translate-x-full peer-checked:after:border-white peer-focus-visible:ring-2 peer-focus-visible:ring-primary peer-focus-visible:ring-offset-2"></span>
                        </label>
                    </div>
                    <label for="{{ $key }}" class="text-label-md font-label-md">{{ $label }}</label>
                    <input type="{{ $key === 'capi' ? 'password' : 'text' }}" autocomplete="off"
                        id="{{ $key }}" wire:model="{{ $key }}" spellcheck="false"
                        placeholder="{{ $example }}" inputmode="{{ $key === 'pixel' ? 'numeric' : 'text' }}"
                        maxlength="{{ $key === 'capi' ? 4096 : ($key === 'pixel' ? 20 : 40) }}"
                        class="mt-2 block w-full rounded-lg border border-outline-variant p-3 font-mono text-sm focus:border-primary focus:ring-1 focus:ring-primary">
                    @error($key)
                        <p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                    <p class="mt-2 text-sm text-secondary">{{ $hint }}</p>
                    @if ($key === 'capi')
                        <div class="mt-5">
                            <label for="capiVersion" class="text-label-md font-label-md">Graph API version</label>
                            <input type="text" id="capiVersion" wire:model="capiVersion" maxlength="12"
                                spellcheck="false" placeholder="{{ TrackingSetting::DEFAULT_CAPI_VERSION }}"
                                class="mt-2 block w-full rounded-lg border border-outline-variant p-3 font-mono text-sm focus:border-primary focus:ring-1 focus:ring-primary">
                            @error('capiVersion')
                                <p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p>
                            @enderror
                            <p class="mt-2 text-sm text-secondary">Use a supported version from
                                <a href="https://developers.facebook.com/docs/graph-api/changelog/versions"
                                    target="_blank" rel="noopener noreferrer" class="text-primary underline">Meta’s
                                    version list</a>.
                                This setting applies only to Conversions API events.
                            </p>
                        </div>
                    @endif
                    <details class="group mt-4 rounded-lg border border-slate-200 bg-slate-50 text-sm">
                        <summary
                            class="flex cursor-pointer list-none items-center gap-2 px-4 py-3 font-medium text-primary">
                            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">help_outline</span>
                            Where do I find my {{ $label }}?
                            <span class="material-symbols-outlined ml-auto transition-transform group-open:rotate-180"
                                aria-hidden="true">expand_more</span>
                        </summary>
                        <ol
                            class="list-decimal space-y-2 px-5 pb-4 pl-10 leading-6 text-secondary marker:font-semibold marker:text-primary">
                            @if ($key === 'gtm')
                                <li>Open <a href="https://tagmanager.google.com/" target="_blank"
                                        rel="noopener noreferrer" class="font-medium text-primary underline">Google
                                        Tag Manager</a> and select the account
                                    and web container for this site.</li>
                                <li>If you don’t have a container, create one for your website and choose
                                    <strong>Web</strong>
                                    as the target platform.</li>
                                <li>In <strong>Workspace</strong>, copy the container ID beginning with
                                    <strong>GTM-</strong>
                                    near the top of the page.</li>
                            @elseif ($key === 'analytics')
                                <li>In <a class="text-primary underline" href="https://analytics.google.com/"
                                        target="_blank" rel="noopener noreferrer">Google Analytics</a>, select your
                                    GA4 property and open <strong>Admin → Data streams</strong>.</li>
                                <li>Select or create a web stream for this site and copy the measurement ID beginning
                                    with <strong>G-</strong>.</li>
                            @elseif ($key === 'clarity')
                                <li>Open <a class="text-primary underline" href="https://clarity.microsoft.com/"
                                        target="_blank" rel="noopener noreferrer">Microsoft Clarity</a> and select or
                                    create your website project.</li>
                                <li>Copy the project ID from <strong>Settings → Overview</strong>. You can also find it
                                    after <strong>clarity.ms/tag/</strong> in the installation snippet.</li>
                            @elseif ($key === 'capi')
                                <li>In <a class="text-primary underline"
                                        href="https://business.facebook.com/events_manager2/" target="_blank"
                                        rel="noopener noreferrer">Meta Events Manager</a>, select the dataset matching
                                    the Pixel ID above.</li>
                                <li>Under <strong>Settings → Conversions API</strong>, generate an access token for
                                    direct integration. Keep it private. Leave this field blank on future saves to
                                    retain the encrypted token.</li>
                            @else
                                <li>Open <a href="https://business.facebook.com/events_manager2/" target="_blank"
                                        rel="noopener noreferrer" class="font-medium text-primary underline">Meta
                                        Events
                                        Manager</a> and select the business that owns this website.</li>
                                <li>Under <strong>Data sources</strong>, select your website’s pixel or dataset. If
                                    you’re
                                    setting one up for the first time, choose <strong>Connect data → Web</strong> and
                                    follow the
                                    Meta Pixel setup steps.</li>
                                <li>Open <strong>Settings</strong> and copy the numeric <strong>Pixel ID</strong> or
                                    <strong>Dataset ID</strong> for that web pixel.
                                </li>
                            @endif
                            <li>Paste the {{ $label }} above, switch on {{ $name }}, then click
                                <strong>Save settings</strong>.
                            </li>
                        </ol>
                    </details>
                </section>
            @endforeach
        </div>
    @endforeach
    <div class="flex flex-wrap items-center gap-4">
        <button type="submit" wire:loading.attr="disabled"
            class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-primary px-5 py-2.5 text-label-md font-label-md text-white shadow-sm hover:opacity-90 disabled:opacity-60">
            <span wire:loading.remove>Save all settings</span>
            <span wire:loading.inline-flex class="items-center gap-2"><span
                    class="size-4 animate-spin rounded-full border-2 border-white border-t-transparent"></span>Saving…</span>
        </button>
    </div>
</form>
