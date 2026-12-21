<x-search-layout :title="$board['name'].' — MiFolyo'" :preview="$preview">
    <main id="main" class="mf-page mf-boards mf-themed mf-palette-{{ $theme['palette'] }} mf-face-{{ $theme['font'] }} mf-bg-{{ $theme['background'] }} mf-menu-{{ $theme['navigation'] }} mf-posts-{{ $theme['posts'] }}" tabindex="-1">
        <div class="mf-board-actions">
            <a class="mf-text-link" href="{{ route('communities.index') }}">← All communities</a>
            @if ($preview)
                <span class="mf-eyebrow">Owner preview</span>
            @elseif (!empty($board['theme']))
                <a class="mf-text-link" href="{{ route('communities.show', ['slug' => $board['slug'], 'sort' => $sort] + ($plain ? [] : ['plain' => 1])) }}">{{ $plain ? 'Use community theme' : 'Use default view' }}</a>
            @endif
        </div>
        <header class="mf-board-hero">
            <div class="mf-board-actions">
                @foreach ($board['placements'] as $placement)
                    <a class="mf-board-tag" href="{{ route('spheres.show', $placement['sphere']['slug']) }}">Sphere: {{ $placement['sphere']['name'] }}</a>
                    @if ($parent = $placement['sphere']['parent_community'] ?? null)
                        <a class="mf-text-link" href="{{ route('communities.show', $parent['slug']) }}">From {{ $parent['name'] }}</a>
                    @endif
                @endforeach
            </div>
            <div class="mf-board-title">
                <span class="mf-board-mark" aria-hidden="true">{{ $theme['mark'] ?? Str::upper(Str::substr($board['name'], 0, 1)) }}</span>
                <div>
                    <h1>{{ $board['name'] }}</h1>
                    <p>{{ $board['is_private'] ? 'Private' : 'Public' }} · {{ $board['member_count'] }} {{ $board['member_count'] === 1 ? 'member' : 'members' }}{{ $role ? ' · '.ucfirst($role) : '' }}</p>
                </div>
            </div>
            @if ($board['description'])<p>{{ Str::limit($board['description'], 220) }}</p>@endif
            <div class="mf-board-actions">
                @if (! session()->has('forum.user'))
                    <a class="mf-button mf-primary" href="{{ route('account.sign-in', ['return_to' => route('communities.show', $board['slug'], false)]) }}">Sign in to join</a>
                @else
                    @if ($role !== 'owner')
                        <form action="{{ route('communities.membership', $board['slug']) }}" method="POST">
                            <x-community-account />
                            @if (! $role)
                                <button class="mf-button mf-primary" name="choice" value="join">Join community</button>
                            @else
                                <details>
                                    <summary>Joined</summary>
                                    @if ($board['is_private'])<p>Leaving removes access until you receive another invitation.</p>@endif
                                    <button class="mf-button mf-secondary" name="choice" value="leave">Leave community</button>
                                </details>
                            @endif
                        </form>
                    @endif
                    @if (in_array($role, ['moderator', 'owner']))<a class="mf-button mf-secondary" href="{{ route('moderation.index') }}">Moderation queue</a>@endif
                    @if ($role === 'owner' && !$preview)
                        <a href="#manage" class="mf-button mf-secondary">Manage community</a>
                        <a href="{{ route('communities.appearance', $board['slug']) }}" class="mf-button mf-secondary">Edit appearance</a>
                    @endif
                    <x-report-item type="placement" :board="$board" />
                @endif
            </div>
        </header>
        <nav class="mf-board-nav" aria-label="Community">
            <a href="{{ route('communities.show', ['slug' => $board['slug']] + ($plain ? ['plain' => 1] : [])) }}" aria-current="page">Home</a>
            <a href="#posts">Posts</a><a href="#sub-spheres">Sub-spheres</a>
            @if (empty($board['is_nsfw']))<a href="{{ route('communities.calendar', $board['slug']) }}">Calendar</a>@endif
            <a href="#resources">Resources</a><a href="#about">About</a>
            <a href="{{ route('forum.search', ['community' => $board['slug']]) }}">Search this community</a>
        </nav>
        <div class="mf-dash-grid">
            @if ($theme['layout'][0])
                <aside class="mf-board-stack mf-dash-lane-0">
                    @foreach ($theme['layout'][0] as $widget) @include('components.community-widget') @endforeach
                </aside>
            @endif
            <section id="posts" class="mf-board-stack mf-dash-lane-1">
                @foreach ($theme['layout'][1] as $widget) @include('components.community-widget') @endforeach
                @if ($board['welcome'])
                    <article class="mf-board-card mf-board-welcome">
                        <h2>Pinned welcome</h2>
                        <p class="mf-board-copy">{{ $board['welcome'] }}</p>
                    </article>
                @endif
                @if (session()->has('forum.user'))
                    <details class="mf-board-card" name="composer">
                        <summary>Write an original post</summary>
                        <form class="mf-account-form mf-board-form" action="{{ route('communities.publish', $board['slug']) }}" method="POST" data-posting-form>
                            <x-community-account />
                            <label>Post title<input name="title" maxlength="300" required></label>
                            <label>Post text<textarea name="body" rows="6" maxlength="50000" required></textarea></label>
                            <x-tag-field id="post-tags" />
                            <button class="mf-button mf-primary" type="submit">Publish post</button>
                        </form>
                    </details>
                    <details class="mf-board-card" name="composer">
                        <summary>Start a source discussion</summary>
                        <form class="mf-account-form mf-board-form" action="{{ route('communities.discuss', $board['slug']) }}" method="POST" data-posting-form>
                            <x-community-account />
                            <label>Source URL<input type="url" name="source_url" maxlength="2048" required></label>
                            <label>Discussion title<input name="title" maxlength="300" required></label>
                            <label>Perspective (optional)<textarea name="body" rows="4" maxlength="50000"></textarea></label>
                            <x-tag-field id="discussion-tags" />
                            <button class="mf-button mf-primary" type="submit">Post discussion</button>
                        </form>
                    </details>
                @endif
                <div class="mf-board-actions">
                    <h2>Posts</h2>
                    <nav class="mf-board-nav" aria-label="Sort posts">
                        @foreach (['new' => 'Latest', 'hot' => 'Popular', 'top' => 'Top'] as $key => $label)
                            <a href="{{ route('communities.show', ['slug' => $board['slug'], 'sort' => $key] + ($plain ? ['plain' => 1] : [])) }}#posts" @if ($key === $sort) aria-current="page" @endif>{{ $label }}</a>
                        @endforeach
                    </nav>
                </div>
                <div class="mf-board-posts">
                    @forelse ($page['data'] as $post)
                        <article class="mf-thread">
                            <p class="mf-eyebrow">{{ ($post['content_type'] ?? 'link') === 'text' ? 'Original post' : 'Source discussion' }}{{ !empty($post['edited_at']) ? ' · Edited' : '' }}</p>
                            <h3><a href="{{ route('threads.show', $post['id']) }}">{{ $post['title'] }}</a></h3>
                            <p class="mf-thread-meta"><x-forum-author :author="$post['author'] ?? null" :link="true" /> · {{ $post['score'] }} points · {{ $post['comment_count'] }} {{ $post['comment_count'] === 1 ? 'reply' : 'replies' }}{{ $post['is_locked'] ? ' · Locked' : '' }}</p>
                            @if ($post['body'])<p class="mf-thread-body">{{ Str::limit($post['body'], 260) }}</p>@endif
                            <x-post-tags :tags="$post['tags'] ?? []" />
                            @if ($url = \App\Support\SourceUrl::http($post['reading_url'] ?? $post['source_url'] ?? null))
                                <a href="{{ $url }}" class="mf-source-link mf-thread-open" target="_blank" rel="noopener noreferrer">{{ parse_url($url, PHP_URL_HOST) }} <x-search-icon name="external" /></a>
                            @endif
                        </article>
                    @empty
                        <p class="mf-board-card">No posts here yet. Write a post or share a source to start the conversation.</p>
                    @endforelse
                </div>
                <x-community-pages :page="$page" :filters="['sort' => $sort] + ($plain ? ['plain' => 1] : [])" anchor="#posts" />
            </section>
            @if ($theme['layout'][2])
                <aside class="mf-board-stack mf-dash-lane-2">
                    @foreach ($theme['layout'][2] as $widget) @include('components.community-widget') @endforeach
                </aside>
            @endif
        </div>
        @if ($role === 'owner' && !$preview) @include('components.community-management') @endif
    </main>
</x-search-layout>
