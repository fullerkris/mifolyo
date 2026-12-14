<x-search-layout :title="($sphere['name'] ?? 'Communities').' — MiFolyo'">
    <main id="main" class="mf-page mf-boards" tabindex="-1">
        <header class="mf-board-hero">
            <p class="mf-eyebrow">{{ $sphere ? (isset($sphere['parent_community']) && ! $sphere['promoted_at'] ? 'Sub-sphere' : 'Sphere') : 'Community directory' }}</p>
            <h1>{{ $sphere['name'] ?? ($mine ? 'My communities' : 'Explore communities') }}</h1>
            @if (isset($sphere['parent_community']))
                <p>Part of <a href="{{ route('communities.show', $sphere['parent_community']['slug']) }}">{{ $sphere['parent_community']['name'] }}</a>{{ $sphere['promoted_at'] ? ' · Promoted to a full sphere' : '' }}</p>
            @else
                <p>Browse by sphere. Join a community once, wherever you find it.</p>
            @endif
            <div class="mf-board-actions">
                <a class="mf-button mf-secondary" href="{{ route('forum.search', ['sphere' => $sphere['slug'] ?? null]) }}">Search posts and tags</a>
                @if (session()->has('forum.user'))
                    <a class="mf-button mf-secondary" href="{{ route('communities.index', ['mine' => 1]) }}">My communities</a>
                    @if ($page['moderator'] ?? false)<a class="mf-button mf-secondary" href="{{ route('moderation.index') }}">Moderation queue</a>@endif
                    <a class="mf-button mf-primary" href="#create-community">{{ ($page['eligibility']['eligible'] ?? false) ? 'Start a community' : 'Creation progress' }}</a>
                @else
                    <a class="mf-button mf-primary" href="{{ route('account.sign-in', ['return_to' => request()->getRequestUri()]) }}">Sign in to join</a>
                @endif
            </div>
        </header>
        <nav class="mf-board-nav" aria-label="Browse spheres">
            <a href="{{ route('communities.index') }}" @if (! $sphere && ! $mine) aria-current="page" @endif>All communities</a>
            @foreach ($page['spheres'] as $choice)
                <a href="{{ route('spheres.show', $choice['slug']) }}" @if ($choice['slug'] === ($sphere['slug'] ?? null)) aria-current="page" @endif>{{ $choice['name'] }}</a>
            @endforeach
        </nav>
        @foreach ($page['invitations'] ?? [] as $invitation)
            <form class="mf-board-card mf-board-actions" action="{{ route('communities.membership', $invitation['slug']) }}" method="POST">
                <x-community-account />
                <strong>Invitation to {{ $invitation['name'] }} · Private</strong>
                <button class="mf-button mf-primary" name="choice" value="join">Accept invitation</button>
                <button class="mf-button mf-secondary" name="choice" value="decline">Decline</button>
            </form>
        @endforeach
        <div class="mf-directory">
            <section aria-label="Communities">
                <div class="mf-directory-cards">
                    @forelse ($page['data'] as $board)
                        <article class="mf-board-card mf-directory-board">
                            <div class="mf-board-title">
                                <span class="mf-board-mark" aria-hidden="true">{{ Str::upper(Str::substr($board['name'], 0, 1)) }}</span>
                                <div>
                                    <h2><a href="{{ route('communities.show', $board['slug']) }}">{{ $board['name'] }}</a></h2>
                                    <p class="mf-search-hint">{{ $board['member_count'] }} {{ $board['member_count'] === 1 ? 'member' : 'members' }}{{ $board['is_private'] ? ' · Private' : '' }}{{ $board['viewer_role'] ? ' · '.ucfirst($board['viewer_role']) : '' }}</p>
                                </div>
                            </div>
                            <p>{{ Str::limit($board['description'] ?? '', 180) }}</p>
                            <div class="mf-board-actions">
                                @foreach ($board['placements'] as $placement)
                                    <a class="mf-board-tag" href="{{ route('spheres.show', $placement['sphere']['slug']) }}">Sphere: {{ $placement['sphere']['name'] }}</a>
                                @endforeach
                            </div>
                            <x-report-item type="placement" :board="$board" :sphere="$sphere['slug'] ?? null" />
                        </article>
                    @empty
                        <section class="mf-board-card">
                            <h2>{{ $mine ? 'You haven’t joined any communities yet.' : 'No communities here yet.' }}</h2>
                            <a class="mf-text-link" href="{{ route('communities.index') }}">Browse all communities</a>
                        </section>
                    @endforelse
                </div>
                <x-community-pages :page="$page" :filters="$mine ? ['mine' => 1] : []" />
            </section>
            <aside id="create-community" tabindex="-1" class="mf-board-card">
                <p class="mf-eyebrow">Start your own</p>
                <h2>Create a community</h2>
                @if ($progress = $page['eligibility'] ?? null)
                    @if ($progress['eligible'])
                        <form class="mf-account-form mf-board-form" method="POST" action="{{ route('communities.create') }}">
                            <x-community-account />
                            <label>Community name<input name="name" maxlength="120" required></label>
                            <label>Description<textarea rows="3" name="description" maxlength="4000"></textarea></label>
                            <fieldset>
                                <legend>Choose 1–8 spheres</legend>
                                <div class="mf-sphere-choices">
                                    @foreach ($page['spheres'] as $choice)
                                        <label><input type="checkbox" name="spheres[]" value="{{ $choice['slug'] }}" @checked($choice['slug'] === ($sphere['slug'] ?? null))> {{ $choice['name'] }}</label>
                                    @endforeach
                                </div>
                            </fieldset>
                            <label><input type="checkbox" name="is_private" value="1"> Private, by invitation only</label>
                            <button class="mf-button mf-primary" type="submit">Create community</button>
                        </form>
                    @else
                        <p><strong>{{ $progress['days'] }} of {{ $progress['required'] }} active days</strong></p>
                        <progress value="{{ $progress['days'] }}" max="{{ $progress['required'] }}" aria-label="Active days"></progress>
                        <p>Read a discussion, explore communities or use a Navigator while signed in. Each UTC day counts once. The days don’t have to be consecutive.</p>
                    @endif
                @else
                    <p>After 30 active days, you can start a community. Sign in to track your progress.</p>
                @endif
            </aside>
        </div>
    </main>
</x-search-layout>
