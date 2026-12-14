@props(['title' => 'MiFolyo', 'query' => '', 'home' => false, 'searchMode' => 'web', 'searchFilters' => [], 'preview' => false])
@php($readingReturn = \App\Services\ForumApi::returnTo(request()->routeIs('account.show', 'guidelines') ? request()->query('return_to') : request()->getRequestUri()))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }}</title>
    <link rel="icon" href="/mifolyo-mark.svg" type="image/svg+xml">
    @if ($preview)
        @vite('resources/css/search-ui.css')
    @else
    <script>
        (() => {
            let theme;
            try { theme = localStorage.getItem('mifolyo-theme'); } catch (_) {}
            document.documentElement.dataset.theme = ['light', 'dark'].includes(theme)
                ? theme : (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        })();
    </script>
    @vite(['resources/css/search-ui.css', 'resources/js/search-ui.js'])
    @endif
</head>
<body class="mf-app" @if ($preview) inert @elseif (session()->has('forum.user')) data-onboarding-user="{{ session('forum.user.id') }}" data-onboarding-endpoint="{{ route('onboarding.show', [], false) }}" @endif>
    <a href="#main" class="mf-skip-link">Skip to content</a>
    <header class="mf-header {{ $home ? 'mf-home-header' : '' }}">
        <a href="{{ route('home') }}" class="mf-brand" aria-label="MiFolyo home">
            <img src="/mifolyo-mark.svg" width="100" height="32" alt=""><span>MiFolyo</span>
        </a>
        @unless ($home)
            <x-search-form :query="$query" :mode="$searchMode" :filters="$searchFilters" />
        @endunless
        <nav class="mf-header-actions" aria-label="Main navigation">
            @if (session()->has('forum.user'))
                <a class="mf-nav-link" href="{{ route('navigators.index') }}" @if (request()->routeIs('navigators.*')) aria-current="page" @endif><x-search-icon name="bookmark" /> Navigators</a>
                <a class="mf-nav-link mf-inbox-link" href="{{ route('inbox.index') }}" @if (request()->routeIs('inbox.*')) aria-current="page" @endif>
                    Inbox @if ($unread = request()->attributes->get('unread'))<span>{{ $unread > 99 ? '99+' : $unread }}<span class="mf-sr-only"> unread</span></span>@endif
                </a>
                <a class="mf-account-name" aria-label="Your account" href="{{ route('account.show', ['return_to' => $readingReturn]) }}">{{ session('forum.user.username') }}</a>
                <form method="POST" action="{{ route('account.sign-out') }}">@csrf<button class="mf-text-link" type="submit">Sign out</button></form>
            @else
                @php($searchReturn = \App\Support\SearchContext::url(request()->getRequestUri()))
                <a href="{{ route('account.sign-in', ['return_to' => $searchReturn ? $searchReturn.'#mf-return' : $readingReturn]) }}">Sign in</a>
            @endif
            <button type="button" class="mf-icon-button" data-theme-toggle aria-label="Switch color theme" aria-pressed="false" hidden><x-search-icon name="theme" /></button>
        </nav>
    </header>
    <div class="mf-navigation-status" role="status" data-navigation-status hidden>{{ $searchMode === 'images' ? 'Searching indexed images…' : 'Searching indexed pages…' }}</div>
    @if (session('notice'))<div class="mf-notice" role="status">{{ session('notice') }}</div>@endif
    <x-onboarding-welcome />
    {{ $slot }}
    <footer class="mf-footer">
        <span>Made for curious people.</span>
        <a href="{{ route('home') }}#about">About MiFolyo</a>
        <a href="{{ route('topics') }}">Explore discussions</a>
        <a href="{{ route('communities.index') }}">Communities</a>
        <a href="{{ route('libraries.index') }}">Research libraries</a>
        <a href="{{ route('guidelines', ['return_to' => $readingReturn]) }}">Community guidelines</a>
        <span>Search-first. Community-powered.</span>
    </footer>
</body>
</html>
