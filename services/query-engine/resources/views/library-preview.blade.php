<x-search-layout title="Preview sharing — MiFolyo" :home="true">
    <main id="main" class="mf-page mf-boards mf-agenda mf-board-stack" tabindex="-1">
        <a class="mf-text-link" href="{{ route('navigators.sharing', $navigator) }}">← Change selection</a>
        <div>
            <p class="mf-eyebrow">Private preview · {{ count($result['references']) }} {{ Str::plural('reference', count($result['references'])) }}</p>
            <h1>{{ $book['title'] }}</h1>
        </div>
        <div class="mf-board-card">
            <h2>Who can see this?</h2>
            <p>Library owner: {{ $book['owner'] }}</p>
            @if ($book['audience'] === 'public')
                <p>Anyone can read these references and copy them to a private Navigator. Copies survive if you remove this library.</p>
            @elseif ($book['audience'] === 'community')
                <p>Only current members of {{ $book['community']['name'] }}.</p>
            @else
                <p>Only the owner and readers who accept an invitation.</p>
            @endif
            @unless ($book['mine'])<p>The owner reviews your suggestions before other readers see them.</p>@endunless
            <p>Check the full URLs and citation fields below. This is a snapshot: later edits or removal from your private Navigator do not change this library.</p>
        </div>
        @foreach ($result['references'] as $reference)
            <article class="mf-board-card"><x-library-reference :reference="$reference" /></article>
        @endforeach
        <form class="mf-board-actions" method="POST" action="{{ route('navigators.share', $navigator) }}">
            <x-community-account />
            @method('PUT')
            <input type="hidden" name="destination" value="{{ $input['destination'] }}">
            <input type="hidden" name="title" value="{{ $input['title'] ?? '' }}">
            <input type="hidden" name="preview" value="{{ $result['preview'] }}">
            @foreach ($input['sources'] as $source)<input type="hidden" name="sources[]" value="{{ $source }}">@endforeach
            <button class="mf-button mf-primary">{{ !$book['mine'] ? 'Submit suggestions' : ($book['audience'] === 'public' ? 'Publish publicly' : 'Share references') }}</button>
            <a class="mf-text-link" href="{{ route('navigators.sharing', $navigator) }}">Cancel</a>
        </form>
    </main>
</x-search-layout>
