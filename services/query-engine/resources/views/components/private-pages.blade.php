@props(['page', 'action', 'filters' => []])
@if ($page['last_page'] > 1 || $page['current_page'] > 1)
    <form method="POST" action="{{ $action }}" class="mf-pagination" aria-label="More results">
        <x-community-account />
        @foreach ($filters as $key => $value)
            @if ($key !== 'page')<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
        @endforeach
        @if ($page['current_page'] > 1)<button class="mf-text-link" name="page" value="{{ $page['current_page'] - 1 }}">Previous</button>@endif
        <span>Page {{ $page['current_page'] }} of {{ $page['last_page'] }}</span>
        @if ($page['current_page'] < $page['last_page'])<button class="mf-text-link" name="page" value="{{ $page['current_page'] + 1 }}">Next</button>@endif
    </form>
@endif
