@php
    $record = $getRecord();
    // Only a product whose page opens for shoppers gets the link.
    $inStore = \App\Models\Product::visible(soldOutToo: true)->whereKey($record->id)->exists();
@endphp
<div class="flex flex-col items-center gap-1 px-3 py-2">
    @if ($record->cover_image)
        <img src="{{ \App\Support\ImageUrl::absolute($record->cover_image) }}" alt="" loading="lazy" style="width: 2.5rem; height: 2.5rem; object-fit: contain;">
    @endif
    @if ($inStore)
        <a href="{{ url('/products/'.$record->id) }}" target="_blank" rel="noopener" title="{{ __('admin.view_in_store') }}" aria-label="{{ __('admin.view_in_store') }}"
           class="text-gray-500 hover:text-primary-600">
            <x-filament::icon icon="heroicon-o-arrow-top-right-on-square" class="size-5" />
        </a>
    @endif
</div>
