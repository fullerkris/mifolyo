@switch($widget)
    @case('feature')
        @php
            $fields = ['{{name}}' => $board['name'], '{{members}}' => (string) $board['member_count'],
                '{{description}}' => $board['description'] ?? '', '{{welcome}}' => $board['welcome'] ?? ''];
        @endphp
        <section class="mf-board-card mf-theme-panel" aria-label="Community panel">
            @foreach ($theme['panel'] as $part)
                @if (is_string($part['text'] ?? null))
                    {{ strtr($part['text'], $fields) }}
                @elseif (isset($part['end']))
                    </{{ $part['end'] }}>
                @else
                    <{{ $part['tag'] }} style="{{ collect($part['styles'])->map(fn ($value, $property) => $property.':'.$value)->implode(';') }}">
                @endif
            @endforeach
        </section>
        @break
    @case('about')
        <section class="mf-board-card" id="about">
            <h2>About</h2>
            <p>{{ $board['description'] ?: 'A space for discussion and shared sources.' }}</p>
            @if ($board['rules'])<h3>Community rules</h3><p class="mf-board-copy">{{ $board['rules'] }}</p>@endif
            <a class="mf-text-link" href="{{ route('guidelines', ['return_to' => request()->getRequestUri()]) }}">Community guidelines</a>
            @if ($board['moderators'])
                <h3>Moderators</h3>
                @foreach ($board['moderators'] as $moderator)
                    <p>{{ $moderator['username'] }} · {{ ucfirst($moderator['role']) }}</p>
                @endforeach
            @endif
        </section>
        @break
    @case('resources')
        <section id="resources" class="mf-board-card">
            <h2>Resources</h2>
            @forelse ($board['resources'] ?? [] as $resource)
                @if (\App\Support\SearchResultPresenter::isSourceUrl($resource['url'] ?? null))
                    <p><a class="mf-text-link" href="{{ $resource['url'] }}" rel="noopener noreferrer nofollow" target="_blank">{{ $resource['label'] }} <x-search-icon name="external" /></a></p>
                @endif
            @empty
                <p>No links added yet.</p>
            @endforelse
            @if ($board['libraries'])
                <h3>Member libraries</h3>
                @foreach ($board['libraries'] as $library)
                    <p><a class="mf-text-link" href="{{ route('libraries.show', $library['id']) }}">{{ $library['title'] }}</a></p>
                @endforeach
            @endif
        </section>
        @break
    @case('events')
        <section class="mf-board-card">
            <h2>Upcoming events</h2>
            @forelse ($board['events'] ?? [] as $event)
                <x-event-link :event="$event" :board="$board" />
            @empty
                <p>No events scheduled.</p>
            @endforelse
            <p><a class="mf-text-link" href="{{ route('communities.calendar', $board['slug']) }}">Open calendar →</a></p>
        </section>
        @break
    @case('tags')
        <section class="mf-board-card">
            <h2>Popular tags</h2>
            <x-post-tags :tags="$board['popular_tags']" :community="$board['slug']" />
        </section>
        @break
    @case('spheres')
        <section class="mf-board-card" id="sub-spheres">
            <h2>Sub-spheres</h2>
            @forelse ($board['sub_spheres'] as $sub)
                <p><a class="mf-text-link" href="{{ route('spheres.show', $sub['slug']) }}">{{ $sub['name'] }}</a>{{ $sub['promoted_at'] ? ' · Full sphere' : '' }}</p>
            @empty
                <p>No sub-spheres yet.</p>
            @endforelse
            @if ($board['sub_sphere_posts'])
                <h3>Recent conversations</h3>
                @foreach ($board['sub_sphere_posts'] as $post)
                    <p><a class="mf-text-link" href="{{ route('threads.show', $post['id']) }}">{{ $post['title'] }}</a></p>
                @endforeach
            @endif
        </section>
        @break
    @case('related')
        <section class="mf-board-card">
            <h2>Related communities</h2>
            @foreach ($board['related'] as $other)<p><a class="mf-text-link" href="{{ route('communities.show', $other['slug']) }}">{{ $other['name'] }}</a></p>@endforeach
        </section>
        @break
@endswitch
