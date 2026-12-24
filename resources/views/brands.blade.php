<x-layouts.store :title="__('store.brands')">
    <section class="py-8 md:py-16">
        <div class="wrap">
            <h1 class="title-1 mb-8">{{ __('store.brands') }}</h1>
            @if ($tiles->isEmpty())
                <p class="text-lg text-muted">{{ __('store.empty_store') }}</p>
            @else
                <x-brand-tiles :tiles="$tiles" />
            @endif
        </div>
    </section>
</x-layouts.store>
