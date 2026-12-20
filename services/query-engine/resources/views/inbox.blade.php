<x-search-layout title="Inbox — MiFolyo" :home="true">
    <main class="mf-page mf-boards mf-agenda" id="main" tabindex="-1">
        <header class="mf-nav-heading">
            <div><p class="mf-eyebrow">Private · All Navigators</p><h1>Inbox</h1></div>
            <a class="mf-text-link" href="{{ route('navigators.index') }}">My Navigators →</a>
        </header>
        <div class="mf-board-stack">
            <section class="mf-board-card">
                <h2>Direct replies</h2>
                <p>In-app notifications for new replies to your posts and comments are {{ $replies ? 'on' : 'off' }}.</p>
                <form action="{{ route('inbox.update') }}" method="POST">
                    <x-community-account />
                    @method('PUT')
                    <button class="mf-button mf-secondary" name="replies" value="{{ $replies ? '0' : '1' }}">{{ $replies ? 'Turn off reply alerts' : 'Turn on reply alerts' }}</button>
                </form>
                <p class="mf-muted">Manage URL watches and calendar alerts in each Navigator. An update shared across several Navigators appears here once.</p>
            </section>
            <section class="mf-board-card">
                <h2>Activity · {{ $activity['unread'] }} unread</h2>
                <x-activity-list :activity="$activity" :manage="true" />
                <x-community-pages :page="$activity" />
            </section>
        </div>
    </main>
</x-search-layout>
