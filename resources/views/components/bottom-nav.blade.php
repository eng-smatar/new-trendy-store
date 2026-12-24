{{-- Phones: the main places one thumb-tap away, like a native app's tab bar. --}}
@php
    $tabs = [
        ['/', __('store.home'), request()->is('/'), '<path d="M4 11 12 4l8 7v9h-5v-6H9v6H4z"/>'],
        ['/categories', __('store.categories'), request()->is('categories', 'categories/*'), '<rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><rect x="13" y="13" width="7" height="7" rx="1.5"/>'],
        ['/search', __('store.new'), request()->is('search'), '<path d="m12 3 2.6 5.6 6 .8-4.4 4.2 1.1 6-5.3-3-5.3 3 1.1-6L3.4 9.4l6-.8z"/>'],
        ['/cart', __('store.cart'), request()->is('cart', 'checkout'), '<path d="M6 8h12l1 12H5L6 8Z"/><path d="M9 8a3 3 0 0 1 6 0"/>'],
        ['/track', __('store.track'), request()->is('track'), '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7z"/><circle cx="7" cy="18" r="1.7"/><circle cx="17" cy="18" r="1.7"/>'],
    ];
@endphp
<nav aria-label="{{ __('store.quick_nav') }}" class="tabbar fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 border-t border-line bg-white md:hidden">
    @foreach ($tabs as [$path, $label, $active, $icon])
        <a href="{{ url($path) }}" @if ($active) aria-current="page" @endif
           class="relative flex min-h-14 flex-col items-center justify-center gap-0.5 text-xs font-medium text-muted aria-[current]:text-brand aria-[current]:before:absolute aria-[current]:before:inset-x-4 aria-[current]:before:top-0 aria-[current]:before:h-0.5 aria-[current]:before:rounded-full aria-[current]:before:bg-brand">
            <span class="relative">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" class="size-6" aria-hidden="true">{!! $icon !!}</svg>
                @if ($path === '/cart')<livewire:cart-badge :tab="true" />@endif
            </span>
            {{ $label }}
        </a>
    @endforeach
</nav>
