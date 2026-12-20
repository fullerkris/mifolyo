@props(['event', 'board' => null])
@php($start = \Illuminate\Support\Carbon::parse($event['starts_at'])->utc())
<a class="mf-event-link" href="{{ route('communities.calendar', ['slug' => $board['slug'] ?? $event['community']['slug'], 'event' => $event['id']]) }}">
    <time class="mf-date" datetime="{{ $event['starts_at'] }}"><span>{{ $start->format('M') }}</span>{{ $start->format('j') }}</time>
    <span>
        <strong>@if ($event['cancelled_at'])<span class="mf-cancelled">Cancelled · </span>@endif{{ $event['title'] }}</strong>
        @if (!$board)<span>{{ $event['community']['name'] }}</span>@endif
        <span>{{ $start->format('D, H:i') }} UTC</span>
    </span>
</a>
