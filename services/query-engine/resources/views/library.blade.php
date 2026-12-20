<x-search-layout :title="$book['title'].' — Research library'" :home="true">
    @php($action = route('libraries.manage', $id))
    <main id="main" class="mf-page mf-boards mf-agenda mf-board-stack" tabindex="-1">
        <a class="mf-text-link" href="{{ route('libraries.index') }}">← Research libraries</a>
        <div>
            <p class="mf-eyebrow">{{ $book['audience'] === 'invite' ? 'Invitation only' : ucfirst($book['audience']) }} · Curated by {{ $book['owner'] }}</p>
            <h1>{{ $book['title'] }}</h1>
        </div>
        @if ($book['audience'] === 'community')
            <a class="mf-text-link" href="{{ route('communities.show', $book['community']['slug']) }}">{{ $book['community']['name'] }} members</a>
        @endif
        @if ($book['audience'] === 'public' && $book['references'])
            @if (session()->has('forum.user'))
                <details class="mf-board-card">
                    <summary>Copy to a new Navigator</summary>
                    <form class="mf-account-form mf-board-form" method="POST" action="{{ $action }}">
                        <x-community-account />
                        <label>New Navigator name<input name="name" required maxlength="80"></label>
                        <p>Creates an independent copy of the published references with alerts off.</p>
                        <button class="mf-button mf-primary" name="action" value="copy">Copy references</button>
                    </form>
                </details>
            @else
                <a class="mf-text-link" href="{{ route('account.sign-in', ['return_to' => route('libraries.show', $id, false)]) }}">Sign in to copy this library</a>
            @endif
        @endif
        @if ($book['mine'] || $book['audience'] !== 'public')
            <p>To {{ $book['mine'] ? 'add' : 'suggest' }} references, choose <strong>Sharing</strong> in <a class="mf-text-link" href="{{ route('navigators.index') }}">your Navigator</a> and select this library.</p>
        @endif
        @if ($book['audience'] === 'invite')
            @if ($book['mine'])
                <section class="mf-board-card">
                    <h2>Collaborators</h2>
                    <form method="POST" class="mf-account-form mf-board-form" action="{{ $action }}">
                        <x-community-account />
                        <label>MiFolyo username<input name="username" required maxlength="255"></label>
                        <button class="mf-button mf-secondary" name="action" value="invite">Invite collaborator</button>
                    </form>
                    @foreach ($book['members'] as $member)
                        <form class="mf-board-actions" method="POST" action="{{ $action }}">
                            <x-community-account />
                            <input type="hidden" name="username" value="{{ $member['username'] }}">
                            <span>{{ $member['username'] }} · {{ $member['accepted'] ? 'Collaborator' : 'Invited' }}</span>
                            <button class="mf-text-link" name="action" value="revoke">Revoke access</button>
                        </form>
                    @endforeach
                </section>
            @else
                <form method="POST" action="{{ $action }}">
                    <x-community-account />
                    <button class="mf-text-link" name="action" value="leave">Leave library</button>
                </form>
            @endif
        @endif
        @forelse ($book['references'] as $entry)
            <article class="mf-board-card">
                @unless ($entry['approved'])<p class="mf-eyebrow">Suggested · awaiting your review</p>@endunless
                <x-library-reference :reference="$entry['reference']" />
                @if ($book['mine'])
                    <form class="mf-board-actions" method="POST" action="{{ $action }}">
                        <x-community-account />
                        <input type="hidden" name="item" value="{{ $entry['id'] }}">
                        @unless ($entry['approved'])<button class="mf-button mf-secondary" name="action" value="approve">Approve suggestion</button>@endunless
                        <button class="mf-text-link" name="action" value="remove">{{ $entry['approved'] ? 'Remove reference' : 'Dismiss suggestion' }}</button>
                    </form>
                @endif
            </article>
        @empty
            <p class="mf-board-card">No references yet.</p>
        @endforelse
        @if ($book['mine'])
            <details>
                <summary>Remove library</summary>
                <p>This ends sharing and removes invitations. Private Navigators and existing copies are independent.</p>
                <form method="POST" action="{{ $action }}">
                    <x-community-account />
                    <button class="mf-button mf-danger" name="action" value="delete">Delete library</button>
                </form>
            </details>
        @endif
    </main>
</x-search-layout>
