@use(App\Models\Setting)
<div>
    @if ($announcement)
        <p class="wrap pt-4 text-sm font-medium">{{ $announcement }}</p>
    @endif

    {{-- Hero: what is sold, one hard fact, and the goods themselves. --}}
    <section class="wrap pt-8 pb-12 md:min-h-[calc(100svh-4.5rem)] md:pt-12 md:pb-16">
        <div class="enter mb-6 flex flex-col gap-4 md:mb-8 md:flex-row md:items-end md:justify-between">
            <div>
                <h1 class="title-1">{{ __('store.hero_title') }}</h1>
                <p class="mt-2 max-w-xl text-lg text-muted">{{ __('store.hero_lead', ['estimate' => Setting::get('delivery_estimate')]) }}</p>
            </div>
            <div class="flex flex-col gap-3 sm:flex-row">
                <a href="{{ url('/search') }}" class="btn-primary">{{ __('store.browse_all') }}</a>
                <a href="{{ url('/track') }}" class="btn-ghost">{{ __('store.track') }}</a>
            </div>
        </div>
        @if ($slides->isNotEmpty())
            <div class="enter-late"><x-hero-slider :products="$slides" /></div>
        @endif
    </section>

    @if ($categories->isNotEmpty())
        <section id="categories" class="scroll-mt-24 bg-soft py-16 md:py-24">
            <div class="wrap">
                <h2 class="title-2 mb-8">{{ __('store.shop_by_category') }}</h2>
                <x-category-tiles :tiles="$categories->take(8)" />
                @if ($categories->count() > 8)
                    <p class="mt-8 text-center"><a href="{{ url('/categories') }}" class="btn-ghost px-8">{{ __('store.all_categories') }}</a></p>
                @endif
            </div>
        </section>
    @endif

    @if ($brands->isNotEmpty())
        <section class="wrap py-16 md:py-24">
            <h2 class="title-2 mb-8">{{ __('store.shop_by_brand') }}</h2>
            <x-brand-tiles :tiles="$brands->take(12)" />
            @if ($brands->count() > 12)
                <p class="mt-8 text-center"><a href="{{ url('/brands') }}" class="btn-ghost px-8">{{ __('store.all_brands') }}</a></p>
            @endif
        </section>
    @endif

    @foreach (['featured' => $featured, 'new_arrivals' => $arrivals] as $heading => $products)
        @if ($products->isNotEmpty())
            <section class="wrap py-16 md:py-24">
                <div class="mb-8 flex items-center justify-between gap-4">
                    <h2 class="title-2">{{ __("store.$heading") }}</h2>
                    <a href="{{ url('/search') }}" class="link">{{ __('store.see_all') }}</a>
                </div>
                <x-product-grid :products="$products" />
            </section>
        @endif
    @endforeach

    @if ($featured->isEmpty() && $arrivals->isEmpty())
        <p class="wrap py-16 text-center text-muted">{{ __('store.empty_store') }}</p>
    @else
        {{-- The one brand band: how an order actually works here. --}}
        <section class="bg-brand py-16 text-white md:py-24">
            <div class="wrap">
                <h2 class="title-2 mb-8">{{ __('store.how_title') }}</h2>
                <ol class="grid gap-8 md:grid-cols-3 md:gap-12">
                    @foreach (__('store.how_steps') as $i => $step)
                        <li class="border-t border-white/30 pt-4">
                            <span class="text-sm" aria-hidden="true">{{ $i + 1 }}</span>
                            <h3 class="title-3 mt-1">{{ $step['title'] }}</h3>
                            <p class="mt-2">{{ $step['text'] }}</p>
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>
    @endif
</div>
