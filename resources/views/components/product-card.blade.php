@props(['product'])
{{-- An open tile: the photo in its frame, then name and price. No box around the words. --}}
<a href="{{ url('/products/'.$product->id) }}" class="lift flex h-full flex-col">
    <span class="block aspect-square overflow-hidden rounded-xl border border-line bg-white">
        @if ($product->cover_image)
            <img src="{{ $product->cover_image }}" alt="{{ $product->name }}" loading="lazy" class="size-full object-contain p-2">
        @endif
    </span>
    @if ($product->brand_name)<span class="mt-3 block text-right text-sm text-muted" dir="auto">{{ $product->brand_name }}</span>@endif
    <h3 class="{{ $product->brand_name ? 'mt-0.5' : 'mt-3' }} line-clamp-2 text-right leading-snug" dir="auto">{{ $product->name }}</h3>
    <span class="mt-auto flex items-center justify-between gap-2 pt-2">
        <x-price :amount="$product->selling_price" class="title-3" />
    </span>
</a>
