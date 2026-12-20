@props(['source'])
@php($action = route('navigators.sources', [$source['navigator_id'], $source['id']]))
@php($linked = \App\Support\SearchResultPresenter::isSourceUrl($source['source_url']) && parse_url($source['source_url'], PHP_URL_USER) === null)
<li class="mf-result-card mf-nav-source" id="saved-{{ $source['id'] }}">
    <article>
        <div class="mf-result-source">
            <x-search-icon name="bookmark" />
            @if ($source['collection'] !== null)<span class="mf-nav-collection">{{ $source['collection'] }}</span>@endif
            <span class="mf-review-status">{{ config('navigator.statuses.'.($source['review_status'] ?? 'unread')) }}</span>
            <span class="mf-muted">Saved {{ substr($source['created_at'], 0, 10) }}</span>
        </div>
        <h2>
            @if ($linked)
                <a href="{{ $source['source_url'] }}" rel="noreferrer">{{ $source['title'] }} <x-search-icon name="external" /></a>
            @else
                {{ $source['title'] }}
            @endif
        </h2>
        <bdi class="mf-result-path" dir="ltr">{{ $source['source_url'] }}</bdi>
        @if ($source['note'] !== null)
            <p class="mf-nav-note">{{ $source['note'] }}</p>
        @endif
        @foreach ($source['annotations'] ?? [] as $entry)
            <x-navigator-annotation :source="$source" :entry="$entry" />
        @endforeach
        <x-navigator-annotation :source="$source" />
        <a class="mf-text-link mf-nav-discuss" href="{{ route('navigators.citations', $source['navigator_id']) }}#citation-{{ $source['id'] }}">Review citation</a>
        @if ($linked)
            {{-- The saved title, collection and note belong only to this workspace. --}}
            <a class="mf-text-link mf-nav-discuss" href="{{ route('discussions', ['url' => $source['source_url']]) }}" rel="noreferrer">View discussions</a>
            <form method="POST" action="{{ !empty($source['watch_id']) ? route('navigators.unwatch', [$source['navigator_id'], $source['watch_id']]) : route('navigators.watch', $source['navigator_id']) }}">
                <x-community-account />
                @method(!empty($source['watch_id']) ? 'DELETE' : 'PUT')
                <input type="hidden" name="source_url" value="{{ $source['source_url'] }}">
                <input type="hidden" name="back" value="saved">
                <button class="mf-text-link mf-watch-link" type="submit">{{ !empty($source['watch_id']) ? 'Stop watching this URL' : 'Watch for new discussions' }}</button>
            </form>
        @endif
        <details class="mf-nav-edit">
            <summary class="mf-text-link">Edit source and note</summary>
            <form method="POST" action="{{ $action }}" class="mf-account-form" data-posting-form autocomplete="off">
                @csrf
                @method('PUT')
                <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                <input type="hidden" name="revision" value="{{ $source['revision'] }}">
                <x-navigator-fields :fields="$source" :prefix="'source-'.$source['id']" />
                <button class="mf-button mf-primary" type="submit">Save changes</button>
            </form>
            <details class="mf-nav-remove">
                <summary class="mf-text-link">Remove from this Navigator</summary>
                <p class="mf-muted">This deletes the saved source, note and annotations here. Copies in your other Navigators stay intact.</p>
                @if (!empty($source['watch_id']))<p class="mf-muted">This URL stays on your watch list until you stop watching.</p>@endif
                <form method="POST" action="{{ $action }}" data-posting-form>
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                    <input type="hidden" name="revision" value="{{ $source['revision'] }}">
                    <button class="mf-button mf-danger" type="submit">Remove source and note</button>
                </form>
            </details>
        </details>
    </article>
</li>
