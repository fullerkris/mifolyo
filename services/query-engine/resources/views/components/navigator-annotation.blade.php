@props(['source', 'entry' => null])
@php
    $prefix = $entry ? 'annotation-'.$entry['id'] : 'new-annotation-'.$source['id'];
    $ids = [$source['navigator_id'], $source['id']];
    $action = $entry ? route('navigators.annotations.manage', [...$ids, $entry['id']]) : route('navigators.annotations.store', $ids);
@endphp
<div @class(['mf-annotation' => $entry !== null])>
    @if ($entry)
        <p class="mf-muted">Accessed {{ $entry['accessed_on'] }}</p>
        @if ($entry['passage'] !== null)<blockquote><mark class="mf-result-match">{{ $entry['passage'] }}</mark></blockquote>@endif
        @if ($entry['commentary'] !== null)<p class="mf-annotation-text">{{ $entry['commentary'] }}</p>@endif
        @if ($entry['question'] !== null)
            <p class="mf-annotation-text"><strong>{{ $entry['resolved'] ? 'Resolved' : 'Open question' }}:</strong> {{ $entry['question'] }}</p>
        @endif
    @endif
    <details>
        <summary class="mf-text-link">{{ $entry ? 'Edit annotation' : 'Add annotation' }}</summary>
        <form method="POST" action="{{ $action }}" class="mf-account-form" data-posting-form autocomplete="off">
            @csrf
            @if ($entry)@method('PUT')@endif
            <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
            <input type="hidden" name="revision" value="{{ $source['revision'] }}">
            <p class="mf-muted">Add a quote, your interpretation, a question, or any combination.</p>
            <label for="{{ $prefix }}-passage">Highlighted passage</label>
            <textarea id="{{ $prefix }}-passage" name="passage" rows="3" maxlength="3000" placeholder="Paste the exact words from the source">{{ $entry['passage'] ?? '' }}</textarea>
            <label for="{{ $prefix }}-access">Date accessed</label>
            <input id="{{ $prefix }}-access" name="accessed_on" type="date" required value="{{ $entry['accessed_on'] ?? today()->toDateString() }}" @unless ($entry) data-research-today @endunless>
            <label for="{{ $prefix }}-commentary">My interpretation</label>
            <textarea id="{{ $prefix }}-commentary" name="commentary" rows="3" maxlength="5000">{{ $entry['commentary'] ?? '' }}</textarea>
            <label for="{{ $prefix }}-question">Research question</label>
            <textarea id="{{ $prefix }}-question" name="question" rows="2" maxlength="500">{{ $entry['question'] ?? '' }}</textarea>
            <label class="mf-confirm-delete"><input name="resolved" type="checkbox" value="1" @checked($entry['resolved'] ?? false)> Question resolved</label>
            <button type="submit" class="mf-button mf-primary">Save annotation</button>
        </form>
        @if ($entry)
            <details>
                <summary class="mf-text-link">Remove annotation</summary>
                <form method="POST" action="{{ $action }}" data-posting-form>
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                    <input type="hidden" name="revision" value="{{ $source['revision'] }}">
                    <button type="submit" class="mf-button mf-danger">Delete this annotation</button>
                </form>
            </details>
        @endif
    </details>
</div>
