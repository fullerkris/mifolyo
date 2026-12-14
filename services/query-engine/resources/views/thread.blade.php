<x-search-layout :title="$post['title'].' — MiFolyo'">
    @php($searchContext = \App\Support\SearchContext::parameters(request()))
    <main id="main" class="mf-page mf-discussion-page" tabindex="-1">
        @if ($sourceUrl || $searchContext)
            <nav class="mf-reading-nav" aria-label="Return navigation">
                <x-search-return />
                @if ($sourceUrl)
                    <a href="{{ route('discussions', ['url' => $sourceUrl] + $searchContext) }}" class="mf-text-link mf-back-link">← All discussions for this source</a>
                @endif
            </nav>
        @endif
        <article class="mf-thread mf-thread-detail">
            <p class="mf-eyebrow">
                @if (($slug = data_get($post, 'community.slug')) !== null && $slug !== '')
                    <a href="{{ route('communities.show', $slug) }}">{{ data_get($post, 'community.name', 'Community discussion') }}</a>
                @else
                    {{ data_get($post, 'community.name', 'Community discussion') }}
                @endif
            </p>
            <h1>{{ $post['title'] }}</h1>
            <p class="mf-thread-meta">
                @if (! empty($post['author_deleted_at']))
                    Deleted by author
                @else
                    <x-forum-author :author="$post['author'] ?? null" :link="true" />
                    @if (! empty($post['edited_at'])) · Edited @endif
                    @if (($post['content_type'] ?? '') === 'text') · Original post @endif
                @endif
                · {{ $post['comment_count'] ?? 0 }} {{ ($post['comment_count'] ?? 0) == 1 ? 'reply' : 'replies' }}
            </p>
            @if ($sourceUrl)<p class="mf-thread-body"><a class="mf-source-link" href="{{ $sourceUrl }}" target="_blank" rel="noopener noreferrer">{{ $sourceUrl }} <x-search-icon name="external" /></a></p>@endif
            <p class="mf-thread-body">{{ $post['body'] ?? '' }}</p>
            <x-post-tags :tags="$post['tags'] ?? []" />
            <x-vote-controls :item="$post" :thread="$post" />
            <x-contribution-controls :thread="$post" />
            @if (session()->has('forum.user') && empty($post['author_deleted_at']))
                <form method="POST" action="{{ route('navigators.prepare-bookmark') }}">
                    @csrf
                    <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                    <input type="hidden" name="post_id" value="{{ $post['id'] }}">
                    <button class="mf-button mf-secondary" type="submit"><x-search-icon name="bookmark" /> Save discussion</button>
                </form>
            @endif
            @if (empty($post['author_deleted_at']))<x-report-item type="post" :id="$post['id']" :thread="$post['id']" />@endif
        </article>
        <section class="mf-comments" aria-labelledby="comments-heading">
            <h2 id="comments-heading">Comments &amp; replies</h2>
            @if ($missingComment)
                <p id="comment-{{ $missingComment }}" class="mf-form-error" role="alert">{{ session('contribution.error') }} The reply is not visible here.</p>
            @endif
            @if ($commentsUnavailable)
                <p class="mf-form-error" role="alert">Replies are temporarily unavailable. <a href="{{ route('threads.show', ['thread' => $post['id']] + $searchContext) }}">Try again</a></p>
            @elseif (count($comments) === 0)
                <p class="mf-thread-status">No replies yet. {{ (($post['is_locked'] ?? false) || ! empty($post['author_deleted_at'])) ? 'This conversation is closed to new replies.' : ($sourceUrl ? 'Add the first perspective: point to useful evidence, ask about a claim, or explain a limitation of the source.' : 'Ask a question or share a relevant experience.') }}</p>
            @else
                <ol class="mf-comment-list">
                    @foreach ($comments as $comment)
                        @include('components.thread-comment', ['comment' => $comment, 'thread' => $post, 'level' => 0])
                    @endforeach
                </ol>
            @endif
        </section>
        <section id="reply-form" class="mf-compose" tabindex="-1" aria-labelledby="reply-heading">
            <h2 id="reply-heading">{{ $reply ? 'Reply to '.(data_get($reply, 'author.username') ?: 'this comment') : 'Add your perspective' }}</h2>
            <p class="mf-thread-guidelines">{{ $sourceUrl ? 'Help the next reader understand the source.' : 'Be specific and critique ideas, not people.' }} <a class="mf-text-link" href="{{ route('guidelines', ['return_to' => \App\Services\ForumApi::returnTo(request()->getRequestUri())]) }}">Community guidelines</a></p>
            @error('body')<p class="mf-form-error" role="alert">{{ $message }}</p>@enderror
            @error('parent_comment_id')<p class="mf-form-error" role="alert">{{ $message }}</p>@enderror
            @if (($post['is_locked'] ?? false) || ! empty($post['author_deleted_at']))
                <p>This conversation is closed to new replies.</p>
            @elseif ($replyUnavailable)
                <p>The selected comment is unavailable for replies. @if ($draft) Your draft is saved. @endif <a class="mf-text-link" href="{{ route('threads.show', ['thread' => $post['id'], 'reply_to' => 0] + $searchContext) }}#reply-form">Reply to the thread instead</a></p>
            @elseif (! session()->has('forum.user'))
                <p><a class="mf-text-link" href="{{ route('account.sign-in', ['return_to' => request()->getRequestUri()]) }}">Sign in to reply</a> or <a class="mf-text-link" href="{{ route('account.register', ['return_to' => request()->getRequestUri()]) }}">create an account</a> to join the conversation.</p>
            @else
                <form method="POST" action="{{ route('threads.comment', $post['id']) }}" class="mf-account-form" data-posting-form>
                    @csrf
                    @if ($searchContext)<input type="hidden" name="from" value="{{ $searchContext['from'] }}">@endif
                    <input type="hidden" name="parent_comment_id" value="{{ $reply['id'] ?? '' }}">
                    @if ($reply)<blockquote>{{ Str::limit($reply['body'], 200) }}</blockquote><a class="mf-text-link" href="{{ route('threads.show', ['thread' => $post['id'], 'reply_to' => 0] + $searchContext) }}#reply-form">Reply to the thread instead</a>@endif
                    <label for="reply-body">Your reply</label>
                    <textarea id="reply-body" name="body" rows="5" maxlength="10000" required>{{ old('body', $draft['body'] ?? '') }}</textarea>
                    <button type="submit" class="mf-button mf-primary">Post reply</button>
                </form>
            @endif
        </section>
    </main>
</x-search-layout>
