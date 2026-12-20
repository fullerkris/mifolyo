<x-search-layout :title="$board['name'].' calendar — MiFolyo'">
    <main class="mf-page mf-boards mf-agenda" id="main" tabindex="-1">
        <a href="{{ route('communities.show', $board['slug']) }}" class="mf-text-link">← {{ $board['name'] }}</a>
        <header class="mf-board-hero">
            <p class="mf-eyebrow">{{ $board['is_private'] ? 'Private' : 'Public' }} community calendar</p>
            <h1>{{ $board['name'] }}</h1>
            <p>All times are in UTC. Saved events reflect the latest schedule.</p>
            @if (session()->has('forum.user'))
                <x-calendar-save :board="$board" :workspaces="$workspaces" />
            @else
                <a class="mf-text-link" href="{{ route('account.sign-in', ['return_to' => route('communities.calendar', ['slug' => $board['slug'], 'event' => $filters['event'] ?? null], false)]) }}">Sign in to save events</a>
            @endif
        </header>
        <nav class="mf-board-nav" aria-label="Calendar dates">
            <a href="{{ route('communities.calendar', $board['slug']) }}" @if (empty($filters['past']) && empty($filters['event'])) aria-current="page" @endif>Upcoming</a>
            <a href="{{ route('communities.calendar', ['slug' => $board['slug'], 'past' => 1]) }}" @if (!empty($filters['past'])) aria-current="page" @endif>Past events</a>
        </nav>
        <div class="mf-board-stack">
            @if ($data['can_manage'])
                <section class="mf-board-card"><x-event-editor :board="$board" /></section>
            @endif
            @forelse ($data['data'] as $event)
                @php
                    $start = \Illuminate\Support\Carbon::parse($event['starts_at'])->utc();
                    $end = \Illuminate\Support\Carbon::parse($event['ends_at'])->utc();
                    $open = !$event['cancelled_at'] && $end->isFuture();
                @endphp
                <article class="mf-board-card mf-event" id="event-{{ $event['id'] }}">
                    <p class="mf-eyebrow">
                        @if ($event['cancelled_at'])<span class="mf-cancelled">Cancelled · </span>@elseif ($event['revision'] > 1)Updated · @endif
                        {{ $start->format('l, M j, Y') }}
                    </p>
                    <h2><a href="{{ route('communities.calendar', ['slug' => $board['slug'], 'event' => $event['id']]) }}">{{ $event['title'] }}</a></h2>
                    <p><time datetime="{{ $event['starts_at'] }}">{{ $start->format('H:i') }}</time> – <time datetime="{{ $event['ends_at'] }}">{{ $end->format($start->isSameDay($end) ? 'H:i' : 'M j, Y H:i') }}</time> UTC</p>
                    <p>
                        @if ($url = \App\Support\SourceUrl::http($event['location']))
                            <a class="mf-text-link" href="{{ $url }}" rel="noreferrer nofollow">{{ $event['location'] }} <x-search-icon name="external" /></a>
                        @else
                            {{ $event['location'] }}
                        @endif
                    </p>
                    @if ($event['details'])<p class="mf-board-copy">{{ $event['details'] }}</p>@endif
                    @if ($open && session()->has('forum.user'))
                        <x-calendar-save :board="$board" :workspaces="$workspaces" :event="$event" />
                        @if ($data['can_manage'])
                            @if ($start->isFuture())<x-event-editor :board="$board" :event="$event" />@endif
                            <details>
                                <summary>Cancel event</summary>
                                <p>Saved calendars will show this event as cancelled. This cannot be undone.</p>
                                <form method="POST" action="{{ route('communities.events.change', [$board['slug'], $event['id']]) }}" data-posting-form>
                                    <x-community-account />
                                    @method('DELETE')
                                    <input type="hidden" name="revision" value="{{ $event['revision'] }}">
                                    <button type="submit" class="mf-button mf-danger">Confirm cancellation</button>
                                </form>
                            </details>
                        @endif
                    @endif
                </article>
            @empty
                <p class="mf-board-card">No {{ !empty($filters['past']) ? 'past' : 'upcoming' }} events.</p>
            @endforelse
            <x-community-pages :page="$data" :filters="['past' => $filters['past'] ?? 0]" />
        </div>
    </main>
</x-search-layout>
