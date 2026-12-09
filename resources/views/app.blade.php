<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="theme-color" content="#4f46e5">
    <meta name="author" content="Arya Dwi Putra">
    <link rel="author" href="https://aryadwip.com">
    @php
        // Identitas aplikasi dari Pengaturan Umum admin (judul website,
        // logo web, favicon): title tab, favicon, manifest/ikon PWA,
        // apple-touch-icon, dan meta og/twitter semua mengikutinya.
        // Kosong = bawaan Dikasir.
        $identity = app(\App\Support\AppIdentity::class);
        $websiteTitle = $identity->title();
        $isDefaultTitle = $websiteTitle === \App\Support\AppIdentity::DEFAULT_TITLE;
        $ogTitle = $isDefaultTitle
            ? 'Dikasir — Sistem Kasir Open Source untuk UMKM'
            : $websiteTitle;
        $ogImage = $identity->logoUrl() ?: $identity->faviconUrl();
        $ogImage = $ogImage
            ? (str_starts_with($ogImage, 'http') ? $ogImage : url($ogImage))
            : config('app.url') . '/images/og-image.png';
    @endphp
    <meta name="application-name" content="{{ $websiteTitle }}">
    <meta name="apple-mobile-web-app-title" content="{{ $websiteTitle }}">
    <meta property="og:site_name" content="{{ $websiteTitle }}">
    <meta property="og:title" content="{{ $ogTitle }}">
    <meta property="og:description" content="{{ $identity->description() }}">
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:locale" content="{{ request('lang') === 'en' ? 'en_US' : 'id_ID' }}">
    <meta property="og:locale:alternate" content="{{ request('lang') === 'en' ? 'id_ID' : 'en_US' }}">
    <meta property="og:image" content="{{ $ogImage }}">
    @if (! $identity->logoUrl() && ! $identity->faviconUrl())
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
    @endif
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $ogTitle }}">
    <meta name="twitter:description" content="{{ $identity->description() }}">
    <meta name="twitter:image" content="{{ $ogImage }}">
    @php
        $isPublicPage = request()->path() === '/' || request()->routeIs(
            'features.index',
            'documentation.index',
            'roadmap.index',
            'contributing.index',
        );
        $authorId = url('/') . '#author';
    @endphp
    @if ($isPublicPage)
        <script type="application/ld+json">
            {!! json_encode([
                '@' . 'context' => 'https://schema.org',
                '@graph' => [
                    [
                        '@type' => 'WebSite',
                        '@id' => url('/') . '#website',
                        'name' => $websiteTitle,
                        'url' => url('/'),
                        'inLanguage' => request('lang') === 'en' ? 'en' : 'id',
                        'publisher' => ['@id' => $authorId],
                    ],
                    [
                        '@type' => 'Person',
                        '@id' => $authorId,
                        'name' => 'Arya Dwi Putra',
                        'url' => 'https://aryadwip.com',
                        'sameAs' => ['https://github.com/aryadwiputra'],
                    ],
                    [
                        '@type' => 'SoftwareApplication',
                        'name' => $websiteTitle,
                        'applicationCategory' => 'BusinessApplication',
                        'operatingSystem' => 'Web',
                        'url' => url('/'),
                        'author' => ['@id' => $authorId],
                        'creator' => ['@id' => $authorId],
                        'codeRepository' => 'https://github.com/aryadwiputra/point-of-sales',
                        'license' => 'https://www.gnu.org/licenses/agpl-3.0.html',
                        'offers' => [
                            '@type' => 'Offer',
                            'price' => '0',
                            'priceCurrency' => 'IDR',
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) !!}
        </script>
    @endif

    <link rel="manifest" href="{{ $identity->manifestUrl() }}">
    @if ($identity->faviconUrl())
        <link rel="icon" href="{{ $identity->faviconUrl() }}" @if ($identity->faviconType()) type="{{ $identity->faviconType() }}" @endif>
        <link rel="icon" href="{{ $identity->iconUrl(32) }}" sizes="32x32" type="image/png">
        <link rel="icon" href="{{ $identity->iconUrl(16) }}" sizes="16x16" type="image/png">
    @elseif ($identity->hasCustomIcon())
        <link rel="icon" href="{{ $identity->iconUrl(32) }}" sizes="32x32" type="image/png">
        <link rel="icon" href="{{ $identity->iconUrl(16) }}" sizes="16x16" type="image/png">
    @else
        <link rel="icon" href="/favicon.ico" sizes="48x48">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="icon" href="/favicon-32.png" sizes="32x32" type="image/png">
        <link rel="icon" href="/favicon-16.png" sizes="16x16" type="image/png">
    @endif
    <link rel="apple-touch-icon" href="{{ $identity->iconUrl(180) }}">

    <title data-inertia>{{ $websiteTitle }}</title>

    <!-- Fonts - Preconnect for performance -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <!-- Scripts -->
    @routes
    @viteReactRefresh
    @vite('resources/js/app.jsx')
    @inertiaHead
    <style>
        body.dark {
            background-color: rgb(2 6 23);
        }

        body.light {
            background-color: rgb(248 250 252);
        }
    </style>
</head>

<body class="font-sans antialiased bg-slate-50 transition-colors duration-200" onload="setInitialTheme()">

    @inertia
    <script>
        function setInitialTheme() {
            // Pilihan tersimpan menang; belum pernah memilih = ikuti device.
            const stored = localStorage.getItem('darkMode');
            const darkMode = stored === null
                ? window.matchMedia('(prefers-color-scheme: dark)').matches
                : stored === 'true';
            if (darkMode) {
                document.body.classList.add('dark');
                document.body.classList.remove('light');
            } else {
                document.body.classList.add('light');
                document.body.classList.remove('dark');
            }
        }
    </script>
</body>

</html>
