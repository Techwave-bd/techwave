@props(['conversation', 'size' => 'size-9'])

<span {{ $attributes->class([$size, 'relative inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-blue-50 text-blue-700']) }} aria-hidden="true">
    <span class="material-symbols-outlined text-base">person</span>
    @if ($conversation->avatar_url)
        <img src="{{ $conversation->avatar_url }}" alt="" loading="lazy" referrerpolicy="no-referrer"
            x-data x-on:error="$el.remove()" class="absolute inset-0 size-full bg-blue-50 object-cover">
    @endif
</span>
