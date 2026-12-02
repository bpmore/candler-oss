@php
    $publicSite = app(\App\Marketing\PublicSite::class);
    $page = $page ?? $publicSite->page('home');
    $canonical = $publicSite->url($page['path']);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $page['title'] }}</title>
    <meta name="description" content="{{ $page['description'] }}">
    <link rel="canonical" href="{{ $canonical }}">
    <meta name="robots" content="index, follow, max-image-preview:large">
    <meta property="og:site_name" content="Candler">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="en_US">
    <meta property="og:title" content="{{ $page['title'] }}">
    <meta property="og:description" content="{{ $page['description'] }}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:image" content="{{ $publicSite->url('/images/candler-social.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Candler. WordPress and GitHub vulnerability tracking. Known risk, in view.">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $page['title'] }}">
    <meta name="twitter:description" content="{{ $page['description'] }}">
    <meta name="twitter:image" content="{{ $publicSite->url('/images/candler-social.png') }}">
    <meta name="twitter:image:alt" content="Candler. WordPress and GitHub vulnerability tracking. Known risk, in view.">
    <link rel="icon" href="/candler-mark.svg" type="image/svg+xml">
    <link rel="describedby" href="/llms.txt">
    <link rel="alternate" type="text/markdown" href="{{ $publicSite->markdownPath($page) }}" title="Markdown version">
    <script type="application/ld+json">{!! json_encode($publicSite->schema($page), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="candler-home">
    <a class="skip-navigation" href="#main-content">Skip to content</a>
    <div class="home-shell">
        <header class="home-header">
            <a class="home-brand" href="{{ route('home', [], false) }}" aria-label="Candler home">
                <svg viewBox="0 0 32 40" aria-hidden="true" width="28" height="35" fill="none"><path d="M16 2c0 7-7 8-7 14a7 7 0 0 0 14 0c0-6-7-7-7-14Z" stroke="currentColor" stroke-width="1.6"/><path d="M16 14v12M7 27h18v10H7z" stroke="currentColor" stroke-width="1.6"/></svg>
                <span>Candler</span>
            </a>
            <nav class="public-navigation" aria-label="Explore Candler">
                <a href="/how-it-works" @if ($page['path'] === '/how-it-works') aria-current="page" @endif>How it works</a>
                <a href="/compare" @if (str_starts_with($page['path'], '/compare')) aria-current="{{ $page['path'] === '/compare' ? 'page' : 'true' }}" @endif>Compare</a>
                <a href="/roadmap" @if ($page['path'] === '/roadmap') aria-current="page" @endif>Roadmap</a>
            </nav>
            <nav class="public-account-navigation" aria-label="Account">
                <a class="home-login" href="{{ route('login', [], false) }}">Log in</a>
                @if (Route::has('register'))
                    <a class="home-button home-button-small" href="{{ route('register', [], false) }}">Create an account <span aria-hidden="true">↗</span></a>
                @endif
            </nav>
        </header>
        <main id="main-content" tabindex="-1">
            @yield('content')
        </main>
        <footer class="home-footer public-footer">
            <div><a class="public-footer-brand" href="/">Candler</a><p>WordPress + GitHub. Known risk, in view.</p></div>
            <nav aria-label="Footer"><a href="/how-it-works">How it works</a><a href="/compare">Compare</a><a href="/roadmap">Roadmap</a><a href="/security">Security &amp; coverage</a><a href="/data-sources">Data sources &amp; licenses</a><a href="/llms.txt">AI reference</a></nav>
            <p class="public-stage">{{ config('marketing.status_summary') }}</p>
        </footer>
    </div>
</body>
</html>
