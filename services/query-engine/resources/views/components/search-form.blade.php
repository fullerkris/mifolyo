@props(['query' => '', 'hero' => false, 'mode' => 'web', 'filters' => []])
@php
    [$action, $label, $placeholder] = match ($mode) {
        'images' => ['search.images', 'Search images', 'Search indexed images...'],
        'forum' => ['forum.search', 'Search the forum', 'Search posts, replies and #tags...'],
        default => ['search', 'Search the web', 'Search indexed pages...'],
    };
@endphp
<form class="mf-search-form {{ $hero ? 'mf-hero-search' : 'mf-header-search' }}" action="{{ route($hero ? 'home.explore' : $action) }}" method="GET" role="search" data-search-form data-mode="search" @if ($mode === 'forum') data-navigation-message="Searching conversations…" @endif>
    @if ($hero)
        <input type="hidden" name="mode" value="search">
    @endif
    @foreach (Arr::except($filters, ['q', 'page']) as $key => $value)
        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
    @endforeach
    <label for="{{ $hero ? 'home-query' : 'header-query' }}" class="mf-sr-only">{{ $label }}</label>
    <x-search-icon />
    <input id="{{ $hero ? 'home-query' : 'header-query' }}" name="q" type="search" value="{{ $query }}" placeholder="{{ $placeholder }}" maxlength="500" autocomplete="off" enterkeyhint="search" required>
    <button type="submit" class="mf-search-submit" aria-label="Search"><x-search-icon /></button>
</form>
