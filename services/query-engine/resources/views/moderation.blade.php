<x-search-layout title="Moderation — MiFolyo">
    <main id="main" class="mf-page mf-discussion-page mf-boards" tabindex="-1">
        <a class="mf-text-link" href="{{ route('communities.index') }}">← Communities</a>
        <header class="mf-board-hero">
            <p class="mf-eyebrow">Your communities</p>
            <h1>{{ $history ? 'Moderation history' : 'Moderation queue' }}</h1>
            <p>{{ $history ? 'Locks and removals, most recent first. Dismissed reports have their own record.' : 'Only owners and moderators of each community can review its reports.' }}</p>
        </header>
        <nav class="mf-board-nav" aria-label="Moderation">
            @foreach (['open' => 'Open', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed', 'history' => 'Action history'] as $key => $label)
                <a href="{{ route('moderation.index', ['view' => $key]) }}" @if ($view === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <div class="mf-board-stack">
            @forelse ($page['data'] as $item)
                @php
                    $type = $item['target_type'];
                    $target = $item[$history ? 'actionable' : 'reportable'] ?? null;
                    $targetId = $item[$history ? 'actionable_id' : 'reportable_id'];
                    $report = $history ? ($item['report'] ?? null) : $item;
                    $available = $target && ! ($target['is_removed'] ?? false) && empty($target['author_deleted_at']);
                    $board = $item['community'];
                @endphp
                <article class="mf-board-card mf-case" id="case-{{ $item['id'] }}">
                    <p class="mf-eyebrow"><a href="{{ route('communities.show', $board['slug']) }}">{{ $board['name'] }}</a> · {{ $type }} #{{ $targetId }}</p>
                    <h2>{{ $history ? ucfirst($type).($item['action'] === 'lock' ? ' locked' : ' removed') : $item['reason'] }}</h2>
                    @if ($type === 'placement')
                        <p>Placement: <strong>{{ $report['placement_name'] ?? 'Unavailable' }}</strong></p>
                    @elseif ($available)
                        <blockquote>{{ Str::limit($target['title'] ?? $target['body'] ?? '', 500) }}</blockquote>
                        @if ($type === 'post')<x-post-tags :tags="$target['tags'] ?? []" />@endif
                        <a class="mf-text-link" href="{{ route('threads.show', $type === 'comment' ? $target['post_id'] : $targetId) }}{{ $type === 'comment' ? '#comment-'.$targetId : '' }}">View in context</a>
                    @else
                        <p>Item no longer available.</p>
                    @endif
                    @if ($history)
                        <p>{{ $item['reason'] ?? 'No note recorded.' }}</p>
                        <p class="mf-thread-meta">{{ data_get($item, 'actor.username') ?: 'Moderator' }} · {{ substr($item['created_at'], 0, 10) }} @if ($report) · Report #{{ $report['id'] }} @endif</p>
                    @else
                        <p class="mf-thread-meta">Report #{{ $item['id'] }} · {{ data_get($item, 'reporter.username') ?: 'Reader' }} · {{ substr($item['created_at'], 0, 10) }}</p>
                        @if ($item['details'])<p class="mf-board-copy">{{ $item['details'] }}</p>@endif
                        @if ($view === 'open')
                            <form action="{{ route('moderation.review', $item['id']) }}" method="POST" class="mf-account-form mf-board-form">
                                <x-community-account />
                                <input type="hidden" name="target_type" value="{{ $type }}">
                                <input type="hidden" name="target_id" value="{{ $targetId }}">
                                @if (isset($target['content_revision']))<input type="hidden" name="content_revision" value="{{ $target['content_revision'] }}">@endif
                                <label>Decision
                                    <select name="action" required>
                                        <option value="">Choose a decision</option>
                                        <option value="dismiss">Dismiss report and leave unchanged</option>
                                        @if ($available)
                                            @if ($type !== 'placement' && ! $target['is_locked'])<option value="lock">Lock {{ $type }} to new replies</option>@endif
                                            <option value="remove">{{ $type === 'placement' ? 'Remove only this placement' : 'Remove '.$type.' from public view' }}</option>
                                        @endif
                                    </select>
                                </label>
                                <label>Review note<textarea name="reason" rows="2" required maxlength="2000"></textarea></label>
                                <p class="mf-search-hint">This closes the report. Other moderators can see your decision and note.</p>
                                <button type="submit" class="mf-button mf-primary">Apply decision</button>
                            </form>
                        @else
                            <p><strong>{{ ucfirst($view) }} by {{ data_get($item, 'reviewed_by.username') ?: 'Moderator' }}</strong> · {{ substr($item['reviewed_at'] ?? '', 0, 10) }}</p>
                            <p class="mf-board-copy">{{ $item['review_note'] }}</p>
                        @endif
                    @endif
                </article>
            @empty
                <p class="mf-board-card">{{ $history ? 'No actions recorded yet.' : 'No '.$view.' reports on this page.' }}</p>
            @endforelse
        </div>
        <x-community-pages :page="$page" :filters="['view' => $view]" />
    </main>
</x-search-layout>
