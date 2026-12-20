@php($presenter = new \App\Support\SearchResultPresenter($filters['q'] ?? ''))
@if (!$library)<a class="mf-text-link" href="{{ $current }}">Show all sources</a>@endif
@if (isset($results['forum']))
    <section class="mf-board-stack mf-nav-found" aria-labelledby="found-posts">
        <h2 id="found-posts">Community posts · {{ number_format($results['forum']['total']) }}</h2>
        @forelse ($results['forum']['data'] as $post)
            <x-discussion-result :post="$post" :presenter="$presenter">
                @if ($library && !empty($post['saved_source']))
                    <x-navigator-reference :match="$post['saved_source']" :filters="$filters">View saved source and notes</x-navigator-reference>
                @endif
            </x-discussion-result>
        @empty
            <p class="mf-muted">No matching posts on this page.</p>
        @endforelse
    </section>
@endif
@if ($web)
    <section class="mf-nav-found" aria-labelledby="found-web">
        <h2 id="found-web">Indexed web @if (empty($web['unavailable'])) · {{ number_format($web['total']) }} @endif</h2>
        @if (!empty($web['unavailable']))
            <p class="mf-form-error" role="alert">The web index is temporarily unavailable. Try searching again shortly.</p>
        @elseif (!$web['data'])
            <p class="mf-muted">No matching web pages on this page.</p>
        @else
            <ul class="mf-results-list">
                @foreach ($web['data'] as $index => $item)
                    @if ($saved = $web['matches'][$index] ?? null)
                        <li><x-navigator-reference :match="$saved" :filters="$filters">Already in your research: {{ $presenter->text($item['title'], 140) ?: $item['_id'] }}</x-navigator-reference></li>
                    @else
                        <x-search-result :url="$item['_id']" :title="$item['title']" :summary="$item['summary_text']" :description="$item['description']" :presenter="$presenter" :onboarding-hint="false" />
                    @endif
                @endforeach
            </ul>
        @endif
    </section>
@endif
