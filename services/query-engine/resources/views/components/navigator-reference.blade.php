@props(['match', 'filters'])
@if ($match['page'] === (int) $filters['page'])
    <a class="mf-text-link" href="#saved-{{ $match['id'] }}">{{ $slot }} ↑</a>
@else
    <form method="POST" action="{{ request()->url() }}#saved-{{ $match['id'] }}">
        <x-community-account />
        <x-navigator-filters :filters="$filters" />
        <button class="mf-text-link" name="page" value="{{ $match['page'] }}">{{ $slot }} · Page {{ $match['page'] }}</button>
    </form>
@endif
