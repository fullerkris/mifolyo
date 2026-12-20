<x-search-layout title="Community help — MiFolyo" :home="true">
    <main id="main" class="mf-page mf-account-page" tabindex="-1">
        <section class="mf-empty-state mf-error-state" role="alert">
            <h1>{{ $status === 404 ? 'Item unavailable' : 'Check your community request' }}</h1>
            <p>{{ $message }}</p>
            @if ($draft)
                <div class="mf-account-form">
                    <label for="draft">Copy your draft before leaving this page</label>
                    <textarea id="draft" rows="6" readonly>{{ implode("\n\n", $draft) }}</textarea>
                </div>
            @endif
            <a class="mf-button mf-primary" href="{{ $status === 401 ? route('account.sign-in', ['return_to' => $back]) : $back }}">{{ $status === 401 ? 'Sign in' : 'Return to page' }}</a>
            <a class="mf-button mf-secondary" href="{{ route('communities.index') }}">All communities</a>
        </section>
    </main>
</x-search-layout>
