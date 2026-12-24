@if ($tab)
    {{-- On the phone tab bar: only the count, over the cart icon. --}}
    <span class="absolute -end-2.5 -top-1.5 grid min-w-5 place-items-center rounded-full bg-brand px-1 text-[11px] font-bold text-white {{ $count ? '' : 'hidden' }}" aria-live="polite"
          x-data="{ bump: false }" x-on:cart-updated.window="bump = true" x-on:animationend="bump = false" x-bind:class="bump && 'bump'">{{ $count }}</span>
@else
    <a href="{{ url('/cart') }}" class="btn-primary px-4">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-5" aria-hidden="true"><path d="M6 8h12l1 12H5L6 8Z"/><path d="M9 8a3 3 0 0 1 6 0"/></svg>
        {{ __('store.cart') }}
        <span class="grid min-w-6 place-items-center rounded-full bg-white px-1.5 text-sm font-bold text-brand" aria-live="polite"
              x-data="{ bump: false }" x-on:cart-updated.window="bump = true" x-on:animationend="bump = false" x-bind:class="bump && 'bump'">{{ $count }}</span>
    </a>
@endif
