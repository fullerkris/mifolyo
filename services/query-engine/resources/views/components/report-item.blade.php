@props(['type', 'id' => null, 'thread' => null, 'board' => null, 'sphere' => null])
@if (session()->has('forum.user') && ($type !== 'placement' || count($board['placements'])))
    <details class="mf-report">
        <summary>Report {{ $type === 'placement' ? 'community' : ($type === 'post' ? 'discussion' : 'comment') }}</summary>
        <form method="POST" action="{{ route('reports.store') }}" class="mf-account-form mf-board-form">
            <x-community-account />
            <input type="hidden" name="reportable_type" value="{{ $type }}">
            @if ($type === 'placement')
                <input type="hidden" name="community" value="{{ $board['slug'] }}">
                <input type="hidden" name="reason" value="Incorrect sphere placement">
                <label>Incorrect sphere placement
                    <select name="reportable_id" required>
                        @foreach ($board['placements'] as $placement)
                            <option value="{{ $placement['id'] }}" @selected($sphere === $placement['sphere']['slug'])>{{ $placement['sphere']['name'] }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <input type="hidden" name="thread_id" value="{{ $thread }}">
                <input type="hidden" name="reportable_id" value="{{ $id }}">
                @if ($from = \App\Support\SearchContext::parameters(request()))<input type="hidden" name="from" value="{{ $from['from'] }}">@endif
                <label>Reason for reporting
                    <select name="reason" required>
                        <option value="">Choose a reason</option>
                        <option>Spam</option><option>Harassment</option><option>Misleading information</option><option>Off topic</option><option>Other</option>
                    </select>
                </label>
            @endif
            <label>{{ $type === 'placement' ? 'Why is this placement incorrect?' : 'Details (optional)' }}
                <textarea name="details" rows="3" maxlength="10000" @required($type === 'placement')></textarea>
            </label>
            <p class="mf-search-hint">Community moderators can see your username and report.</p>
            <button class="mf-button mf-secondary" type="submit">Send report</button>
        </form>
    </details>
@endif
