@props(['workspace', 'results'])
@php
    $id = $workspace['id'];
@endphp
<details class="mf-nav-new mf-research-panel" @if (session('navigator_panel') === 'searches') open @endif>
    <summary>Saved searches ({{ count($results['searches']) }})</summary>
    @forelse ($results['searches'] as $search)
        @php
            $external = config('navigator.external.'.$search['scope']);
            $action = route('navigators.searches.manage', [$id, $search['id']]);
        @endphp
        <div class="mf-research-bookmark">
            @if ($external)
                <a class="mf-text-link" rel="noreferrer" href="{{ route($external['route'], ['q' => $search['q']]) }}">{{ $search['label'] }} <x-search-icon name="external" /></a>
            @else
                <form method="POST" action="{{ route('navigators.show', $id) }}">
                    @csrf
                    <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                    <x-navigator-filters :filters="$search" />
                    <button class="mf-text-link" type="submit">{{ $search['label'] }}</button>
                </form>
            @endif
            <p class="mf-muted">{{ $external['label'] ?? config('navigator.scopes.'.$search['scope']) }}@if (isset($search['q'])) · {{ $search['q'] }}@endif</p>
            @if (isset($search['collection']))<p class="mf-muted">Collection: {{ $search['collection'] }}</p>@endif
            @if (!empty($search['domains']))<p class="mf-muted">Sites: {{ implode(', ', $search['domains']) }}</p>@endif
            @if (!empty($search['communities']))<p class="mf-muted">Communities: {{ implode(', ', $search['communities']) }}</p>@endif
            @if (isset($search['review_status']))<p class="mf-muted">Status: {{ config('navigator.statuses.'.$search['review_status']) }}</p>@endif
            <details>
                <summary class="mf-text-link">Manage search</summary>
                <form method="POST" action="{{ $action }}" class="mf-account-form" data-posting-form autocomplete="off">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                    <label for="label-{{ $search['id'] }}">Search name</label>
                    <input id="label-{{ $search['id'] }}" name="label" value="{{ $search['label'] }}" maxlength="80" required>
                    <button class="mf-button mf-secondary" type="submit">Rename search</button>
                </form>
                <form method="POST" action="{{ $action }}" data-posting-form>
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                    <button class="mf-button mf-danger" type="submit">Delete search</button>
                </form>
            </details>
        </div>
    @empty
        <p class="mf-muted">Run a search here or on the web, then choose Save search.</p>
    @endforelse
</details>
<details class="mf-nav-new mf-research-panel" @if (session('navigator_panel') === 'discussions') open @endif>
    <summary>Saved discussions ({{ count($results['discussions']) }})</summary>
    @forelse ($results['discussions'] as $bookmark)
        <div class="mf-research-bookmark">
            @if ($bookmark['post_id'] && $bookmark['title'] !== null)
                <a class="mf-text-link" rel="noreferrer" href="{{ route('threads.show', $bookmark['post_id']) }}">{{ $bookmark['title'] }}</a>
            @else
                <p class="mf-muted">Discussion unavailable</p>
            @endif
            <form method="POST" action="{{ route('navigators.discussions.manage', [$id, $bookmark['id']]) }}" data-posting-form>
                @csrf
                @method('DELETE')
                <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                <button class="mf-text-link" type="submit">Remove bookmark</button>
            </form>
        </div>
    @empty
        <p class="mf-muted">Open a discussion and choose Save discussion.</p>
    @endforelse
</details>
