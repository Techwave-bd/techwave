<?php

use App\Models\Service;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;

new class extends Component {
    public function siteSetting(): SiteSetting
    {
        return SiteSetting::current();
    }

    public function logoUrl(): ?string
    {
        $logo = $this->siteSetting()->logo;

        if (blank($logo)) {
            return null;
        }

        if (str_starts_with($logo, 'http://') || str_starts_with($logo, 'https://')) {
            return $logo;
        }

        return \App\Services\UploadStorage::url($logo);
    }

    public function siteName(): string
    {
        return $this->siteSetting()->site_name ?: config('app.name');
    }

    public function phoneLink(): string
    {
        return preg_replace('/[^0-9+]/', '', $this->siteSetting()->phone ?: '');
    }

    public function whatsappLink(): ?string
    {
        if ($this->siteSetting()->whatsapp_url) {
            return $this->siteSetting()->whatsapp_url;
        }

        if ($this->siteSetting()->phone) {
            $phone = preg_replace('/[^0-9]/', '', $this->siteSetting()->phone);

            return 'https://wa.me/' . $phone;
        }

        return null;
    }

    public function services()
    {
        return Service::query()->where('is_active', true)->latest()->limit(4)->get();
    }
};
?>

<!-- Footer -->
<footer class="relative overflow-hidden pt-16 sm:pt-20 pb-8">
    <!-- background glow -->
    <div class="pointer-events-none absolute inset-0">
        <div class="absolute left-10 top-10 h-32 w-32 rounded-full bg-cyan-400/10 blur-3xl"></div>
        <div class="absolute right-10 top-16 h-40 w-40 rounded-full bg-blue-500/10 blur-3xl"></div>
        <div class="absolute bottom-0 left-1/2 h-48 w-48 -translate-x-1/2 rounded-full bg-sky-400/10 blur-3xl"></div>
    </div>

    <div class="relative z-10 mx-auto max-w-350 px-4 sm:px-6 lg:px-8">
        <!-- Top CTA -->
        <div
            class="relative overflow-hidden rounded-[28px] border border-white/15 bg-white/7 px-6 py-8 sm:px-8 sm:py-10 lg:px-12 lg:py-12 backdrop-blur-2xl shadow-[0_20px_60px_rgba(0,0,0,0.25)]">
            <div class="absolute -top-10 -left-10 h-32 w-32 rounded-full bg-cyan-300/10 blur-3xl"></div>
            <div class="absolute -bottom-10 -right-10 h-36 w-36 rounded-full bg-blue-400/10 blur-3xl"></div>

            <div class="relative flex flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
                <div class="max-w-2xl">
                    <div
                        class="inline-flex items-center gap-2 rounded-full border border-white/10 bg-white/5 px-4 py-2 text-xs sm:text-sm text-blue-100/85 backdrop-blur-xl">
                        <span class="h-2 w-2 rounded-full bg-cyan-300 animate-pulse"></span>
                        Let’s Build Something Great
                    </div>

                    <h3 class="mt-4 text-2xl sm:text-3xl lg:text-4xl font-bold tracking-tight text-white">
                        Ready to elevate your business with smarter IT solutions?
                    </h3>

                    <p class="mt-3 max-w-xl text-sm sm:text-base leading-7 text-blue-100/68">
                        From web development and security to hosting, networking, and digital growth,
                        we help ambitious businesses move faster with confidence.
                    </p>
                </div>

                <div class="flex flex-wrap gap-4">
                    <a href="{{ route('client.contact') }}" wire:navigate
                        class="inline-flex items-center justify-center rounded-full bg-linear-to-r from-blue-500 to-sky-400 px-6 py-3.5 font-semibold text-white shadow-lg shadow-blue-500/30 transition hover:-translate-y-0.5">
                        Contact Us
                    </a>

                    <a href="{{ route('client.services') }}" wire:navigate
                        class="inline-flex items-center justify-center rounded-full border border-white/15 bg-white/8 px-6 py-3.5 font-semibold text-white backdrop-blur-xl transition hover:bg-white/12">
                        View Services
                    </a>
                </div>
            </div>
        </div>

        <!-- Main footer -->
        <div x-data="{ companyOpen: false, servicesOpen: false, newsletterOpen: false }"
            x-init="if (window.innerWidth >= 1024) { companyOpen = true; servicesOpen = true; newsletterOpen = true }"
            class="mt-8 rounded-[28px] border border-white/10 bg-white/5 p-6 sm:p-8 lg:p-10 backdrop-blur-2xl">
            <div class="grid grid-cols-1 gap-10 lg:grid-cols-12">
                <!-- Brand -->
                <div class="lg:col-span-5">
                    <div>
                        <a href="{{ route('home') }}" wire:navigate class="flex items-center gap-3">
                            @if ($this->logoUrl())
                            <img src="{{ $this->logoUrl() }}" alt="{{ $this->siteName() }}" class="h-10 rounded-xl">
                            @else
                            <div
                                class="flex h-10 w-10 items-center justify-center rounded-xl bg-linear-to-r from-blue-500 to-sky-400 text-sm font-bold text-white shadow-lg shadow-blue-500/25">
                                {{ strtoupper(substr($this->siteName(), 0, 1)) }}
                            </div>

                            <span class="text-sm font-bold text-white">
                                {{ $this->siteName() }}
                            </span>
                            @endif
                        </a>
                    </div>

                    <p class="mt-5 max-w-md text-sm sm:text-base leading-7 text-blue-100/68">
                        We provide modern, secure, and scalable technology services that help businesses
                        simplify operations, improve performance, and grow with confidence.
                    </p>

                    <!-- contact chips -->
                    <div class="mt-6 flex flex-wrap gap-3">
                        @if ($this->siteSetting()->email)
                        <a href="mailto:{{ $this->siteSetting()->email }}"
                            class="inline-flex items-center gap-2 rounded-full border border-white/10 bg-white/6 px-4 py-2 text-sm text-blue-50/85 backdrop-blur-xl transition hover:bg-white/10">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-cyan-300" fill="none"
                                viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="M21.75 7.5v9a2.25 2.25 0 01-2.25 2.25h-15A2.25 2.25 0 012.25 16.5v-9m19.5 0A2.25 2.25 0 0019.5 5.25h-15A2.25 2.25 0 002.25 7.5m19.5 0-8.69 5.794a1.5 1.5 0 01-1.662 0L2.25 7.5" />
                            </svg>
                            {{ $this->siteSetting()->email }}
                        </a>
                        @endif

                        @if ($this->siteSetting()->phone)
                        <a href="tel:{{ $this->phoneLink() }}"
                            class="inline-flex items-center gap-2 rounded-full border border-white/10 bg-white/6 px-4 py-2 text-sm text-blue-50/85 backdrop-blur-xl transition hover:bg-white/10">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-sky-300" viewBox="0 0 24 24"
                                fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                                stroke-linejoin="round">
                                <path
                                    d="M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233 14 14 0 0 0 6.392 6.384" />
                            </svg>
                            {{ $this->siteSetting()->phone }}
                        </a>
                        @endif
                    </div>

                    <!-- socials -->
                    @if (
                    $this->siteSetting()->facebook_url ||
                    $this->siteSetting()->twitter_url ||
                    $this->siteSetting()->linkedin_url ||
                    $this->siteSetting()->instagram_url ||
                    $this->siteSetting()->youtube_url ||
                    $this->siteSetting()->github_url ||
                    $this->whatsappLink())
                    <div class="mt-3 lg:mt-6 flex items-center gap-3">
                        @if ($this->siteSetting()->facebook_url)
                        <a href="{{ $this->siteSetting()->facebook_url }}" target="_blank"
                            class="flex h-11 w-11 items-center justify-center rounded-2xl border border-white/10 bg-white/6 text-blue-100/80 backdrop-blur-xl transition hover:-translate-y-0.5 hover:bg-white/10 hover:text-white">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                fill="currentColor" class="bi bi-facebook" viewBox="0 0 16 16">
                                <path
                                    d="M16 8.049c0-4.446-3.582-8.05-8-8.05C3.58 0-.002 3.603-.002 8.05c0 4.017 2.926 7.347 6.75 7.951v-5.625h-2.03V8.05H6.75V6.275c0-2.017 1.195-3.131 3.022-3.131.876 0 1.791.157 1.791.157v1.98h-1.009c-.993 0-1.303.621-1.303 1.258v1.51h2.218l-.354 2.326H9.25V16c3.824-.604 6.75-3.934 6.75-7.951" />
                            </svg>
                        </a>
                        @endif

                        @if ($this->siteSetting()->twitter_url)
                        <a href="{{ $this->siteSetting()->twitter_url }}" target="_blank"
                            class="flex h-11 w-11 items-center justify-center rounded-2xl border border-white/10 bg-white/6 text-blue-100/80 backdrop-blur-xl transition hover:-translate-y-0.5 hover:bg-white/10 hover:text-white">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                fill="currentColor" class="bi bi-twitter-x" viewBox="0 0 16 16">
                                <path
                                    d="M12.6.75h2.454l-5.36 6.142L16 15.25h-4.937l-3.867-5.07-4.425 5.07H.316l5.733-6.57L0 .75h5.063l3.495 4.633L12.601.75Zm-.86 13.028h1.36L4.323 2.145H2.865z" />
                            </svg>
                        </a>
                        @endif

                        @if ($this->siteSetting()->linkedin_url)
                        <a href="{{ $this->siteSetting()->linkedin_url }}" target="_blank"
                            class="flex h-11 w-11 items-center justify-center rounded-2xl border border-white/10 bg-white/6 text-blue-100/80 backdrop-blur-xl transition hover:-translate-y-0.5 hover:bg-white/10 hover:text-white">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                fill="currentColor" class="bi bi-linkedin" viewBox="0 0 16 16">
                                <path
                                    d="M0 1.146C0 .513.526 0 1.175 0h13.65C15.474 0 16 .513 16 1.146v13.708c0 .633-.526 1.146-1.175 1.146H1.175C.526 16 0 15.487 0 14.854zm4.943 12.248V6.169H2.542v7.225zm-1.2-8.212c.837 0 1.358-.554 1.358-1.248-.015-.709-.52-1.248-1.342-1.248S2.4 3.226 2.4 3.934c0 .694.521 1.248 1.327 1.248zm4.908 8.212V9.359c0-.216.016-.432.08-.586.173-.431.568-.878 1.232-.878.869 0 1.216.662 1.216 1.634v3.865h2.401V9.25c0-2.22-1.184-3.252-2.764-3.252-1.274 0-1.845.7-2.165 1.193v.025h-.016l.016-.025V6.169h-2.4c.03.678 0 7.225 0 7.225z" />
                            </svg>
                        </a>
                        @endif

                        @if ($this->siteSetting()->instagram_url)
                        <a href="{{ $this->siteSetting()->instagram_url }}" target="_blank"
                            class="flex h-11 w-11 items-center justify-center rounded-2xl border border-white/10 bg-white/6 text-blue-100/80 backdrop-blur-xl transition hover:-translate-y-0.5 hover:bg-white/10 hover:text-white">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                fill="currentColor" class="bi bi-instagram" viewBox="0 0 16 16">
                                <path
                                    d="M8 0C5.829 0 5.556.01 4.703.048 3.85.088 3.269.222 2.76.42a3.9 3.9 0 0 0-1.417.923A3.9 3.9 0 0 0 .42 2.76C.222 3.268.087 3.85.048 4.7.01 5.555 0 5.827 0 8.001c0 2.172.01 2.444.048 3.297.04.852.174 1.433.372 1.942.205.526.478.972.923 1.417.444.445.89.719 1.416.923.51.198 1.09.333 1.942.372C5.555 15.99 5.827 16 8 16s2.444-.01 3.298-.048c.851-.04 1.434-.174 1.943-.372a3.9 3.9 0 0 0 1.416-.923c.445-.445.718-.891.923-1.417.197-.509.332-1.09.372-1.942C15.99 10.445 16 10.173 16 8s-.01-2.445-.048-3.299c-.04-.851-.175-1.433-.372-1.941a3.9 3.9 0 0 0-.923-1.417A3.9 3.9 0 0 0 13.24.42c-.51-.198-1.092-.333-1.943-.372C10.443.01 10.172 0 7.998 0zm-.717 1.442h.718c2.136 0 2.389.007 3.232.046.78.035 1.204.166 1.486.275.373.145.64.319.92.599s.453.546.598.92c.11.281.24.705.275 1.485.039.843.047 1.096.047 3.231s-.008 2.389-.047 3.232c-.035.78-.166 1.203-.275 1.485a2.5 2.5 0 0 1-.599.919c-.28.28-.546.453-.92.598-.28.11-.704.24-1.485.276-.843.038-1.096.047-3.232.047s-2.39-.009-3.233-.047c-.78-.036-1.203-.166-1.485-.276a2.5 2.5 0 0 1-.92-.598 2.5 2.5 0 0 1-.6-.92c-.109-.281-.24-.705-.275-1.485-.038-.843-.046-1.096-.046-3.233s.008-2.388.046-3.231c.036-.78.166-1.204.276-1.486.145-.373.319-.64.599-.92s.546-.453.92-.598c.282-.11.705-.24 1.485-.276.738-.034 1.024-.044 2.515-.045zm4.988 1.328a.96.96 0 1 0 0 1.92.96.96 0 0 0 0-1.92m-4.27 1.122a4.109 4.109 0 1 0 0 8.217 4.109 4.109 0 0 0 0-8.217m0 1.441a2.667 2.667 0 1 1 0 5.334 2.667 2.667 0 0 1 0-5.334" />
                            </svg>
                        </a>
                        @endif

                        @if ($this->siteSetting()->youtube_url)
                        <a href="{{ $this->siteSetting()->youtube_url }}" target="_blank"
                            class="flex h-11 w-11 items-center justify-center rounded-2xl border border-white/10 bg-white/6 text-blue-100/80 backdrop-blur-xl transition hover:-translate-y-0.5 hover:bg-white/10 hover:text-white">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                fill="currentColor" class="bi bi-youtube" viewBox="0 0 16 16">
                                <path
                                    d="M8.051 1.999h.089c.822.003 4.987.033 6.11.335a2.01 2.01 0 0 1 1.415 1.42c.101.38.172.883.22 1.402l.01.104.022.26.008.104c.065.914.073 1.77.074 1.957v.075c-.001.194-.01 1.108-.082 2.06l-.008.105-.009.104c-.05.572-.124 1.14-.235 1.558a2.01 2.01 0 0 1-1.415 1.42c-1.16.312-5.569.334-6.18.335h-.142c-.309 0-1.587-.006-2.927-.052l-.17-.006-.087-.004-.171-.007-.171-.007c-1.11-.049-2.167-.128-2.654-.26a2.01 2.01 0 0 1-1.415-1.419c-.111-.417-.185-.986-.235-1.558L.09 9.82l-.008-.104A31 31 0 0 1 0 7.68v-.123c.002-.215.01-.958.064-1.778l.007-.103.003-.052.008-.104.022-.26.01-.104c.048-.519.119-1.023.22-1.402a2.01 2.01 0 0 1 1.415-1.42c.487-.13 1.544-.21 2.654-.26l.17-.007.172-.006.086-.003.171-.007A100 100 0 0 1 7.858 2zM6.4 5.209v4.818l4.157-2.408z" />
                            </svg>
                        </a>
                        @endif

                        @if ($this->siteSetting()->github_url)
                        <a href="{{ $this->siteSetting()->github_url }}" target="_blank"
                            class="flex h-11 w-11 items-center justify-center rounded-2xl border border-white/10 bg-white/6 text-blue-100/80 backdrop-blur-xl transition hover:-translate-y-0.5 hover:bg-white/10 hover:text-white">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                fill="currentColor" class="bi bi-github" viewBox="0 0 16 16">
                                <path
                                    d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8" />
                            </svg>
                        </a>
                        @endif

                        @if ($this->whatsappLink())
                        <a href="{{ $this->whatsappLink() }}" target="_blank"
                            class="flex h-11 w-11 items-center justify-center rounded-2xl border border-white/10 bg-white/6 text-blue-100/80 backdrop-blur-xl transition hover:-translate-y-0.5 hover:bg-white/10 hover:text-white">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                fill="currentColor" class="bi bi-whatsapp" viewBox="0 0 16 16">
                                <path
                                    d="M13.601 2.326A7.85 7.85 0 0 0 7.994 0C3.627 0 .068 3.558.064 7.926c0 1.399.366 2.76 1.057 3.965L0 16l4.204-1.102a7.9 7.9 0 0 0 3.79.965h.004c4.368 0 7.926-3.558 7.93-7.93A7.9 7.9 0 0 0 13.6 2.326zM7.994 14.521a6.6 6.6 0 0 1-3.356-.92l-.24-.144-2.494.654.666-2.433-.156-.251a6.56 6.56 0 0 1-1.007-3.505c0-3.626 2.957-6.584 6.591-6.584a6.56 6.56 0 0 1 4.66 1.931 6.56 6.56 0 0 1 1.928 4.66c-.004 3.639-2.961 6.592-6.592 6.592m3.615-4.934c-.197-.099-1.17-.578-1.353-.646-.182-.065-.315-.099-.445.099-.133.197-.513.646-.627.775-.114.133-.232.148-.43.05-.197-.1-.836-.308-1.592-.985-.59-.525-.985-1.175-1.103-1.372-.114-.198-.011-.304.088-.403.087-.088.197-.232.296-.346.1-.114.133-.198.198-.33.065-.134.034-.248-.015-.347-.05-.099-.445-1.076-.612-1.47-.16-.389-.323-.335-.445-.34-.114-.007-.247-.007-.38-.007a.73.73 0 0 0-.529.247c-.182.198-.691.677-.691 1.654s.71 1.916.81 2.049c.098.133 1.394 2.132 3.383 2.992.47.205.84.326 1.129.418.475.152.904.129 1.246.08.38-.058 1.171-.48 1.338-.943.164-.464.164-.86.114-.943-.049-.084-.182-.133-.38-.232" />
                            </svg>
                        </a>
                        @endif
                    </div>
                    @endif
                </div>

                <!-- Links -->
                <div class="lg:col-span-2">
                    <button type="button" @click="companyOpen = !companyOpen"
                        class="flex w-full items-center justify-between lg:pointer-events-none">
                        <h5 class="text-sm font-semibold uppercase tracking-[0.2em] text-blue-100/70">Company</h5>
                        <svg class="h-4 w-4 text-blue-100/50 transition-transform duration-200 lg:hidden" :class="{ 'rotate-180': companyOpen }" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>
                    <div x-show="companyOpen" x-collapse>
                        <ul class="mt-5 space-y-3">
                            <li>
                                <a href="{{ route('client.about') }}" wire:navigate
                                    class="text-sm text-blue-50/75 transition hover:text-white">
                                    About Us
                                </a>
                            </li>

                            <li>
                                <a href="{{ route('client.services') }}" wire:navigate
                                    class="text-sm text-blue-50/75 transition hover:text-white">
                                    Services
                                </a>
                            </li>

                            <li>
                                <a href="{{ route('client.projects') }}" wire:navigate
                                    class="text-sm text-blue-50/75 transition hover:text-white">
                                    Projects
                                </a>
                            </li>

                            <li>
                                <a href="{{ route('client.blogs') }}" wire:navigate
                                    class="text-sm text-blue-50/75 transition hover:text-white">
                                    Blogs
                                </a>
                            </li>

                            <li>
                                <a href="{{ route('client.contact') }}" wire:navigate
                                    class="text-sm text-blue-50/75 transition hover:text-white">
                                    Contact
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="lg:col-span-2">
                    <button type="button" @click="servicesOpen = !servicesOpen"
                        class="flex w-full items-center justify-between lg:pointer-events-none">
                        <h5 class="text-sm font-semibold uppercase tracking-[0.2em] text-blue-100/70">Services</h5>
                        <svg class="h-4 w-4 text-blue-100/50 transition-transform duration-200 lg:hidden" :class="{ 'rotate-180': servicesOpen }" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>
                    <div x-show="servicesOpen" x-collapse>
                        <ul class="mt-5 space-y-3">
                            @forelse ($this->services() as $service)
                            <li>
                                <a href="{{ route('client.services.details', $service->slug) }}" wire:navigate
                                    class="text-sm text-blue-50/75 transition hover:text-white">
                                    {{ $service->card_title }}
                                </a>
                            </li>
                            @empty
                            <li>
                                <a href="{{ route('client.services') }}" wire:navigate
                                    class="text-sm text-blue-50/75 transition hover:text-white">
                                    View Services
                                </a>
                            </li>
                            @endforelse
                        </ul>
                    </div>
                </div>

                <div class="lg:col-span-3">
                    <button type="button" @click="newsletterOpen = !newsletterOpen"
                        class="flex w-full items-center justify-between lg:pointer-events-none">
                        <h5 class="text-sm font-semibold uppercase tracking-[0.2em] text-blue-100/70">Newsletter</h5>
                        <svg class="h-4 w-4 text-blue-100/50 transition-transform duration-200 lg:hidden" :class="{ 'rotate-180': newsletterOpen }" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>
                    <div x-show="newsletterOpen" x-collapse>
                        <p class="mt-5 text-sm leading-7 text-blue-100/65">
                            Stay updated with our latest services, technology insights, and business solutions.
                        </p>

                        <form class="mt-5">
                            <div class="flex flex-col gap-3 sm:flex-row">
                                <input type="email" placeholder="Enter your email"
                                    class="w-full rounded-full border border-white/10 bg-white/8 px-5 py-3 text-sm text-white placeholder:text-blue-100/40 outline-none backdrop-blur-xl transition focus:border-cyan-300/30 focus:bg-white/10" />
                                <button type="submit"
                                    class="inline-flex items-center justify-center rounded-full bg-linear-to-r from-blue-500 to-sky-400 px-6 py-3 font-semibold text-white shadow-lg shadow-blue-500/25 transition hover:-translate-y-0.5">
                                    Subscribe
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <!-- bottom bar -->
            <div class="mt-10 border-t border-white/10 pt-6">
                <div
                    class="flex flex-col gap-4 text-center sm:flex-row sm:items-center sm:justify-between sm:text-left">
                    <p class="text-sm text-blue-100/55">
                        © {{ now()->year }} {{ $this->siteName() }}. All rights reserved.
                    </p>

                    <div class="flex flex-wrap items-center justify-center gap-4 sm:justify-end">
                        <a href="{{ route('client.sitemap') }}" wire:navigate
                            class="text-sm text-blue-100/55 transition hover:text-white">
                            Sitemap
                        </a>

                        <a href="{{ route('client.privacy-policy') }}"
                            class="text-sm text-blue-100/55 transition hover:text-white">
                            Privacy Policy
                        </a>

                        <a href="{{ route('client.terms-conditions') }}"
                            class="text-sm text-blue-100/55 transition hover:text-white">
                            Terms & Conditions
                        </a>

                        <a href="{{ route('client.contact') }}" wire:navigate
                            class="text-sm text-blue-100/55 transition hover:text-white">
                            Support
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</footer>
