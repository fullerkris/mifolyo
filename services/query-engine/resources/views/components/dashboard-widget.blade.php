<section @class(['mf-board-card', 'mf-widget', 'mf-feed' => $widget === 'feed']) id="widget-{{ $widget }}">
    <h2>{{ config('navigator.widgets.'.$widget) }}</h2>
    @switch($widget)
        @case('pins')
            @forelse ($data['pins'] as $pin)
                <p><a class="mf-text-link" href="{{ route('communities.show', $pin['slug']) }}">{{ $pin['name'] }}</a></p>
            @empty
                <p class="mf-muted">Pin communities here for quick access.</p>
            @endforelse
            @if ($data['spheres'])
                <h3>Spheres</h3>
                @foreach ($data['spheres'] as $sphere)
                    <p><a class="mf-text-link" href="{{ route('spheres.show', $sphere['slug']) }}">{{ $sphere['name'] }}</a></p>
                @endforeach
            @endif
            <x-post-tags :tags="$settings['tags']" />
            <p><a class="mf-text-link" href="{{ route('navigators.customize', $id) }}#interests">Edit interests →</a></p>
            @break
        @case('library')
            <p><a href="{{ route('navigators.show', $id) }}" class="mf-text-link">Search {{ $workspace['sources_count'] }} saved {{ Str::plural('source', $workspace['sources_count']) }} →</a></p>
            @foreach (array_slice($workspace['collections'] ?? [], 0, 6) as $collection)
                <form method="POST" action="{{ route('navigators.show', $id) }}">
                    <x-community-account />
                    <button class="mf-text-link" name="collection" value="{{ $collection }}">{{ $collection }}</button>
                </form>
            @endforeach
            @if ($data['searches'])
                <h3>Saved searches</h3>
                @foreach ($data['searches'] as $search)
                    @if ($external = config('navigator.external')[$search['scope']] ?? null)
                        <p><a class="mf-text-link" href="{{ route($external['route'], ['q' => $search['q']]) }}" rel="noreferrer">{{ $search['label'] }} <x-search-icon name="external" /></a></p>
                    @else
                        <form method="POST" action="{{ route('navigators.show', $id) }}">
                            <x-community-account />
                            <x-navigator-filters :filters="$search" />
                            <button class="mf-text-link" type="submit">{{ $search['label'] }}</button>
                        </form>
                    @endif
                @endforeach
            @endif
            @break
        @case('feed')
            <form method="POST" action="{{ route('navigators.dashboard', $id) }}#widget-feed" class="mf-board-actions mf-feed-sort" aria-label="Feed order">
                <x-community-account />
                @foreach (config('navigator.feeds') as $value => $label)
                    <button type="submit" name="feed" value="{{ $value }}" aria-pressed="{{ $data['feed']['sort'] === $value ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </form>
            @if ($data['pins'])
                <details class="mf-compose">
                    <summary>Write an original post</summary>
                    <form method="POST" class="mf-account-form mf-board-form" action="{{ route('communities.compose') }}" data-posting-form>
                        <x-community-account />
                        <label>Post to a pinned community
                            <select name="board" required>
                                <option value="">Choose a community</option>
                                @foreach ($data['pins'] as $pin)<option value="{{ $pin['slug'] }}">{{ $pin['name'] }}</option>@endforeach
                            </select>
                        </label>
                        <label>Post title<input name="title" maxlength="300" required></label>
                        <label>Post text<textarea name="body" rows="5" maxlength="50000" required></textarea></label>
                        <x-tag-field id="post-tags" />
                        <button class="mf-button mf-primary" type="submit">Publish post</button>
                    </form>
                </details>
            @else
                <p class="mf-muted"><a class="mf-text-link" href="{{ route('navigators.customize', $id) }}#interests">Pin a community</a> to post from here.</p>
            @endif
            @forelse ($data['feed']['data'] as $post)
                <x-discussion-result :post="$post" :presenter="$presenter" />
            @empty
                <p>No posts to show. Following uses the communities, spheres and tags you choose here.</p>
            @endforelse
            <x-private-pages :page="$data['feed']" :action="route('navigators.dashboard', $id).'#widget-feed'" :filters="['feed' => $data['feed']['sort']]" />
            @break
        @case('sources')
            @forelse ($data['sources'] as $source)
                <article class="mf-dash-source">
                    <p class="mf-muted">{{ $source['collection'] ?? 'Saved' }} · {{ config('navigator.statuses.'.$source['review_status']) }}</p>
                    <h3><a href="{{ route('navigators.show', $id) }}#saved-{{ $source['id'] }}">{{ $source['title'] }}</a></h3>
                    @if ($source['note'])<p class="mf-nav-note">{{ Str::limit($source['note'], 160) }}</p>@endif
                </article>
            @empty
                <p>Save your first source</p>
                <p class="mf-muted">Select Save to Navigator on a web result and choose {{ $workspace['name'] }}.</p>
                <a class="mf-text-link" href="{{ route('home') }}">Search the web →</a>
            @endforelse
            @break
        @case('questions')
            @forelse ($data['questions'] as $question)
                <p>{{ $question }}</p>
            @empty
                <p class="mf-muted">Add a question to a saved page to revisit it here.</p>
            @endforelse
            <form method="POST" action="{{ route('navigators.show', $id) }}">
                <x-community-account />
                <button class="mf-text-link" name="scope" value="questions">Review questions →</button>
            </form>
            @break
        @case('events')
            @forelse ($data['events'] as $event)
                <x-event-link :event="$event" />
            @empty
                <p class="mf-muted">Add an event or calendar from a community.</p>
            @endforelse
            <p><a class="mf-text-link" href="{{ route('navigators.calendar', $id) }}">Open calendar →</a></p>
            @break
        @case('activity')
            <x-activity-list :activity="$data['activity']" />
            <p><a class="mf-text-link" href="{{ route('navigators.watches', $id) }}">Manage watches →</a></p>
            @break
        @case('suggestions')
            @if ($settings['recommendations'] !== 'off')
                @foreach ($data['suggestions'] as $board)
                    <p><a class="mf-text-link" href="{{ route('communities.show', $board['slug']) }}">{{ $board['name'] }}</a></p>
                @endforeach
                <x-post-tags :tags="$data['popular']" />
            @else
                <p class="mf-muted">Recommendations are off.</p>
            @endif
            <p><a class="mf-text-link" href="{{ route('communities.index') }}">Browse communities →</a></p>
            @break
    @endswitch
</section>
