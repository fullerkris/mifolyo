@php
    $sharing = $tab === 'sharing';
    $style = $filters['style'] ?? 'apa';
    $reviewed = array_filter($data['sources'], fn ($source) => $source['reviewed']);
    $styles = \App\Support\Bibliography::STYLES;
@endphp
<div class="mf-dash-editor mf-reference-desk">
    <section class="mf-board-stack">
        <div class="mf-board-card">
            <h2>{{ $sharing ? 'Share reviewed references' : 'Build a bibliography' }}</h2>
            @if ($sharing)
                <p>Choose references, then check the exact details and audience before sharing. Your notes, searches, discussions, maps and subscriptions stay private.</p>
                <a class="mf-text-link" href="{{ route('libraries.index') }}">Research libraries and invitations →</a>
            @else
                <p>Check each source before export. Suggestions come from the saved title and URL. Leave unknown details blank. Style previews are drafts for web references.</p>
            @endif
            <form method="POST" action="{{ route('navigators.'.$tab, $id) }}" class="mf-account-form mf-board-form">
                <x-community-account />
                <div class="mf-ref-fields">
                    <label>Collection
                        <select name="collection">
                            <option value="">All collections</option>
                            @foreach ($workspace['collections'] ?? [] as $collection)
                                <option @selected(($filters['collection'] ?? null) === $collection)>{{ $collection }}</option>
                            @endforeach
                        </select>
                    </label>
                    @unless ($sharing)
                        <label>Bibliography style
                            <select name="style">
                                @foreach ($styles as $value => $label)<option value="{{ $value }}" @selected($style === $value)>{{ $label }}</option>@endforeach
                            </select>
                        </label>
                    @endunless
                </div>
                <button class="mf-button mf-secondary">Apply filters</button>
            </form>
        </div>
        @forelse ($data['sources'] as $item)
            @php
                $ref = $item['reference'];
                $source = $item['id'];
            @endphp
            <article class="mf-board-card mf-reference" id="citation-{{ $source }}">
                <div class="mf-nav-heading">
                    <p class="mf-eyebrow">{{ $item['reviewed'] ? 'Reviewed' : 'Needs review' }}{{ isset($item['collection']) ? ' · '.$item['collection'] : '' }}</p>
                    @if ($item['reviewed'])
                        <label><input type="checkbox" form="reference-action" name="sources[]" value="{{ $source }}" @checked(!$sharing)> Include <span class="mf-sr-only">{{ $ref['title'] }}</span></label>
                    @endif
                </div>
                <h3><a href="{{ $ref['source_url'] }}" rel="noreferrer">{{ $ref['title'] }} <x-search-icon name="external" /></a></h3>
                @if ($item['reviewed'])
                    <p class="mf-reference-line">{{ \App\Support\Bibliography::line($ref, $style) }}</p>
                @endif
                <p class="mf-muted">Author: {{ $ref['authors'] ?? 'Unknown' }} · Published: {{ $ref['published'] ?? 'Unknown' }}</p>
                @if ($sharing)
                    <a class="mf-text-link" href="{{ route('navigators.citations', $id) }}#citation-{{ $source }}">Review citation →</a>
                @else
                    <details>
                        <summary>{{ $item['reviewed'] ? 'Edit citation' : 'Review citation' }}</summary>
                        <form method="POST" action="{{ route('navigators.citation', [$id, $source]) }}" class="mf-account-form mf-board-form" autocomplete="off">
                            <x-community-account />
                            @method('PUT')
                            <input type="hidden" name="revision" value="{{ $item['revision'] }}">
                            <p class="mf-muted">{{ $ref['source_url'] }}</p>
                            <label>Citation title<input name="title" required maxlength="300" value="{{ $ref['title'] }}"></label>
                            <label>Authors<input name="authors" maxlength="500" value="{{ $ref['authors'] ?? '' }}" placeholder="Family, Given; Organization"></label>
                            <div class="mf-ref-fields">
                                <label>Website or publisher<input name="publisher" maxlength="200" value="{{ $ref['publisher'] ?? '' }}"></label>
                                <label>Publication date<input name="published" maxlength="10" value="{{ $ref['published'] ?? '' }}" placeholder="YYYY or YYYY-MM-DD"></label>
                                <label>DOI<input name="doi" maxlength="255" value="{{ $ref['doi'] ?? '' }}" placeholder="10.1000/example"></label>
                                <label>ISBN<input name="isbn" maxlength="24" value="{{ $ref['isbn'] ?? '' }}" placeholder="ISBN-10 or ISBN-13"></label>
                                <label>Date accessed<input type="date" name="accessed" value="{{ $ref['accessed'] ?? '' }}"></label>
                            </div>
                            <button class="mf-button mf-primary">Save reviewed citation</button>
                        </form>
                        @if ($item['reviewed'])
                            <form method="POST" action="{{ route('navigators.citation', [$id, $source]) }}">
                                <x-community-account />
                                @method('DELETE')
                                <input type="hidden" name="revision" value="{{ $item['revision'] }}">
                                <button class="mf-text-link">Reset citation</button>
                            </form>
                        @endif
                    </details>
                @endif
            </article>
        @empty
            <p class="mf-board-card">No saved sources here yet. Save a web result to this Navigator to get started.</p>
        @endforelse
    </section>
    <aside class="mf-board-card">
        <h2>{{ $sharing ? 'Destination' : 'Export references' }}</h2>
        <p>{{ count($reviewed) }} of {{ count($data['sources']) }} reviewed</p>
        @if ($reviewed)
            <form id="reference-action" method="POST" action="{{ route($sharing ? 'navigators.share' : 'navigators.export', $id) }}" class="mf-account-form mf-board-form" autocomplete="off">
                <x-community-account />
                @if ($sharing)
                    <label>Share with
                        <select name="destination">
                            <option value="invite">New · Invitation only</option>
                            @foreach ($data['boards'] as $board)
                                <option value="community:{{ $board['id'] }}">New · {{ $board['name'] }} members</option>
                            @endforeach
                            <option value="public">New · Public and copyable</option>
                            @foreach ($data['libraries'] as $book)
                                @if ($book['mine'] || $book['audience'] !== 'public')
                                    <option value="library:{{ $book['id'] }}">{{ $book['mine'] ? 'Add to' : 'Suggest for' }} {{ $book['title'] }} · {{ $book['owner'] }}</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    <label>New library title<input name="title" maxlength="120" placeholder="For new libraries only"></label>
                    <p class="mf-muted">Select up to 100 references. The owner reviews suggestions before they appear.</p>
                    <button class="mf-button mf-primary">Preview sharing</button>
                @else
                    <input type="hidden" name="style" value="{{ $style }}">
                    <label>File format
                        <select name="format">
                            <option value="md">Markdown · Obsidian</option>
                            <option value="txt">{{ $styles[$style] }} · Plain text</option>
                            <option value="bib">BibTeX</option>
                            <option value="ris">RIS · Zotero</option>
                        </select>
                    </label>
                    <p class="mf-muted">Up to 500 checked references. Markdown and text use the selected style. Import RIS into Zotero or open Markdown in your vault.</p>
                    <button class="mf-button mf-primary">Download selection</button>
                @endif
            </form>
        @else
            <p>Review a citation to enable {{ $sharing ? 'sharing' : 'downloads' }}.</p>
        @endif
    </aside>
</div>
