@php
    $discussion = isset($fields['post_id']);
    $privateScope = $discussion ? null : config('navigator.scopes.'.$fields['scope']);
    $description = $discussion ? $fields['title'] : ($privateScope ?? config('navigator.external.'.$fields['scope'].'.label'));
@endphp
<x-search-layout title="Save to Navigator — MiFolyo" :home="true">
    <main id="main" class="mf-page mf-account-page mf-research" tabindex="-1">
        <section class="mf-account-card">
            <p class="mf-eyebrow">Private research</p>
            <h1>{{ $discussion ? 'Save discussion' : 'Save search' }}</h1>
            <p class="mf-account-intro">{{ $description }}@if (isset($fields['q'])) · {{ $fields['q'] }}@endif</p>
            @if (isset($fields['collection']))<p class="mf-muted">Collection: {{ $fields['collection'] }}</p>@endif
            @if (!empty($fields['domains']))<p class="mf-muted">Sites: {{ implode(', ', $fields['domains']) }}</p>@endif
            @if (!empty($fields['communities']))<p class="mf-muted">Communities: {{ implode(', ', $fields['communities']) }}</p>@endif
            @if (isset($fields['review_status']))<p class="mf-muted">Status: {{ config('navigator.statuses.'.$fields['review_status']) }}</p>@endif
            <p class="mf-muted">{{ $discussion ? 'You’ll need access to the discussion to read it later.' : 'Run this search again from your Navigator. Saving doesn’t turn on alerts.' }}</p>
            @if ($error)<p class="mf-form-error" role="alert">{{ $error }}</p>@endif
            <form method="POST" class="mf-account-form mf-nav-save" action="{{ route($discussion ? 'navigators.discussions.store' : 'navigators.searches.store') }}" data-posting-form autocomplete="off">
                @csrf
                <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                <x-navigator-destination :workspaces="$workspaces" :fields="$fields" />
                @if ($discussion)
                    <input type="hidden" name="post_id" value="{{ $fields['post_id'] }}">
                @else
                    @if ($privateScope)
                        <x-navigator-filters :filters="$fields" />
                    @else
                        <input type="hidden" name="q" value="{{ $fields['q'] }}">
                        <input type="hidden" name="scope" value="{{ $fields['scope'] }}">
                    @endif
                    <label for="search-label">Search name</label>
                    <input name="label" id="search-label" value="{{ $fields['label'] ?? mb_substr($fields['q'] ?? '', 0, 80) }}" required maxlength="80">
                @endif
                <button type="submit" class="mf-button mf-primary">Save to Navigator</button>
            </form>
        </section>
    </main>
</x-search-layout>
