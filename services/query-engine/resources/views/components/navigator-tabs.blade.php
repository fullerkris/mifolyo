@props(['id', 'tab'])
<nav aria-label="Navigator destinations" class="mf-board-nav mf-dash-tabs">
    @foreach (['dashboard' => 'Dashboard', 'show' => 'Saved & search', 'citations' => 'Citations', 'map' => 'Research map', 'sharing' => 'Sharing', 'calendar' => 'Calendar', 'watches' => 'Watches', 'customize' => 'Customize'] as $key => $label)
        <a href="{{ route('navigators.'.$key, $id) }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
