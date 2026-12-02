<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f7f5f1">
    <title>{{ isset($pageTitle) ? $pageTitle.' — '.$siteName : $siteName.' — '.($profile['role'] ?? 'Software Developer') }}</title>
    @if (filled($pageDescription ?? null))
        <meta name="description" content="{{ $pageDescription }}">
    @endif
    @if (isset($canonical))
        <link rel="canonical" href="{{ $canonical }}">
        <meta property="og:url" content="{{ $canonical }}">
        <meta property="og:title" content="{{ $pageTitle ?? $siteName }}">
        @if (filled($pageDescription ?? null))
            <meta property="og:description" content="{{ $pageDescription }}">
        @endif
    @endif
    @if ($isPreview ?? false)
        <meta name="robots" content="noindex, nofollow">
    @endif
    @vite('resources/css/app.css')
</head>
<body>
    <a class="skip-link" href="#main-content">Skip to content</a>

    <div class="site-shell">
        <header class="site-header">
            <a class="wordmark" href="{{ route('showcase.home') }}">{{ $siteName }}</a>
            <nav class="site-nav" aria-label="Main">
                <a href="{{ route('showcase.home') }}#work">Work</a>
                <a href="{{ route('showcase.home') }}#notes">Notes</a>
                <a href="{{ route('showcase.home') }}#resume">Résumé</a>
            </nav>
        </header>

        <main id="main-content">
            @yield('content')
        </main>
    </div>
</body>
</html>
