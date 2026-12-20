@props(['board', 'event' => null])
<details class="mf-event-editor">
    <summary>{{ $event ? 'Edit event' : 'Create event' }}</summary>
    <form method="POST" action="{{ $event ? route('communities.events.change', [$board['slug'], $event['id']]) : route('communities.events.store', $board['slug']) }}" class="mf-account-form mf-board-form" data-posting-form>
        <x-community-account />
        @if ($event)
            @method('PUT')
            <input type="hidden" name="revision" value="{{ $event['revision'] }}">
        @endif
        <label>Event title<input name="title" value="{{ $event['title'] ?? '' }}" required maxlength="160"></label>
        <label>Location or meeting link<input name="location" value="{{ $event['location'] ?? '' }}" required maxlength="240"></label>
        <label>Starts (UTC)<input type="datetime-local" name="starts_at" value="{{ substr($event['starts_at'] ?? '', 0, 16) }}" required></label>
        <label>Ends (UTC)<input type="datetime-local" name="ends_at" value="{{ substr($event['ends_at'] ?? '', 0, 16) }}" required></label>
        <label>Details (optional)<textarea name="details" maxlength="4000" rows="4">{{ $event['details'] ?? '' }}</textarea></label>
        <button type="submit" class="mf-button mf-primary">{{ $event ? 'Update event' : 'Publish event' }}</button>
    </form>
</details>
