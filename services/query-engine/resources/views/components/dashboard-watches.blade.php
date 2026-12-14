<div class="mf-directory">
    <div class="mf-board-stack">
        <section class="mf-board-card">
            <h2>Watched URLs</h2>
            <p>Get an inbox update when someone starts a new discussion about a page. Saving a page alone never turns on alerts.</p>
            <form method="POST" action="{{ route('navigators.watch', $id) }}" class="mf-account-form mf-board-form" autocomplete="off">
                <x-community-account />
                @method('PUT')
                <label>Page URL<input type="url" name="source_url" maxlength="2048" placeholder="https://example.com/page" required></label>
                <button type="submit" class="mf-button mf-primary">Watch URL</button>
            </form>
            @forelse ($data['watches'] as $watch)
                <div class="mf-calendar-row">
                    <p class="mf-muted">{{ $watch['origin'] === 'participation' ? 'From participation' : 'Added by you' }}</p>
                    <bdi dir="ltr">{{ $watch['source_url'] }}</bdi>
                    <div class="mf-board-actions">
                        <a class="mf-text-link" href="{{ route('discussions', ['url' => $watch['source_url']]) }}" rel="noreferrer">View discussions</a>
                        <form method="POST" action="{{ route('navigators.unwatch', [$id, $watch['id']]) }}">
                            <x-community-account />
                            @method('DELETE')
                            <button type="submit" class="mf-text-link">Stop watching</button>
                        </form>
                    </div>
                </div>
            @empty
                <p class="mf-muted">No watched pages yet.</p>
            @endforelse
        </section>
        <section class="mf-board-card">
            <h2>Watch on participation</h2>
            <p>When on, starting or replying to a linked discussion anywhere adds its URL to {{ $workspace['name'] }}. Turning this off stops future additions. You can stop watching individual pages above.</p>
            <form method="POST" action="{{ route('navigators.watch', $id) }}">
                <x-community-account />
                @method('PUT')
                <button class="mf-button mf-secondary" name="participation" value="{{ $data['participation'] ? '0' : '1' }}">{{ $data['participation'] ? 'Turn off participation watches' : 'Turn on participation watches' }}</button>
            </form>
        </section>
    </div>
    <aside class="mf-board-card">
        <h2>Activity · {{ $data['activity']['unread'] }} unread</h2>
        <p><a class="mf-text-link" href="{{ route('inbox.index') }}">Open inbox →</a></p>
        <p><a class="mf-text-link" href="{{ route('navigators.calendar', $id) }}">Manage calendar alerts →</a></p>
        <x-activity-list :activity="$data['activity']" />
        <x-private-pages :page="$data['activity']" :action="route('navigators.watches', $id)" />
    </aside>
</div>
