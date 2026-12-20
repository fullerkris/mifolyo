<x-search-layout title="Save to Navigator — MiFolyo" :home="true">
    <main id="main" class="mf-page mf-account-page mf-research" tabindex="-1">
        @if ($from)<a class="mf-text-link mf-back-link" href="{{ $from }}#mf-return">← Back to results</a>@endif
        <section class="mf-account-card">
            <p class="mf-eyebrow">Private research</p>
            <h1>Save to Navigator</h1>
            <p class="mf-account-intro">Only you can see this source and note in your Navigator. Saving won’t post a discussion.</p>
            <a href="{{ $fields['source_url'] }}" class="mf-source-link" rel="noreferrer"><bdi dir="ltr">{{ $fields['source_url'] }}</bdi></a>
            @if ($error)
                <p class="mf-form-error" role="alert">{{ $error }}</p>
                @if ($existing)<a href="{{ route('navigators.show', $existing) }}" class="mf-text-link">Open that Navigator →</a>@endif
            @endif
            <form method="POST" action="{{ route('navigators.save') }}" class="mf-account-form mf-nav-save" autocomplete="off" data-posting-form>
                @csrf
                <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                <input type="hidden" name="source_url" value="{{ $fields['source_url'] }}">
                <input type="hidden" name="from" value="{{ $from }}">
                <x-navigator-destination :workspaces="$workspaces" :fields="$fields" />
                @foreach ($workspaces as $item)
                    <datalist id="collections-{{ $item['id'] }}">
                        @foreach ($item['collections'] ?? [] as $name)<option value="{{ $name }}"></option>@endforeach
                    </datalist>
                @endforeach
                <x-navigator-fields :fields="$fields" prefix="save" />
                <details class="mf-highlight-picker" @if (isset($fields['passage'])) open @endif>
                    <summary class="mf-text-link">Add a highlight</summary>
                    @if (isset($fields['excerpt']))
                        <p class="mf-muted">Select words from this indexed excerpt or paste a passage below.</p>
                        <blockquote data-nav-excerpt>{{ $fields['excerpt'] }}</blockquote>
                        <button type="button" class="mf-button mf-secondary" data-use-selection hidden>Use selected text</button>
                    @endif
                    <label for="first-passage">Highlighted passage</label>
                    <textarea id="first-passage" name="passage" rows="3" maxlength="3000">{{ $fields['passage'] ?? '' }}</textarea>
                    <label for="first-access">Date accessed</label>
                    <input id="first-access" name="accessed_on" type="date" value="{{ $fields['accessed_on'] ?? today()->toDateString() }}" @unless (isset($fields['accessed_on'])) data-research-today @endunless>
                </details>
                <label class="mf-option"><input type="checkbox" name="watch" value="1" @checked(!empty($fields['watch']))> Watch this URL for new discussions</label>
                <p class="mf-muted">Optional. Watches are managed separately from saved pages.</p>
                <button type="submit" class="mf-button mf-primary"><x-search-icon name="bookmark" /> Save source</button>
            </form>
        </section>
    </main>
</x-search-layout>
