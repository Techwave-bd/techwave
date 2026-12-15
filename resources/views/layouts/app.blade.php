<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $title ?? config('app.name') }}</title>

    <link rel="icon" href="{{ $favicon }}" type="image/x-icon">
    <link rel="shortcut icon" href="{{ $favicon }}" type="image/x-icon">

    @stack('meta')

    {{-- Preconnects --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>

    {{-- Material Symbols - load only once --}}
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap"
        rel="stylesheet">

    @livewireStyles
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    @stack('styles')

    <!-- Get tracking settings -->
    @php
        $tracking = \App\Models\TrackingSetting::current();

        $gtm = $tracking->gtm_enabled ? $tracking->gtm_id : null;
        $pixel = $tracking->pixel_enabled ? $tracking->pixel_id : null;
        $analytics = $tracking->analytics_enabled ? $tracking->analytics_id : null;
        $clarity = $tracking->clarity_enabled ? $tracking->clarity_id : null;
        $capiUrl =
            $tracking->capi_enabled && $tracking->pixel_id && $tracking->getRawOriginal('capi_token')
                ? \Illuminate\Support\Facades\URL::temporarySignedRoute('tracking.meta', now()->addMinutes(30), [
                    'page' => request()->getPathInfo(),
                ])
                : null;
    @endphp

    <!-- Google Tag Manager -->
    @if ($gtm)
        <script async src="https://www.googletagmanager.com/gtm.js?id={{ $gtm }}"></script>
    @endif

    <!-- Google Analytics -->
    @if ($analytics)
        <script async src="https://www.googletagmanager.com/gtag/js?id={{ $analytics }}"></script>
    @endif
    @if ($gtm || $analytics)
        <script data-measurement-id="{{ $analytics }}">
            window.dataLayer = window.dataLayer || [];

            function gtag() {
                dataLayer.push(arguments);
            }
            gtag('js', new Date());
            if (document.currentScript.dataset.measurementId) {
                gtag('config', document.currentScript.dataset.measurementId);
            }
        </script>
    @endif

    <!-- Microsoft Clarity -->
    @if ($clarity)
        <script type="text/javascript" data-project-id="{{ $clarity }}">
            (function(c, l, a, r, i, t, y) {
                c[a] = c[a] || function() {
                    (c[a].q = c[a].q || []).push(arguments)
                };
                t = l.createElement(r);
                t.async = 1;
                t.src = "https://www.clarity.ms/tag/" + i;
                y = l.getElementsByTagName(r)[0];
                y.parentNode.insertBefore(t, y);
            })(window, document, "clarity", "script", document.currentScript.dataset.projectId);
        </script>
    @endif

    <!-- Meta Pixel code -->
    @if ($pixel)
        <script data-pixel-id="{{ $pixel }}">
            if (!window.fbq) {
                const queue = window.fbq = window._fbq = function() {
                    queue.callMethod ? queue.callMethod.apply(queue, arguments) : queue.queue.push(arguments);
                };
                queue.push = queue;
                queue.loaded = true;
                queue.version = '2.0';
                queue.queue = [];
                const script = document.createElement('script');
                script.async = true;
                script.src = 'https://connect.facebook.net/en_US/fbevents.js';
                document.head.appendChild(script);
            }
            window.fbq('init', document.currentScript.dataset.pixelId);
        </script>
    @endif
</head>

<body>

    @if ($pixel || $capiUrl)
        {{-- The body runs on each Livewire visit. Both Meta transports share one PageView ID. --}}
        <script data-pixel-id="{{ $pixel }}" data-capi-url="{{ $capiUrl }}"
            data-event-id="{{ \Illuminate\Support\Str::uuid() }}">
            (() => {
                const {
                    pixelId,
                    capiUrl,
                    eventId: fallbackId
                } = document.currentScript.dataset;
                const eventId = window.crypto?.randomUUID?.() ?? fallbackId;
                if (capiUrl) fetch(capiUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({
                        event_id: eventId
                    }),
                    keepalive: true,
                    referrerPolicy: 'origin',
                }).catch(() => {});
                if (pixelId) window.fbq('trackSingle', pixelId, 'PageView', {}, {
                    eventID: eventId
                });
            })();
        </script>
    @endif
    @if ($pixel)
        <noscript><img height="1" width="1" style="display:none" alt=""
                src="https://www.facebook.com/tr?id={{ $pixel }}&amp;ev=PageView&amp;noscript=1"></noscript>
    @endif


    {{-- Toast Notifications --}}
    <livewire:shared.font-toast-notification />

    {{-- Confirm / Alert Dialog --}}
    <livewire:common.confirm-alert />

    {{-- Full Website Background Video --}}
    <div class="fixed inset-0 -z-20">
        <video autoplay muted loop playsinline preload="metadata" poster="{{ asset('assets/images/matrix.webp') }}"
            class="w-full h-full object-cover">
            <source src="{{ asset('assets/videos/matrix1c.mp4') }}" type="video/mp4">
        </video>
    </div>

    {{-- Global Overlay --}}
    <div
        class="fixed inset-0 -z-10 bg-[radial-gradient(circle_at_top,rgba(59,130,246,0.30),rgba(15,23,42,0.88)_55%,rgba(2,6,23,0.95)_100%)]">
    </div>

    <div class="fixed inset-0 -z-10 bg-slate-950/30"></div>

    {{-- Navbar --}}
    <div class="sticky -top-4 z-50">
        <div class="max-w-350 mx-auto px-4 sm:px-6 lg:px-8 py-4">
            <livewire:shared.navbar />
        </div>
    </div>

    {{-- Auth success toast --}}
    <div x-data="{ show: false, message: '' }"
        x-on:auth-success.window="
            show = true;
            message = $event.detail.message;
            setTimeout(() => show = false, 3000);
        "
        x-show="show" x-transition
        class="fixed right-5 top-5 z-9999 rounded-2xl bg-emerald-500 px-5 py-3 text-white shadow-xl"
        style="display: none;">
        <span x-text="message"></span>
    </div>

    {{-- Main content --}}
    <main>
        {{ $slot }}
    </main>

    {{-- Footer --}}
    <livewire:shared.footer />

    {{-- Auth Modal --}}
    <livewire:auth.auth-modal wire:key="global-auth-modal" />

    @stack('scripts')

    @livewireScripts

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const params = new URLSearchParams(window.location.search);

            if (params.get('openAuth') === 'login') {
                window.dispatchEvent(new CustomEvent('open-auth', {
                    detail: {
                        mode: 'login'
                    }
                }));
            }
        });
    </script>
</body>

</html>
