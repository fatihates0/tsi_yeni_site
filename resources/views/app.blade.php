@php
    $seo = $seo ?? [
        'title' => 'TSI — TürkçeSesİndir.com',
        'description' => 'Filmler, diziler ve belgeseller için yüksek kaliteli Türkçe dublaj ses dosyaları, senkronize ses paketleri, altyazılar ve online ses dönüştürücü platformu.',
        'keywords' => '',
        'robots' => 'index, follow',
        'canonical' => url()->current(),
        'og_type' => 'website',
        'og_image' => url('/assets/images/84c0ec94d6e945da.png'),
        'og_site_name' => 'TürkçeSesİndir',
        'og_locale' => 'tr_TR',
        'twitter_card' => 'summary_large_image',
        'json_ld' => [],
        'privacy_mode' => false,
        'is_indexable' => true,
    ];
@endphp
<!DOCTYPE html>
<html lang="tr" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0e1518">
    <link rel="icon" href="{{ $resolvedFavicon ?? '/favicon.ico' }}">
    <link rel="shortcut icon" href="{{ $resolvedFavicon ?? '/favicon.ico' }}">
    <title>{{ $seo['title'] }}</title>
    @if(!empty($seo['description']))
        <meta name="description" content="{{ $seo['description'] }}">
    @endif
    @if(!empty($seo['keywords']))
        <meta name="keywords" content="{{ $seo['keywords'] }}">
    @endif
    <meta name="robots" content="{{ $seo['robots'] }}">
    @if(!empty($seo['canonical']))
        <link rel="canonical" href="{{ $seo['canonical'] }}">
        <link rel="alternate" hreflang="tr" href="{{ $seo['canonical'] }}">
    @endif
    @if(empty($seo['privacy_mode']))
        <link rel="sitemap" type="application/xml" title="Sitemap" href="{{ url('/sitemap.xml') }}">
    @endif

    {{-- Open Graph --}}
    <meta property="og:type" content="{{ $seo['og_type'] }}">
    <meta property="og:title" content="{{ $seo['title'] }}">
    @if(!empty($seo['description']))
        <meta property="og:description" content="{{ $seo['description'] }}">
    @endif
    @if(!empty($seo['canonical']))
        <meta property="og:url" content="{{ $seo['canonical'] }}">
    @endif
    @if(!empty($seo['og_image']))
        <meta property="og:image" content="{{ $seo['og_image'] }}">
    @endif
    <meta property="og:site_name" content="{{ $seo['og_site_name'] }}">
    <meta property="og:locale" content="{{ $seo['og_locale'] }}">

    {{-- Twitter Card --}}
    <meta name="twitter:card" content="{{ $seo['twitter_card'] }}">
    <meta name="twitter:title" content="{{ $seo['title'] }}">
    @if(!empty($seo['description']))
        <meta name="twitter:description" content="{{ $seo['description'] }}">
    @endif
    @if(!empty($seo['og_image']))
        <meta name="twitter:image" content="{{ $seo['og_image'] }}">
    @endif

    {{-- Structured Data (JSON-LD) --}}
    @if(empty($seo['privacy_mode']) && !empty($seo['json_ld']))
        @foreach($seo['json_ld'] as $schema)
            <script type="application/ld+json" data-seo-jsonld="server">{!! json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
        @endforeach
    @endif

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=poppins:400,500,600,700&display=swap" rel="stylesheet" />
    <script>
        window.__INITIAL_AUTH__ = @json(['user' => auth()->check() ? app(\App\Http\Controllers\Api\AuthController::class)->serializeAuthUser(auth()->user()) : null]);
        window.__SITE_PRIVACY_MODE__ = @json((bool) ($seo['privacy_mode'] ?? false));
        window.__SITE_VISIBILITY_MODE__ = @json($visibilityMode ?? 'public');
        window.__SEO_SETTINGS__ = @json($seoSettings ?? null);
        window.__SITE_LOGO__ = @json($siteLogo ?? null);
        window.__SITE_FAVICON__ = @json($siteFavicon ?? null);
        window.__SITE_BRANDING__ = @json($siteBranding ?? null);
    </script>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.jsx'])
</head>
<body class="bg-[#0e1518] text-[#f9f8ff] antialiased selection:bg-[#f5c518] selection:text-[#0e1518]">
    <div id="root"></div>
</body>
</html>
