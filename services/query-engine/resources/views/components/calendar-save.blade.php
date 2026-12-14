@props(['board', 'workspaces', 'event' => null])
<details>
    <summary>{{ $event ? 'Save event to Navigator' : 'Add community calendar' }}</summary>
    @if ($workspaces)
        <form method="POST" class="mf-account-form mf-board-form" action="{{ route('navigators.calendar.add') }}" data-posting-form>
            <x-community-account />
            <input type="hidden" name="{{ $event ? 'community_event_id' : 'community_id' }}" value="{{ $event['id'] ?? $board['id'] }}">
            <label>Navigator
                <select name="navigator_id" required>
                    <option value="">Choose a Navigator</option>
                    @foreach ($workspaces as $item)
                        <option value="{{ $item['id'] }}" @selected(session('forum.navigator_id') === $item['id'])>{{ $item['name'] }}</option>
                    @endforeach
                </select>
            </label>
            <label class="mf-option"><input type="checkbox" name="alerts" value="1"> {{ $event ? 'Notify me of changes and cancellation' : 'Notify me of new events, changes and cancellations' }}</label>
            <button class="mf-button mf-secondary" type="submit">{{ $event ? 'Save event' : 'Add calendar' }}</button>
        </form>
    @else
        <a class="mf-text-link" href="{{ route('navigators.index') }}">Create a Navigator first →</a>
    @endif
</details>
