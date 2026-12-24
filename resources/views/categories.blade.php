<x-layouts.store :title="__('store.categories')">
    <section class="bg-soft py-8 md:py-16">
        <div class="wrap">
            <h1 class="title-1 mb-8">{{ __('store.categories') }}</h1>
            @if ($tiles->isEmpty())
                <p class="text-lg text-muted">{{ __('store.empty_store') }}</p>
            @else
                <x-category-tiles :tiles="$tiles" />
            @endif
        </div>
    </section>
</x-layouts.store>
