<x-search-layout title="Research Navigator — MiFolyo" :home="true">
    <main id="main" class="mf-page mf-account-page" tabindex="-1">
        <section class="mf-empty-state mf-error-state" role="alert">
            <h1>Research Navigator</h1>
            <p>{{ $message }}</p>
            @if ($draft !== null)
                <div class="mf-account-form">
                    <label for="draft">Copy your note or annotation before leaving this page</label>
                    <textarea id="draft" rows="5" readonly>{{ $draft }}</textarea>
                </div>
            @endif
            @if ($draft !== null && request()->route('navigator'))
                <a class="mf-button mf-primary" href="{{ route('navigators.show', request()->route('navigator')) }}">Open latest version</a>
            @else
                <a class="mf-button mf-primary" href="{{ route('navigators.index') }}">{{ $status === 401 ? 'Sign in' : 'Open Navigators' }}</a>
            @endif
        </section>
    </main>
</x-search-layout>
