<x-search-layout :title="$heading.' — MiFolyo'">
    <main id="main" class="mf-page" tabindex="-1">
        <x-search-return />
        <section class="mf-empty-state mf-error-state" role="alert">
            <x-search-icon name="chat" />
            <h1>{{ $heading }}</h1>
            <p>{{ $message }}</p>
            @if (request()->routeIs('threads.change', 'threads.comments.change'))
                <a class="mf-button mf-primary" href="{{ \App\Support\ThreadContext::url(request(), (int) request()->route('thread'), (int) request()->route('comment') ?: null) }}">Return to conversation</a>
            @elseif (request()->routeIs('threads.vote'))
                <a class="mf-button mf-primary" href="{{ \App\Support\ThreadContext::url(request(), (int) request()->route('thread'), request('votable_type') === 'comment' ? (filter_var(request('votable_id'), FILTER_VALIDATE_INT) ?: null) : null) }}">Return to conversation</a>
            @elseif (request()->is('onboarding'))
                @php($back = \App\Services\ForumApi::returnTo(request()->input('return_to')))
                <a class="mf-button mf-primary" href="{{ $status === 401 ? route('account.sign-in', ['return_to' => $back]) : $back }}">{{ $status === 401 ? 'Sign in' : 'Return to page' }}</a>
            @elseif ($status === 401)
                <a class="mf-button mf-primary" href="{{ route('account.sign-in', ['return_to' => request()->getRequestUri()]) }}">Sign in</a>
            @elseif (in_array($status, [429, 503]))
                @php($retryUrl = request()->routeIs('account.sign-in.submit', 'account.register.submit')
                    ? route(request()->routeIs('account.register.submit') ? 'account.register' : 'account.sign-in', ['return_to' => \App\Services\ForumApi::returnTo(request()->input('return_to'))])
                    : request()->fullUrl())
                <a class="mf-button mf-primary" href="{{ $retryUrl }}">Try again</a>
            @else
                <a class="mf-button mf-secondary" href="{{ route('home') }}">Back to search</a>
            @endif
        </section>
    </main>
</x-search-layout>
