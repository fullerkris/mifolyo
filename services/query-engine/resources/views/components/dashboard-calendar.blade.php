<div class="mf-directory">
    <section class="mf-board-card">
        <h2>My calendar</h2>
        <p class="mf-muted">All times in UTC. An event appears once, even if you also added its community calendar.</p>
        <form method="POST" action="{{ route('navigators.calendar', $id) }}" class="mf-board-actions mf-calendar-filters">
            <x-community-account />
            <label class="mf-sr-only" for="filter-board">Filter by community</label>
            <select id="filter-board" name="community_id">
                <option value="">All communities</option>
                @foreach (collect($data['entries'])->pluck('community')->filter()->unique('id') as $board)
                    <option value="{{ $board['id'] }}" @selected((int) ($filters['community_id'] ?? 0) === $board['id'])>{{ $board['name'] }}</option>
                @endforeach
            </select>
            <label class="mf-sr-only" for="filter-dates">Dates</label>
            <select id="filter-dates" name="past">
                <option value="0">Upcoming</option>
                <option value="1" @selected(!empty($filters['past']))>Past events</option>
            </select>
            <button type="submit" class="mf-button mf-secondary">Apply</button>
        </form>
        @forelse ($data['data'] as $event)
            <article class="mf-calendar-row">
                <x-event-link :event="$event" />
                <p class="mf-muted">{{ $event['location'] }}{{ $event['revision'] > 1 && !$event['cancelled_at'] ? ' · Updated' : '' }}</p>
            </article>
        @empty
            <p>No events to show. Open a community calendar to add a workshop or the full schedule.</p>
        @endforelse
        <x-private-pages :page="$data" :action="route('navigators.calendar', $id)" :filters="$filters" />
    </section>
    <aside class="mf-board-card">
        <h2>My selections</h2>
        <p><a class="mf-text-link" href="{{ route('communities.index') }}">Find community calendars →</a></p>
        @forelse ($data['entries'] as $entry)
            <article class="mf-calendar-row">
                @if ($entry['community'])
                    <p class="mf-muted">{{ $entry['event'] ? 'Saved event' : 'Whole calendar' }} · Alerts {{ $entry['alerts'] ? 'on' : 'off' }}</p>
                    <h3>{{ $entry['event']['title'] ?? $entry['community']['name'] }}</h3>
                    @if (!empty($entry['event']['cancelled_at']))<p class="mf-cancelled">Cancelled</p>@endif
                    <p><a class="mf-text-link" href="{{ route('communities.calendar', $entry['community']['slug']) }}">{{ $entry['community']['name'] }} calendar</a></p>
                @else
                    <h3>Unavailable selection</h3>
                @endif
                <div class="mf-board-actions">
                    @if ($entry['community'] && empty($entry['event']['cancelled_at']))
                        <form method="POST" action="{{ route('navigators.calendar.change', [$id, $entry['id']]) }}">
                            <x-community-account />
                            @method('PUT')
                            <button class="mf-text-link" name="alerts" value="{{ $entry['alerts'] ? '0' : '1' }}">{{ $entry['alerts'] ? 'Turn off alerts' : 'Turn on alerts' }}</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('navigators.calendar.change', [$id, $entry['id']]) }}">
                        <x-community-account />
                        @method('DELETE')
                        <button class="mf-text-link" type="submit">Remove</button>
                    </form>
                </div>
            </article>
        @empty
            <p class="mf-muted">No selections yet.</p>
        @endforelse
    </aside>
</div>
