<li id="comment-{{ $comment['id'] }}" class="mf-comment">
    <article>
        <p class="mf-thread-meta">
            @if (! empty($comment['author_deleted_at']))Deleted by author
            @else
                <x-forum-author :author="($comment['is_removed'] ?? false) ? null : ($comment['author'] ?? null)" :link="true" />
                @if (! empty($comment['edited_at']) && empty($comment['is_removed'])) · Edited @endif
            @endif
            {{ $level > 0 ? ' · Reply' : '' }}
        </p>
        <p class="mf-comment-body">{{ ($comment['is_removed'] ?? false) ? '[Comment removed]' : ($comment['body'] ?? '') }}</p>
        <x-vote-controls :item="$comment" :thread="$thread" type="comment" />
        <x-contribution-controls :thread="$thread" :comment="$comment" />
        @unless (($thread['is_locked'] ?? false) || ! empty($thread['author_deleted_at']) || ! empty($comment['author_deleted_at']) || ($comment['is_locked'] ?? false) || ($comment['is_removed'] ?? false) || ($comment['depth'] ?? 0) >= 8)
            <a class="mf-text-link" href="{{ route('threads.show', ['thread' => $thread['id'], 'reply_to' => $comment['id']] + \App\Support\SearchContext::parameters(request())) }}#reply-form">Reply<span class="mf-sr-only"> to {{ data_get($comment, 'author.username') ?: 'this comment' }}</span></a>
        @endunless
        @unless (($comment['is_removed'] ?? false) || ! empty($comment['author_deleted_at']))
            @if ($comment['is_locked'] ?? false)<p class="mf-thread-meta">This comment is closed to replies.</p>@endif
            <x-report-item type="comment" :id="$comment['id']" :thread="$thread['id']" />
        @endunless
    </article>
    @if (! empty($comment['children']) && $level < 8)
        <ol class="mf-comment-list mf-comment-children">
            @foreach ($comment['children'] as $child)
                @include('components.thread-comment', ['comment' => $child, 'thread' => $thread, 'level' => $level + 1])
            @endforeach
        </ol>
    @endif
</li>
