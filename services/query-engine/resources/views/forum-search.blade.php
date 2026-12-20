@php
    $from = \App\Support\SearchContext::url(request()->getRequestUri());
    $following = isset($filters['following']);
    $followsTag = in_array($tag, $page['following'], true);
    $action = $tag === null ? route('forum.search') : route('tags.show', $tag);
    $title = $tag !== null ? '#'.$tag : ($following ? 'Tags you follow' : ($query !== '' ? 'Results for “'.$query.'”' : 'Community conversations'));
    $searchText = $tag === null ? $query : trim('#'.$tag.' '.$query);
    $presenter = new \App\Support\SearchResultPresenter($query);
@endphp
<x-search-layout :title="$title.' — MiFolyo'" :query="$searchText" search-mode="forum" :search-filters="$filters">
    <main id="main" class="mf-page mf-boards mf-discovery" tabindex="-1">
        <x-search-tabs :query="$searchText" active="forum" />
        <div class="mf-results-heading" id="mf-return">
            <div>
                <p class="mf-eyebrow">Forum search</p>
                <h1>{{ $title }}</h1>
            </div>
            @if ($tag !== null)
                @if ($viewer)
                    <form action="{{ route('tags.follow', ['tag' => $tag] + $filters) }}" method="POST">
                        <x-community-account />
                        @method($followsTag ? 'DELETE' : 'PUT')
                        <button class="mf-button mf-secondary">{{ $followsTag ? 'Unfollow tag' : 'Follow tag' }}</button>
                    </form>
                @else
                    <a class="mf-button mf-secondary" href="{{ route('account.sign-in', ['return_to' => $from]) }}">Sign in to follow</a>
                @endif
            @endif
        </div>
        <nav class="mf-board-nav" aria-label="Forum feeds">
            <a href="{{ route('forum.search') }}" @if (!$following && $tag === null) aria-current="page" @endif>All posts</a>
            @if ($viewer)<a href="{{ route('forum.search', ['following' => 1]) }}" @if ($following) aria-current="page" @endif>Following</a>@endif
            <a href="{{ route('communities.index') }}">Browse communities</a>
        </nav>
        <form method="GET" action="{{ $action }}" class="mf-discovery-filters mf-board-card mf-account-form mf-board-form">
            @if ($following)<input type="hidden" name="following" value="1">@endif
            @if ($query !== '')<input type="hidden" name="q" value="{{ $query }}">@endif
            @foreach (['sphere' => 'spheres', 'community' => 'communities'] as $key => $list)
                <label>{{ ucfirst($key) }}
                    <input name="{{ $key }}" list="{{ $list }}" placeholder="All {{ $list }}" value="{{ $filters[$key] ?? '' }}" maxlength="140" pattern="[a-z0-9_\-]+" title="Use the short name from the {{ $key }} URL">
                </label>
                <datalist id="{{ $list }}">@foreach ($page[$list] as $option)<option value="{{ $option['slug'] }}">{{ $option['name'] }}</option>@endforeach</datalist>
            @endforeach
            <label>Posted
                <select name="period">
                    @foreach (['' => 'Any time', 'day' => 'Past day', 'week' => 'Past week', 'month' => 'Past 30 days', 'year' => 'Past year'] as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['period'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Sort by
                <select name="sort">
                    @foreach (['relevance' => 'Relevance', 'new' => 'Latest', 'hot' => 'Popular', 'top' => 'Top'] as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['sort'] ?? 'relevance') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <button class="mf-button mf-primary" type="submit">Apply filters</button>
        </form>
        <div class="mf-directory">
            <section class="mf-board-stack" aria-labelledby="forum-count" id="posts">
                <div class="mf-board-actions">
                    <h2 id="forum-count">{{ number_format($page['total']) }} {{ $page['total'] === 1 ? 'post' : 'posts' }}</h2>
                    @if ($filters)<a class="mf-text-link" href="{{ $action }}">Clear filters</a>@endif
                </div>
                @forelse ($page['data'] as $post)
                    <x-discussion-result :post="$post" :presenter="$presenter" :from="$from" />
                @empty
                    <div class="mf-empty-state">
                        <h3>{{ $page['total'] ? 'No posts on this page' : 'No matching posts' }}</h3>
                        <p>{{ $following && !$page['following'] ? 'Choose a tag on a post and follow it to see conversations here.' : 'Try another phrase, a #tag or a wider date range.' }}</p>
                        <a class="mf-button mf-secondary" href="{{ route('forum.search') }}">Explore all posts</a>
                    </div>
                @endforelse
                <x-community-pages :page="$page" :filters="$filters" anchor="#posts" />
            </section>
            <aside class="mf-board-stack">
                @if ($page['following'])
                    <section class="mf-board-card">
                        <h2>Tags you follow</h2>
                        <x-post-tags :tags="$page['following']" />
                    </section>
                @endif
                @if ($page['popular_tags'])
                    <section class="mf-board-card">
                        <h2>Tags in these posts</h2>
                        <x-post-tags :tags="$page['popular_tags']" />
                    </section>
                @endif
                <section class="mf-board-card">
                    <h2>Search tips</h2>
                    <p>Search titles, posts and replies. Add a #tag for an exact match, or combine tags with keywords.</p>
                    <p>Use the short name from a community or sphere URL to narrow the results.</p>
                </section>
            </aside>
        </div>
    </main>
</x-search-layout>
