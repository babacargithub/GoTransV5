@props([
    // SEO — every public website page MUST pass a unique title and description.
    'title' => 'Globe One Transport',
    'description' => 'Globe One Transport — Caravanes UGB-DAKAR, DAKAR-UGB.',
    'keywords' => 'caravanes ugb, Globe One Transport, caravane dakar ugb, réservation caravane ugb dakar, lien globe one, e-transport, UGB, réservation caravane, caravanes étudiants ugb',
    'canonical' => null,
    'robots' => 'index, follow',
    'ogType' => 'website',
    'ogImage' => null,
    'locale' => 'fr_SN',
])

@php
    $canonicalUrl = $canonical ?? url()->current();
    $ogImageUrl = $ogImage ?? asset('favicons/favicon-128x128.png');
    $siteName = 'Globe One Transport';

    $organizationJsonLd = json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        'name' => $siteName,
        'url' => url('/'),
        'logo' => asset('favicons/favicon-128x128.png'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
@endphp

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    @if ($keywords)
        <meta name="keywords" content="{{ $keywords }}">
    @endif
    <meta name="robots" content="{{ $robots }}">
    <meta name="format-detection" content="telephone=no">
    <meta name="msapplication-tap-highlight" content="no">
    <link rel="canonical" href="{{ $canonicalUrl }}">

    {{-- Open Graph --}}
    <meta property="og:site_name" content="{{ $siteName }}">
    <meta property="og:type" content="{{ $ogType }}">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonicalUrl }}">
    <meta property="og:image" content="{{ $ogImageUrl }}">
    <meta property="og:locale" content="{{ $locale }}">

    {{-- Twitter --}}
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $title }}">
    <meta name="twitter:description" content="{{ $description }}">
    <meta name="twitter:image" content="{{ $ogImageUrl }}">

    <meta name="theme-color" content="#1DC8FE">

    <x-favicons />

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    {{-- Base Organization structured data, present on every page. --}}
    <script type="application/ld+json">{!! $organizationJsonLd !!}</script>

    {{-- Page-specific structured data (BusTrip, FAQPage, BreadcrumbList, …). --}}
    {{ $structuredData ?? '' }}

    {{-- Escape hatch for any extra per-page head tags. --}}
    {{ $head ?? '' }}
</head>
<body class="bg-brand-white text-brand-navy antialiased min-h-screen flex flex-col">
    <a href="#contenu-principal" class="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-50 focus:rounded-md focus:bg-brand-navy focus:px-4 focus:py-2 focus:text-brand-white">
        Aller au contenu
    </a>

    <header class="bg-brand-cyan text-brand-navy">
        <div class="max-w-5xl mx-auto px-4 py-4 flex flex-wrap items-center justify-between gap-4">
            <a href="{{ route('website.home') }}" class="font-bold text-lg" rel="home">
                {{ $siteName }}
            </a>

            {{-- Pure-CSS mobile menu toggle: the checkbox drives `peer-checked` on the nav below. --}}
            <input type="checkbox" id="menu-principal-toggle" class="peer hidden">
            <label
                for="menu-principal-toggle"
                class="md:hidden cursor-pointer text-brand-white"
                aria-label="Ouvrir le menu de navigation"
            >
                <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                </svg>
            </label>

            <nav
                aria-label="Navigation principale"
                class="hidden w-full flex-col gap-3 text-sm font-medium peer-checked:flex md:flex md:w-auto md:flex-row md:items-center md:gap-6"
            >
                <a href="{{ route('website.home') }}" class="hover:underline">Voyages</a>
                <a href="{{ route('website.yobante') }}" class="hover:underline">Yobanté</a>
                <a href="{{ route('website.aide') }}" class="hover:underline">Aide</a>
            </nav>
        </div>
    </header>

    @isset($currentAmicale)
        {{-- Partnership banner of an amicale's site: [amicale logo] En partenariat avec [Globe One logo], then the amicale's name. --}}
        <section class="border-b-4 border-brand-navy bg-brand-cyan/10 px-4 py-6 text-center text-brand-navy" data-amicale-welcome aria-label="Partenariat">
            <div class="mx-auto flex max-w-3xl items-center justify-center gap-3 sm:gap-6">
                @if ($currentAmicale->logo_url)
                    <img src="{{ $currentAmicale->logo_url }}" alt="Logo {{ $currentAmicale->name }}" class="h-20 w-20 shrink-0 rounded-xl bg-white object-contain p-1 shadow-sm sm:h-28 sm:w-28" data-amicale-logo>
                @endif
                <p class="text-sm font-semibold uppercase tracking-wide sm:text-lg">En partenariat avec</p>
                <img src="{{ asset('favicons/apple-touch-icon.png') }}" alt="Logo Globe One Transport" class="h-20 w-20 shrink-0 rounded-full object-contain shadow-sm sm:h-28 sm:w-28" data-globe-one-logo>
            </div>

            <p class="mt-4 text-2xl font-extrabold sm:text-4xl">{{ $currentAmicale->name }}</p>
            @if ($currentAmicale->welcome_message)
                <p class="mx-auto mt-2 max-w-2xl text-base font-medium sm:text-lg">{{ $currentAmicale->welcome_message }}</p>
            @endif
        </section>
    @endisset

    <main id="contenu-principal" class="flex-1">
        {{ $slot }}
    </main>

    <footer class="bg-brand-cyan text-brand-navy text-sm">
        <div class="max-w-5xl mx-auto px-4 py-8 flex flex-col gap-6 sm:flex-row sm:justify-between">
            <div class="flex flex-col gap-1">
                <p class="font-semibold uppercase tracking-wide">Numéros contacts Globe One Transports</p>
                <a href="tel:+221771273535" class="hover:underline">77 127 35 35</a>
                <a href="tel:+221771163003" class="hover:underline">77 116 30 03</a>
                <a href="tel:+221771271212" class="hover:underline">77 127 12 12</a>
            </div>

            <address class="not-italic flex flex-col gap-1 sm:max-w-xs sm:text-right">
                <p class="font-semibold uppercase tracking-wide">Adresse</p>
                <p>Campus Social UGB en face village B</p>
            </address>
        </div>

        <div class="border-t border-brand-navy/15">
            <div class="max-w-5xl mx-auto px-4 py-4">
                <p>&copy; {{ date('Y') }} TEKKI PUB SARL. Tous droits réservés.</p>
            </div>
        </div>
    </footer>

    @stack('scripts')
</body>
</html>
