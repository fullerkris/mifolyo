@props(['prefix', 'sourceUrl' => ''])
@php
    $searchReturn = \App\Support\SearchContext::url(request()->input('from')) ?? \App\Support\SearchContext::url(request()->getRequestUri());
    $searchContext = $searchReturn ? ['from' => $searchReturn] : [];
@endphp
<section class="mf-thread-browser" data-thread-browser data-source-url="{{ $sourceUrl }}" data-search-return="{{ $searchReturn }}" data-threads-endpoint="{{ route('community.threads', [], false) }}" data-create-endpoint="{{ route('community.create', [], false) }}">
    <div class="mf-thread-toolbar">
        <h2>Conversations</h2>
        <label for="{{ $prefix }}-sort" data-thread-sort-label hidden>Sort <select id="{{ $prefix }}-sort" data-thread-sort><option value="top">Top</option><option value="new">Newest</option></select></label>
    </div>
    <div class="mf-thread-status" role="status" aria-live="polite" data-thread-status>Enable JavaScript to load community discussions.</div>
    <div class="mf-discussion-empty" data-thread-empty hidden>
        <p>What makes this source useful? Is there a claim worth checking? A specific question and a link to evidence are a good place to start.</p>
        <a class="mf-text-link" data-topic-browse href="{{ route('topics', $searchContext) }}">Explore discussions by topic →</a>
    </div>
    <button type="button" class="mf-button mf-secondary" data-thread-retry hidden>Try again</button>
    <div class="mf-thread-list" data-thread-list></div>
    <nav class="mf-thread-pagination" aria-label="Discussion pages" data-thread-pagination hidden>
        <button type="button" class="mf-button mf-secondary" data-thread-previous>Previous</button>
        <span data-thread-page></span>
        <button type="button" class="mf-button mf-secondary" data-thread-next>Next</button>
    </nav>
    <p class="mf-sign-in-prompt" data-thread-sign-in @if (session()->has('forum.user')) hidden @endif>
        <a class="mf-text-link" data-forum-sign-in href="{{ route('account.sign-in', ['return_to' => '/discussions?'.http_build_query(['url' => $sourceUrl] + $searchContext)]) }}">Sign in to start a thread</a>
        or <a class="mf-text-link" data-forum-register href="{{ route('account.register', ['return_to' => '/discussions?'.http_build_query(['url' => $sourceUrl] + $searchContext)]) }}">create an account</a>.
    </p>
    @if (session()->has('forum.user'))
    @php
        $draft = session('forum_thread_draft.source_url') === $sourceUrl && session('forum_thread_draft.actor') === session('forum.user.id') ? session('forum_thread_draft') : [];
        if (old('source_url') === $sourceUrl && (int) old('user_id', session('forum.user.id')) === session('forum.user.id')) {
            $draft = array_filter(old(), 'is_string');
        }
    @endphp
    <details class="mf-create-thread" @if ($draft || $errors->any()) open @endif>
        <summary>Start a thread</summary>
        <form method="POST" action="{{ route('community.create') }}" data-thread-create>
            <x-community-account />
            @if ($searchReturn)<input type="hidden" name="from" value="{{ $searchReturn }}">@endif
            <input type="hidden" name="source_url" value="{{ $sourceUrl }}">
            <p>Attach your question or perspective to this source.</p>
            <label for="{{ $prefix }}-topic">Discussion topic</label>
            <select id="{{ $prefix }}-topic" name="community_slug">
                @foreach (config('topics') as $slug => $name)<option value="{{ $slug }}" @selected(($draft['community_slug'] ?? config('services.forum.default_community_slug')) === $slug)>{{ $name }}</option>@endforeach
                <option value="custom" @selected(($draft['community_slug'] ?? null) === 'custom')>Another community</option>
            </select>
            <div data-custom-board>
                <label for="{{ $prefix }}-board">Community short name <span>for Another community</span></label>
                <input id="{{ $prefix }}-board" name="board" maxlength="140" placeholder="e.g. raspberry-pi" value="{{ $draft['board'] ?? '' }}">
            </div>
            <label for="{{ $prefix }}-title">Discussion title</label>
            <input id="{{ $prefix }}-title" name="title" type="text" maxlength="300" placeholder="What should people discuss?" value="{{ $draft['title'] ?? '' }}" required>
            <label for="{{ $prefix }}-body">Body <span>optional</span></label>
            <textarea id="{{ $prefix }}-body" name="body" rows="4" maxlength="50000" placeholder="Add context, evidence, or a question.">{{ $draft['body'] ?? '' }}</textarea>
            <x-tag-field :id="$prefix.'-tags'" :value="$draft['tags'] ?? ''" />
            <button type="submit" class="mf-button mf-primary">Start thread</button>
            <p data-create-status role="status" aria-live="polite"></p>
            @if ($errors->any())<div class="mf-form-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        </form>
    </details>
    @endif
    <p class="mf-thread-guidelines"><a class="mf-text-link" data-thread-guidelines href="{{ route('guidelines', ['return_to' => \App\Services\ForumApi::returnTo(request()->getRequestUri())]) }}">Community guidelines</a> · Be specific, cite evidence, and critique ideas rather than people.</p>
</section>
