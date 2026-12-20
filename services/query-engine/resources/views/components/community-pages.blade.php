@props(['page', 'filters' => [], 'anchor' => ''])
@if ($page['last_page'] > 1 || $page['current_page'] > 1)
    <nav class="mf-pagination" aria-label="Pages">
        @if ($page['current_page'] > 1)
            <a class="mf-pagination-direction" href="?{{ http_build_query($filters + ['page' => min($page['last_page'], $page['current_page'] - 1)]) }}{{ $anchor }}">← Previous</a>
        @endif
        <span>Page {{ $page['current_page'] }} of {{ $page['last_page'] }}</span>
        @if ($page['current_page'] < $page['last_page'])
            <a class="mf-pagination-direction" href="?{{ http_build_query($filters + ['page' => $page['current_page'] + 1]) }}{{ $anchor }}">Next →</a>
        @endif
    </nav>
@endif
