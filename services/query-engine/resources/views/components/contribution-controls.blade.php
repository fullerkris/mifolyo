@props(['thread', 'comment' => null])
@php
    $item = $comment ?? $thread;
    $actor = session('forum.user.id');
    $revision = $item['content_revision'] ?? null;
    $editable = is_int($actor) && $actor > 0 && $actor === data_get($item, 'author.id')
        && is_int($revision) && $revision > 0 && empty($thread['is_locked']) && empty($thread['is_removed'])
        && empty($item['is_locked']) && empty($item['is_removed']) && empty($item['author_deleted_at']);
    $feedback = session('contribution', []);
    $matched = is_int($actor) && ($feedback['actor'] ?? null) === $actor && ($feedback['thread'] ?? null) === $thread['id']
        && ($feedback['comment'] ?? null) === ($comment['id'] ?? null);
@endphp
@if ($matched)
    <p class="mf-form-error" role="alert">{{ $feedback['error'] }}</p>
@endif
@if ($editable)
    @php
        $label = $comment ? 'reply' : 'thread';
        $key = $label.'-'.$item['id'];
        $path = $comment ? route('threads.comments.change', [$thread['id'], $comment['id']]) : route('threads.change', $thread['id']);
        $context = \App\Support\SearchContext::parameters(request());
        $replyTo = filter_var(request('reply_to'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $editing = $matched && ! $feedback['delete'];
        $stale = $editing && ($feedback['revision'] ?? null) !== $revision;
        $draft = $editing && ! $stale ? ($feedback['draft'] ?? []) : [];
    @endphp
    <div class="mf-contribution">
        <details @if ($editing) open @endif>
            <summary class="mf-text-link">Edit {{ $label }}</summary>
            @if ($stale && ! empty($feedback['draft']))
                <p>Your unsaved text is below for comparison. The form shows the current version.</p>
                <blockquote class="mf-thread-body">{{ implode("\n", $feedback['draft']) }}</blockquote>
            @endif
            <form method="POST" action="{{ $path }}" class="mf-account-form">
                @csrf
                @method('PATCH')
                <input type="hidden" name="content_revision" value="{{ $revision }}">
                @if ($context)<input type="hidden" name="from" value="{{ $context['from'] }}">@endif
                @if ($replyTo !== false)<input type="hidden" name="reply_to" value="{{ $replyTo }}">@endif
                @unless ($comment)
                    <label for="{{ $key }}-title">Thread title</label>
                    <input id="{{ $key }}-title" name="title" maxlength="300" required value="{{ $draft['title'] ?? $item['title'] }}">
                @endunless
                <label for="{{ $key }}-body">{{ $comment ? 'Reply text' : 'Thread text' }}</label>
                <textarea id="{{ $key }}-body" name="body" rows="5" maxlength="{{ $comment ? 10000 : 50000 }}" @required($comment || ($item['content_type'] ?? '') === 'text')>{{ $draft['body'] ?? $item['body'] ?? '' }}</textarea>
                @unless ($comment)
                    <x-tag-field :id="$key.'-tags'" :value="$draft['tags'] ?? implode(', ', $item['tags'] ?? [])" />
                @endunless
                <button class="mf-button mf-primary" type="submit">Save {{ $label }}</button>
            </form>
        </details>
        <details @if ($matched && $feedback['delete']) open @endif>
            <summary class="mf-text-link">Delete {{ $label }}</summary>
            <form method="POST" action="{{ $path }}" class="mf-account-form">
                @csrf
                @method('DELETE')
                <input type="hidden" name="content_revision" value="{{ $revision }}">
                @if ($context)<input type="hidden" name="from" value="{{ $context['from'] }}">@endif
                @if ($replyTo !== false)<input type="hidden" name="reply_to" value="{{ $replyTo }}">@endif
                <p>Your text and name will be removed. Existing replies will stay visible. This cannot be undone.</p>
                <label class="mf-confirm-delete"><input type="checkbox" name="confirm_delete" value="1" required> Delete this {{ $label }} permanently</label>
                <button class="mf-button mf-danger" type="submit">Confirm deletion</button>
            </form>
        </details>
    </div>
@endif
