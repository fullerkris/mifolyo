@php
    $context = \App\Support\SearchContext::parameters(request());
    $returnTo = \App\Services\ForumApi::returnTo(request('return_to', $context['from'] ?? '/'));
    $parameters = $context + ['return_to' => $returnTo];
    $topic = $input['topic'] ?? null;
@endphp
<x-search-layout title="Explore discussions — MiFolyo">
    <main id="main" class="mf-page mf-discussion-page" tabindex="-1">
        <a class="mf-text-link mf-back-link" href="{{ $returnTo }}">← Back to browsing</a>
        <div class="mf-section-heading">
            <p class="mf-eyebrow">Follow your curiosity</p>
            <h1>{{ $topic ? config('topics')[$topic].' discussions' : (($meta['personalized'] ?? false) ? 'Discussions for your interests' : 'Explore discussions') }}</h1>
            <p class="mf-account-intro">Conversations about real sources, with the most replies first. Open the source, weigh the evidence, and add a perspective.</p>
            <a class="mf-text-link" href="{{ route('forum.search') }}">Search all posts, replies and tags →</a>
            @if ($meta['personalized'] ?? false)<p class="mf-account-intro">Based on {{ implode(', ', array_map(fn ($slug) => config('topics')[$slug], $meta['topics'])) }}.</p>@endif
        </div>
        <nav class="mf-topic-nav" aria-label="Discussion topics">
            <a href="{{ route('topics', $parameters) }}" @if (! $topic) aria-current="page" @endif>{{ session()->has('forum.user') ? 'For you' : 'All topics' }}</a>
            @foreach (config('topics') as $slug => $name)
                <a href="{{ route('topics', ['topic' => $slug] + $parameters) }}" @if ($topic === $slug) aria-current="page" @endif>{{ $name }}</a>
            @endforeach
        </nav>
        <p class="mf-discovery-note">
            <a class="mf-text-link" href="{{ route('communities.index') }}">Browse communities</a> ·
            @if (session()->has('forum.user'))<a class="mf-text-link" href="{{ route('account.show', ['return_to' => \App\Services\ForumApi::returnTo(request()->getRequestUri())]) }}">Change your interests</a> · @endif
            <a class="mf-text-link" href="{{ route('guidelines', ['return_to' => \App\Services\ForumApi::returnTo(request()->getRequestUri())]) }}">Community guidelines</a>
        </p>
        @if ($status !== 200)
            <section class="mf-empty-state" role="alert">
                <h2>{{ $status === 429 ? 'A moment to catch up' : 'Discussions are temporarily unavailable' }}</h2>
                <p>{{ $status === 429 ? 'Please wait a minute, then try again.' : 'We could not load suggestions. Your topics are still here; search remains available.' }}</p>
                <a class="mf-button mf-primary" href="{{ route('topics', $input + $parameters) }}">Try again</a>
                <a class="mf-button mf-secondary" href="{{ $returnTo }}">Back to browsing</a>
            </section>
        @elseif ($threads === [])
            <section class="mf-empty-state">
                <x-search-icon name="chat" />
                <h2>{{ $meta['total'] > 0 ? 'No discussions on this page' : 'No discussions in these topics yet' }}</h2>
                <p>{{ $meta['total'] > 0 ? 'Return to the first page to explore the available conversations.' : 'Try another topic above, or search for a source and choose Discuss to start a thoughtful conversation.' }}</p>
                @if ($meta['total'] > 0)<a class="mf-button mf-primary" href="{{ route('topics', array_diff_key($input, ['page' => true]) + $parameters) }}">Back to first page</a>@endif
                <a class="mf-button mf-secondary" href="{{ route('home') }}">Find a source</a>
            </section>
        @else
            <div class="mf-thread-list">
                @foreach ($threads as $thread)
                    <article class="mf-thread">
                        <p class="mf-eyebrow">{{ config('topics')[data_get($thread, 'community.slug')] }}</p>
                        <h2><a class="mf-topic-thread" href="{{ route('threads.show', ['thread' => $thread['id']] + $context) }}">{{ $thread['title'] }}</a></h2>
                        <p class="mf-thread-meta"><x-forum-author :author="$thread['author'] ?? null" :link="true" />@if (! empty($thread['edited_at'])) · Edited @endif · {{ $thread['comment_count'] ?? 0 }} replies</p>
                        @if (is_string($thread['body'] ?? null))<p class="mf-thread-body">{{ Str::limit($thread['body'], 240) }}</p>@endif
                        <x-post-tags :tags="$thread['tags'] ?? []" />
                        <a class="mf-source-link mf-thread-open" href="{{ $thread['source_url'] }}" target="_blank" rel="noopener noreferrer">Read source: {{ parse_url($thread['source_url'], PHP_URL_HOST) }}</a>
                    </article>
                @endforeach
            </div>
        @endif
        @if ($meta && $meta['last_page'] > 1)
            <nav class="mf-pagination" aria-label="Topic discussion pages">
                @if ($meta['current_page'] > 1)<a href="{{ route('topics', ['page' => $meta['current_page'] - 1] + $input + $parameters) }}">← Previous</a>@endif
                <span>Page {{ $meta['current_page'] }} of {{ $meta['last_page'] }}</span>
                @if ($meta['current_page'] < min(10000, $meta['last_page']))<a href="{{ route('topics', ['page' => $meta['current_page'] + 1] + $input + $parameters) }}">Next →</a>@endif
            </nav>
        @endif
    </main>
</x-search-layout>
