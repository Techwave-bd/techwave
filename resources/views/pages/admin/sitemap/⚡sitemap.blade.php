<?php

use App\Enums\UserRole;
use App\Services\SiteSitemap\SiteSitemap;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin-app')] #[Title('XML Sitemap')] class extends Component
{
    public array $counts = [];
    public string $generated = '';

    public function boot(): void
    {
        abort_unless(auth()->user()?->role === UserRole::ADMIN, 403);
    }

    public function mount(): void
    {
        $this->refreshMap(false);
    }

    public function refreshMap(bool $force = true): void
    {
        $map = app(SiteSitemap::class)->generate($force);
        $this->counts = $map['counts'];
        $this->generated = $map['generated'];
        if ($force) {
            session()->flash('sitemap-status', 'Sitemap regenerated.');
        }
    }

    public function download()
    {
        $xml = app(SiteSitemap::class)->generate()['xml'];

        return response()->streamDownload(fn () => print($xml), 'sitemap.xml', ['Content-Type' => 'application/xml']);
    }
};
?>

<div class="mx-auto w-full space-y-8">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-h1 font-h1 text-on-surface">XML Sitemap</h1>
            <p class="mt-1 text-body-md text-secondary">The sitemap checks for new, updated and removed pages on every request.</p>
        </div>
        <button type="button" wire:click="download" wire:loading.attr="disabled"
            class="inline-flex shrink-0 items-center gap-2 self-start rounded-lg border border-outline-variant bg-white px-3 py-2 text-label-md text-on-surface hover:bg-slate-50 cursor-pointer">
            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">download</span>
            Download XML
        </button>
    </div>

    <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8">
        <div>
            <h2 class="text-h3 font-h2 text-on-surface">Public sitemap</h2>
            <p class="mt-1 text-body-md text-secondary">Search engines can find this URL through <a class="text-primary underline" href="{{ route('robots') }}" target="_blank">robots.txt</a>.</p>
        </div>
        <a class="flex items-center gap-2 break-all text-body-md text-primary hover:underline" href="{{ route('sitemap') }}" target="_blank">
            {{ route('sitemap') }}
            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">open_in_new</span>
        </a>
        <a class="inline-flex items-center gap-2 text-body-md text-primary hover:underline" href="{{ route('client.sitemap') }}" target="_blank">
            View HTML sitemap
            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">open_in_new</span>
        </a>
        <div class="flex flex-wrap items-center gap-4">
            <button type="button" wire:click="refreshMap" wire:loading.attr="disabled" wire:target="refreshMap" aria-live="polite"
                class="inline-flex items-center justify-center gap-2 rounded-lg bg-primary px-5 py-2.5 text-label-md font-label-md text-white shadow-sm transition-opacity hover:opacity-90 cursor-pointer disabled:opacity-50">
                <span wire:loading.remove wire:target="refreshMap" class="inline-flex items-center gap-2">
                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">refresh</span>
                    Regenerate sitemap
                </span>
                <span wire:loading.inline-flex wire:target="refreshMap" class="items-center gap-2">
                    <span class="size-5 animate-spin rounded-full border-2 border-white border-t-transparent" aria-hidden="true"></span>
                    Regenerating…
                </span>
            </button>
            <p class="text-sm text-secondary">Last generated {{ $generated }}</p>
        </div>
        @if (session('sitemap-status'))
            <p role="status" class="text-sm text-green-700">{{ session('sitemap-status') }}</p>
        @endif
    </section>

    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8">
        <h2 class="mb-2 text-h3 font-h2 text-on-surface">{{ number_format(array_sum($counts)) }} public URLs</h2>
        <dl class="divide-y divide-slate-100 text-body-md text-on-surface">
            @foreach ($counts as $section => $count)
                <div class="flex justify-between py-3">
                    <dt>{{ $section }}</dt>
                    <dd class="font-semibold">{{ number_format($count) }}</dd>
                </div>
            @endforeach
        </dl>
    </section>
</div>
