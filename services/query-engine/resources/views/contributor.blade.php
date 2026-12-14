<x-search-layout :title="'Contributions by '.$username.' — MiFolyo'">
    @php
        $from = \App\Support\SearchContext::url(request()->getRequestUri());
    @endphp
    <main id="main" class="mf-page mf-discussion-page mf-contributor" tabindex="-1">
        <a class="mf-text-link mf-back-link" href="{{ route('forum.search') }}">← Community conversations</a>
        <header class="mf-discussion-heading" id="mf-return">
            <p class="mf-eyebrow">Contributor</p>
            <h1>{{ '@'.$username }}</h1>
            <p>{{ number_format($page['total']) }} {{ $page['total'] === 1 ? 'contribution' : 'contributions' }} visible to you · Newest first</p>
        </header>
        <section class="mf-thread-list" aria-label="Posts and replies">
            @foreach ($page['data'] as $item)
                @php
                    $reply = $item['kind'] === 'reply';
                    $board = $item['community'];
                    $url = route('threads.show', ['thread' => $item['post_id'], 'from' => $from]).($reply ? '#comment-'.$item['id'] : '');
                @endphp
                <article class="mf-thread">
                    <p class="mf-eyebrow">
                        <a href="{{ route('communities.show', $board['slug']) }}">{{ $board['name'] }}</a>{{ $board['is_private'] ? ' · Private' : '' }}
                        · <time datetime="{{ $item['date'] }}">{{ $item['date'] }}</time>
                    </p>
                    <h2><a href="{{ $url }}">{{ $reply ? 'Reply to ' : '' }}{{ $item['title'] }}</a></h2>
                    @if ($item['excerpt'] !== '')<p class="mf-thread-body">{{ $item['excerpt'] }}</p>@endif
                </article>
            @endforeach
        </section>
        <x-community-pages :page="$page" anchor="#mf-return" />
    </main>
</x-search-layout>
