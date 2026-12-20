<x-search-layout :title="$board['name'].' — MiFolyo'">
    <main id="main" class="mf-page mf-boards" tabindex="-1">
        <a class="mf-text-link" href="{{ route('communities.index') }}">← All communities</a>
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
                <span class="mf-board-mark" aria-hidden="true">{{ Str::upper(Str::substr($board['name'], 0, 1)) }}</span>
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
                    @if ($role === 'owner')<a href="#manage" class="mf-button mf-secondary">Manage community</a>@endif
                    <x-report-item type="placement" :board="$board" />
                @endif
            </div>
        </header>
        <nav class="mf-board-nav" aria-label="Community">
            <a href="{{ route('communities.show', $board['slug']) }}" aria-current="page">Home</a>
            <a href="#posts">Posts</a><a href="#sub-spheres">Sub-spheres</a>
            @if (empty($board['is_nsfw']))<a href="{{ route('communities.calendar', $board['slug']) }}">Calendar</a>@endif
            <a href="#resources">Resources</a><a href="#about">About</a>
            <a href="{{ route('forum.search', ['community' => $board['slug']]) }}">Search this community</a>
        </nav>
        <div class="mf-board-grid">
            <aside class="mf-board-stack">
                <section class="mf-board-card" id="about">
                    <h2>About</h2>
                    <p>{{ $board['description'] ?: 'A space for discussion and shared sources.' }}</p>
                    @if ($board['rules'])<h3>Community rules</h3><p class="mf-board-copy">{{ $board['rules'] }}</p>@endif
                    <a class="mf-text-link" href="{{ route('guidelines', ['return_to' => request()->getRequestUri()]) }}">Community guidelines</a>
                    @if ($board['moderators'])
                        <h3>Moderators</h3>
                        @foreach ($board['moderators'] as $moderator)
                            <p>{{ $moderator['username'] }} · {{ ucfirst($moderator['role']) }}</p>
                        @endforeach
                    @endif
                </section>
                <section id="resources" class="mf-board-card">
                    <h2>Resources</h2>
                    @forelse ($board['resources'] ?? [] as $resource)
                        @if (\App\Support\SearchResultPresenter::isSourceUrl($resource['url'] ?? null))
                            <p><a class="mf-text-link" href="{{ $resource['url'] }}" rel="noopener noreferrer nofollow" target="_blank">{{ $resource['label'] }} <x-search-icon name="external" /></a></p>
                        @endif
                    @empty
                        <p>No links added yet.</p>
                    @endforelse
                    @if ($board['libraries'])
                        <h3>Member libraries</h3>
                        @foreach ($board['libraries'] as $library)
                            <p><a class="mf-text-link" href="{{ route('libraries.show', $library['id']) }}">{{ $library['title'] }}</a></p>
                        @endforeach
                    @endif
                </section>
            </aside>
            <section id="posts" class="mf-board-stack">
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
                            <a href="{{ route('communities.show', ['slug' => $board['slug'], 'sort' => $key]) }}#posts" @if ($key === $sort) aria-current="page" @endif>{{ $label }}</a>
                        @endforeach
                    </nav>
                </div>
                @forelse ($page['data'] as $post)
                    <article class="mf-thread">
                        <p class="mf-eyebrow">{{ ($post['content_type'] ?? 'link') === 'text' ? 'Original post' : 'Source discussion' }}{{ !empty($post['edited_at']) ? ' · Edited' : '' }}</p>
                        <h3><a href="{{ route('threads.show', $post['id']) }}">{{ $post['title'] }}</a></h3>
                        <p class="mf-thread-meta"><x-forum-author :author="$post['author'] ?? null" /> · {{ $post['score'] }} points · {{ $post['comment_count'] }} {{ $post['comment_count'] === 1 ? 'reply' : 'replies' }}{{ $post['is_locked'] ? ' · Locked' : '' }}</p>
                        @if ($post['body'])<p class="mf-thread-body">{{ Str::limit($post['body'], 260) }}</p>@endif
                        <x-post-tags :tags="$post['tags'] ?? []" />
                        @if ($url = \App\Support\SourceUrl::http($post['reading_url'] ?? $post['source_url'] ?? null))
                            <a href="{{ $url }}" class="mf-source-link mf-thread-open" target="_blank" rel="noopener noreferrer">{{ parse_url($url, PHP_URL_HOST) }} <x-search-icon name="external" /></a>
                        @endif
                    </article>
                @empty
                    <p class="mf-board-card">No posts here yet. Write a post or share a source to start the conversation.</p>
                @endforelse
                <x-community-pages :page="$page" :filters="['sort' => $sort]" anchor="#posts" />
            </section>
            <aside class="mf-board-stack">
                @if (empty($board['is_nsfw']))
                    <section class="mf-board-card">
                        <h2>Upcoming events</h2>
                        @forelse ($board['events'] ?? [] as $event)
                            <x-event-link :event="$event" :board="$board" />
                        @empty
                            <p>No events scheduled.</p>
                        @endforelse
                        <p><a class="mf-text-link" href="{{ route('communities.calendar', $board['slug']) }}">Open calendar →</a></p>
                    </section>
                @endif
                @if (!empty($board['popular_tags']))
                    <section class="mf-board-card">
                        <h2>Popular tags</h2>
                        <x-post-tags :tags="$board['popular_tags']" :community="$board['slug']" />
                    </section>
                @endif
                <section class="mf-board-card" id="sub-spheres">
                    <h2>Sub-spheres</h2>
                    @forelse ($board['sub_spheres'] as $sub)
                        <p><a class="mf-text-link" href="{{ route('spheres.show', $sub['slug']) }}">{{ $sub['name'] }}</a>{{ $sub['promoted_at'] ? ' · Full sphere' : '' }}</p>
                    @empty
                        <p>No sub-spheres yet.</p>
                    @endforelse
                    @if ($board['sub_sphere_posts'])
                        <h3>Recent conversations</h3>
                        @foreach ($board['sub_sphere_posts'] as $post)
                            <p><a class="mf-text-link" href="{{ route('threads.show', $post['id']) }}">{{ $post['title'] }}</a></p>
                        @endforeach
                    @endif
                </section>
                @if ($board['related'])
                    <section class="mf-board-card">
                        <h2>Related communities</h2>
                        @foreach ($board['related'] as $other)<p><a class="mf-text-link" href="{{ route('communities.show', $other['slug']) }}">{{ $other['name'] }}</a></p>@endforeach
                    </section>
                @endif
            </aside>
        </div>
        @if ($role === 'owner') @include('components.community-management') @endif
    </main>
</x-search-layout>
