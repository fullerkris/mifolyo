<x-search-layout title="Research libraries — MiFolyo">
    <main id="main" class="mf-page mf-boards mf-agenda mf-board-stack" tabindex="-1">
        <h1>Research libraries</h1>
        @if (session()->has('forum.user'))
            <p>To create a library or suggest references, open <a class="mf-text-link" href="{{ route('navigators.index') }}">a Navigator</a> and choose Sharing.</p>
        @else
            <p>Browse published references. Sign in to see invitations and community libraries.</p>
        @endif
        @foreach ($invitations as $invite)
            <section class="mf-board-card">
                <p class="mf-eyebrow">{{ $invite['owner'] }} invited you</p>
                <h2>{{ $invite['title'] }}</h2>
                <form class="mf-board-actions" method="POST" action="{{ route('libraries.manage', $invite['id']) }}">
                    <x-community-account />
                    <button class="mf-button mf-primary" name="action" value="accept">Accept invitation</button>
                    <button class="mf-button mf-secondary" name="action" value="leave">Decline</button>
                </form>
            </section>
        @endforeach
        @forelse ($libraries as $book)
            <article class="mf-board-card">
                <p class="mf-eyebrow">{{ $book['community']['name'] ?? ($book['audience'] === 'public' ? 'Public' : 'Invitation only') }} · {{ $book['mine'] ? 'Your library' : $book['owner'] }}</p>
                <h2><a href="{{ route('libraries.show', $book['id']) }}">{{ $book['title'] }}</a></h2>
            </article>
        @empty
            <p class="mf-board-card">No libraries available yet.</p>
        @endforelse
    </main>
</x-search-layout>
