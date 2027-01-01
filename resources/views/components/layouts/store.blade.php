@php
    use App\Models\Setting;
    use App\Support\ImageUrl;
    use Illuminate\Support\Facades\Storage;
    use Illuminate\Support\Str;

    $storeName = Setting::get('store_name');
    $upload = fn (?string $path) => $path ? Storage::disk('public')->url($path) : null;
    // Search engines and chat apps need an absolute URL, never a bare path.
    $absolute = fn (?string $url) => ImageUrl::absolute($url);

    $pageTitle = isset($title) ? $title.' | '.$storeName : (Setting::get('seo_title') ?: $storeName.': '.__('store.title_line'));

    // Collapse the admin's multi-line text to one clean sentence of at most 160 characters.
    $plain = fn (?string $text) => trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', (string) $text)));
    $metaDescription = Str::limit($plain($metaDescription ?? (Setting::get('seo_description') ?: Setting::get('footer_text'))), 160);

    $shareImage = $absolute($image ?? $upload(Setting::get('seo_image')) ?? Setting::logoUrl());
    $imageAlt = $imageAlt ?? $pageTitle;
    $canonicalUrl = $canonical ?? url()->current();
    $robots = $robots ?? 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
    $ogType = $type ?? 'website';
    $structuredData = $structuredData ?? [];
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) Setting::get('main_color')) ? Setting::get('main_color') : '#3f2878';
    $favicon = ImageUrl::absolute($upload(Setting::get('icon')) ?? (file_exists(public_path('favicon.ico')) ? asset('favicon.ico') : Setting::logoUrl()));
    $headerScripts = Setting::get('header_scripts');
    $afterBodyScripts = Setting::get('after_body_scripts');
    $footerScripts = Setting::get('footer_scripts');
    // A product page starts the chat with its name and link.
    $whatsappText = $ogType === 'product' ? __('store.whatsapp_product')."\n".($title ?? '')."\n".$canonicalUrl : __('store.whatsapp_hello');
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $pageTitle }}</title>
    <meta name="description" content="{{ $metaDescription }}">
    <meta name="robots" content="{{ $robots }}">
    <link rel="canonical" href="{{ $canonicalUrl }}">
    <link rel="alternate" hreflang="ar" href="{{ $canonicalUrl }}">

    <meta property="og:site_name" content="{{ $storeName }}">
    <meta property="og:locale" content="ar_AR">
    <meta property="og:type" content="{{ $ogType }}">
    <meta property="og:url" content="{{ $canonicalUrl }}">
    <meta property="og:title" content="{{ $pageTitle }}">
    <meta property="og:description" content="{{ $metaDescription }}">
    @if ($shareImage)
        <meta property="og:image" content="{{ $shareImage }}">
        <meta property="og:image:alt" content="{{ $imageAlt }}">
        @if (str_starts_with($shareImage, 'https://'))
            <meta property="og:image:secure_url" content="{{ $shareImage }}">
        @endif
    @endif
    @isset($price)
        <meta property="product:price:amount" content="{{ $price }}">
        <meta property="product:price:currency" content="ILS">
    @endisset
    @isset($availability)
        <meta property="og:availability" content="{{ $availability }}">
        <meta property="product:condition" content="new">
    @endisset

    <meta name="twitter:card" content="{{ $shareImage ? 'summary_large_image' : 'summary' }}">
    <meta name="twitter:title" content="{{ $pageTitle }}">
    <meta name="twitter:description" content="{{ $metaDescription }}">
    @if ($shareImage)
        <meta name="twitter:image" content="{{ $shareImage }}">
        <meta name="twitter:image:alt" content="{{ $imageAlt }}">
    @endif

    <meta name="theme-color" content="#ffffff">
    <link rel="icon" href="{{ $favicon }}">
    @if ($logo = Setting::logoUrl())<link rel="apple-touch-icon" href="{{ $logo }}">@endif
    @foreach ($structuredData as $data)
        <script type="application/ld+json">{!! json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    @endforeach
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if (filled($headerScripts))
        {!! $headerScripts !!}
    @endif
</head>
<body class="flex min-h-screen flex-col bg-white font-sans text-ink antialiased" style="--brand: {{ $color }}">
    @if (filled($afterBodyScripts))
        {!! $afterBodyScripts !!}
    @endif

    <x-store-header />

    <main id="main" class="flex-1">
        {{ $slot }}
    </main>

    <x-store-footer />
    <x-bottom-nav />
    <x-whatsapp-button :text="$whatsappText" />
    <x-toast />
    @if (filled($footerScripts))
        {!! $footerScripts !!}
    @endif
    {{-- Product events for the Meta pixel the admin pasted in the custom code, named by the ids the Facebook feed uses. --}}
    <script>
        window.pixel = function (event, data, once) {
            try {
                if (! window.fbq || (once && localStorage.getItem('pixel:' + once))) return;
                fbq('track', event, data, once ? { eventID: once } : {});
                once && localStorage.setItem('pixel:' + once, 1);
            } catch (e) {}
        };
        window.addEventListener('pixel', (e) => pixel(e.detail.name, e.detail.data));
        @foreach ($pixelEvents ?? [] as $pixelEvent)
            pixel(...@json($pixelEvent));
        @endforeach
    </script>
</body>
</html>
