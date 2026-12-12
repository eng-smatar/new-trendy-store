@php
    use Illuminate\Support\Str;

    $text = trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(preg_replace('/<[^>]*>/u', ' ', str((string) $body)->sanitizeHtml()), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    $hasContent = $text !== '';
@endphp
<x-layouts.store :title="__('store.page.'.$page)" :meta-description="$hasContent ? Str::limit($text, 160) : null"
                 :robots="$hasContent ? null : 'noindex, follow'">
    <article class="wrap grid gap-6 py-8 md:py-16 lg:grid-cols-[minmax(0,4fr)_minmax(0,8fr)] lg:gap-16">
        <h1 class="title-1">{{ __('store.page.'.$page) }}</h1>
        {{-- The editor saves an empty page as "<p></p>". --}}
        @if ($hasContent)
            <div class="rich max-w-2xl text-lg">{!! str($body)->sanitizeHtml() !!}</div>
        @else
            <p class="text-lg text-muted">{{ __('store.page_soon') }}</p>
        @endif
    </article>
</x-layouts.store>
