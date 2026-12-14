<?php

use App\Services\SiteSitemap\SiteSitemap;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('Sitemap')] class extends Component
{
    public function with(): array
    {
        return ['groups' => array_filter(app(SiteSitemap::class)->groups())];
    }
};
?>

<div class="mx-auto w-full max-w-7xl px-4 pt-4 pb-14 sm:px-6 sm:pt-6 lg:px-8">
    <header class="mb-7 text-center sm:mb-9">
        <h1 class="text-4xl font-extrabold tracking-tight text-white sm:text-5xl">
            Site<span class="bg-linear-to-r from-cyan-300 to-blue-400 bg-clip-text italic text-transparent">map</span>
        </h1>
        <p class="mt-2 text-sm text-blue-100/75 sm:text-base">
            Browse {{ number_format(array_sum(array_map('count', $groups))) }} pages across {{ count($groups) }} sections.
        </p>
    </header>

    <div class="gap-6 sm:columns-2 lg:columns-3">
        @foreach ($groups as $section => $pages)
            <section class="mb-6 break-inside-avoid overflow-hidden rounded-2xl border border-white/10 bg-white/5 shadow-xl shadow-black/10 backdrop-blur-xl transition-colors hover:border-cyan-300/30">
                <h2 class="flex items-center gap-3 border-b border-white/10 bg-linear-to-r from-cyan-400/10 to-transparent px-5 py-4 text-lg font-bold text-white">
                    <span class="material-symbols-outlined text-cyan-300" aria-hidden="true">
                        {{ match ($section) {
                            'Pages' => 'layers',
                            'Tools' => 'construction',
                            'Services' => 'design_services',
                            'Projects' => 'work_outline',
                            'Blogs' => 'article',
                            'Products' => 'inventory_2',
                            default => 'folder',
                        } }}
                    </span>
                    {{ $section }}
                    <span class="ml-auto rounded-full bg-cyan-300/10 px-2.5 py-1 text-xs font-semibold tabular-nums text-cyan-200">{{ count($pages) }}</span>
                </h2>
                <ul class="divide-y divide-white/5 px-3 py-2">
                    @foreach ($pages as $url => $page)
                        <li>
                            <a href="{{ $url }}" class="group flex items-center justify-between gap-3 rounded-lg px-2 py-3 text-sm font-medium text-blue-100 transition-colors hover:bg-white/5 hover:text-cyan-300 focus-visible:outline-2 focus-visible:outline-cyan-300">
                                <span class="min-w-0 wrap-anywhere">{{ $page['title'] }}</span>
                                <span class="material-symbols-outlined shrink-0 text-[18px] text-blue-100/40 transition group-hover:translate-x-1 group-hover:text-cyan-300" aria-hidden="true">chevron_right</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
</div>
