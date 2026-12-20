@props(['post', 'presenter', 'from' => null])
@php
    $board = $post['community'];
    $threadUrl = route('threads.show', ['thread' => $post['id'], 'from' => $from]);
    $source = \App\Support\SourceUrl::http($post['reading_url'] ?? $post['source_url'] ?? null);
    $excerpt = $presenter->excerpt($post['body'] ?? '', '');
@endphp
<article class="mf-thread mf-discovery-post">
    <p class="mf-eyebrow">
        <a href="{{ route('communities.show', $board['slug']) }}">{{ $board['name'] }}</a>{{ $board['is_private'] ? ' · Private' : '' }}
        · {{ $post['content_type'] === 'text' ? 'Original post' : 'Source discussion' }}
    </p>
    <h3><a href="{{ $threadUrl }}"><x-result-text :parts="$presenter->parts($post['title'])" /></a></h3>
    <p class="mf-thread-meta">
        <x-forum-author :author="$post['author'] ?? null" :link="true" />
        · <time datetime="{{ $post['published_at'] }}">{{ substr($post['published_at'], 0, 10) }}</time>{{ !empty($post['edited_at']) ? ' · Edited' : '' }}
        · {{ $post['score'] }} points · {{ $post['comment_count'] }} {{ $post['comment_count'] === 1 ? 'reply' : 'replies' }}{{ !empty($post['is_locked']) ? ' · Locked' : '' }}
    </p>
    @if ($excerpt !== '')<p class="mf-thread-body"><x-result-text :parts="$presenter->parts($excerpt)" /></p>@endif
    @if (!empty($post['matching_comment_id']))<a class="mf-text-link mf-thread-open" href="{{ $threadUrl }}#comment-{{ $post['matching_comment_id'] }}">Read matching reply →</a>@endif
    @if ($source && $post['content_type'] === 'link')
        <a class="mf-source-link mf-thread-open" href="{{ $source }}" target="_blank" rel="noopener noreferrer">{{ parse_url($source, PHP_URL_HOST) }} <x-search-icon name="external" /></a>
        {{ $slot }}
    @endif
    <x-post-tags :tags="$post['tags']" />
</article>
