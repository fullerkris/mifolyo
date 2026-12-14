<x-search-layout title="Research Navigator — MiFolyo" :home="true">
    <main id="main" class="mf-page mf-research {{ $workspace ? '' : 'mf-account-page' }}" tabindex="-1">
        @if (!$workspace)
            <section class="mf-account-card">
                <p class="mf-eyebrow">Private workspace</p>
                <h1>Research Navigator</h1>
                <p class="mf-account-intro">Give each project its own dashboard, community feed and calendar. Save web pages, add private notes and search just this project.</p>
                <p class="mf-account-intro">You can save the same page in several Navigators with a different note in each.</p>
                <x-navigator-create />
            </section>
        @else
            @if (session('navigator_return'))
                <a class="mf-text-link mf-back-link" href="{{ session('navigator_return') }}#mf-return">← Back to results</a>
            @endif
            <div class="mf-nav-grid">
                <aside>
                    <h2 class="mf-eyebrow">My Navigators</h2>
                    <nav aria-label="Switch Navigator" class="mf-nav-list">
                        @foreach ($workspaces as $item)
                            <a href="{{ route('navigators.show', $item['id']) }}" @if ($workspace['id'] === $item['id']) aria-current="page" @endif>
                                <span>{{ $item['name'] }}</span>
                                <span aria-hidden="true">{{ $item['sources_count'] }}</span>
                            </a>
                        @endforeach
                    </nav>
                    <details class="mf-nav-new">
                        <summary class="mf-text-link">New Navigator</summary>
                        <x-navigator-create />
                    </details>
                    <x-navigator-bookmarks :workspace="$workspace" :results="$results" />
                </aside>
                <section aria-labelledby="workspace-title">
                    <div class="mf-nav-heading">
                        <div>
                            <p class="mf-eyebrow">Research Navigator · Private</p>
                            <h1 id="workspace-title">{{ $workspace['name'] }}</h1>
                        </div>
                        <a class="mf-button mf-secondary" href="{{ route('home') }}"><x-search-icon /> Search the web</a>
                    </div>
                    <x-navigator-tabs :id="$workspace['id']" tab="show" />
                    <details class="mf-nav-manage">
                        <summary class="mf-text-link">Manage Navigator</summary>
                        <form method="POST" action="{{ route('navigators.manage', $workspace['id']) }}" class="mf-account-form" data-posting-form autocomplete="off">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                            <label for="rename">Navigator name</label>
                            <input id="rename" name="name" value="{{ $workspace['name'] }}" maxlength="80" required>
                            <button class="mf-button mf-secondary" type="submit">Rename Navigator</button>
                        </form>
                        @if ($workspace['sources_count'] === 0 && !$results['searches'] && !$results['discussions'] && empty($workspace['calendar_entries_exists']) && empty($workspace['watches_exists']))
                            <form method="POST" action="{{ route('navigators.manage', $workspace['id']) }}" data-posting-form>
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                                <button class="mf-button mf-danger" type="submit">Delete empty Navigator</button>
                            </form>
                        @else
                            <p class="mf-muted">Remove saved sources, searches, discussion bookmarks, calendar selections and watches before deleting this Navigator.</p>
                        @endif
                    </details>
                    @php
                        $current = route('navigators.show', $workspace['id']);
                        $collections = $workspace['collections'] ?? [];
                        $library = !in_array($filters['scope'], ['indexed', 'communities'], true);
                        $filtered = ($filters['q'] ?? '') !== '' || $filters['scope'] !== 'all' || isset($filters['review_status']) || isset($filters['collection']);
                    @endphp
                    <datalist id="collections-{{ $workspace['id'] }}">
                        @foreach ($collections as $collection)<option value="{{ $collection }}"></option>@endforeach
                    </datalist>
                    <form method="POST" action="{{ $current }}" class="mf-nav-search" role="search" aria-label="Search this Navigator" autocomplete="off">
                        @csrf
                        <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                        <label for="research-query" class="mf-sr-only">Search this Navigator</label>
                        <input type="search" id="research-query" name="q" value="{{ $filters['q'] }}" maxlength="200" placeholder="Search this Navigator" enterkeyhint="search">
                        <label for="research-scope" class="mf-sr-only">Search scope</label>
                        <select id="research-scope" name="scope">
                            @foreach (config('navigator.scopes') as $key => $label)
                                <option value="{{ $key }}" @selected($filters['scope'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <button class="mf-button mf-primary" type="submit"><x-search-icon /> Search</button>
                        <div class="mf-nav-filters">
                            <label for="filter-collection" class="mf-sr-only">Filter by collection</label>
                            <select id="filter-collection" name="collection">
                                <option value="">All collections</option>
                                @if (isset($filters['collection']) && !in_array($filters['collection'], $collections, true))
                                    <option selected value="{{ $filters['collection'] }}">{{ $filters['collection'] }} (empty)</option>
                                @endif
                                @foreach ($collections as $collection)
                                    <option value="{{ $collection }}" @selected($filters['collection'] === $collection)>{{ $collection }}</option>
                                @endforeach
                            </select>
                            <label for="filter-status" class="mf-sr-only">Filter by status</label>
                            <select id="filter-status" name="review_status">
                                <option value="">All statuses</option>
                                @foreach (config('navigator.statuses') as $key => $label)
                                    <option value="{{ $key }}" @selected($filters['review_status'] === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <details class="mf-nav-restrictions" @if (!$library || $filters['scope'] === 'combined') open @endif>
                            <summary class="mf-text-link">Limit sites or communities</summary>
                            <div class="mf-nav-filters">
                                <label>Web domains
                                    <input name="domains" maxlength="2048" value="{{ implode(', ', $filters['domains'] ?? []) }}" placeholder="mozilla.org, laravel.com">
                                </label>
                                <label>Community short names
                                    <input name="communities" maxlength="1200" value="{{ implode(', ', $filters['communities'] ?? []) }}" placeholder="raspberry-pi, science">
                                </label>
                            </div>
                            <p class="mf-muted">Choose Indexed web, Communities or Research + forum + web above. Separate up to 8 names with commas. Domains include subdomains. Blank means all sites or all accessible communities.</p>
                        </details>
                    </form>
                    <p class="mf-muted">All research searches this Navigator’s saved pages, quotes and notes. Collection and status apply to saved sources only.</p>
                    @if ($filtered)
                        <details class="mf-nav-save-search">
                            <summary class="mf-text-link">Save search</summary>
                            <form method="POST" action="{{ route('navigators.searches.store') }}" class="mf-account-form" data-posting-form autocomplete="off">
                                @csrf
                                <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                                <input type="hidden" name="destination" value="{{ $workspace['id'] }}">
                                <x-navigator-filters :filters="$filters" />
                                <label for="search-label">Search name</label>
                                <input id="search-label" name="label" maxlength="80" required placeholder="e.g. Unverified benchmarks">
                                <button type="submit" class="mf-button mf-secondary">Save this search</button>
                            </form>
                        </details>
                    @endif
                    @if ($library)
                    <div class="mf-nav-count">
                        <p>{{ number_format($results['total']) }} {{ $results['total'] === 1 ? 'source' : 'sources' }} · Recently updated</p>
                        @if ($filtered || $results['page'] > 1)<a class="mf-text-link" href="{{ $current }}">Show all sources</a>@endif
                    </div>
                    @if ($results['sources'])
                        <ul class="mf-results-list">
                            @foreach ($results['sources'] as $source)
                                <x-navigator-source :source="$source" />
                            @endforeach
                        </ul>
                    @elseif ($filtered || $results['page'] > 1)
                        <div class="mf-empty-state">
                            <h2>No matching sources</h2>
                            <p>Try another phrase or switch your search scope.</p>
                        </div>
                    @else
                        <div class="mf-empty-state">
                            <x-search-icon name="bookmark" />
                            <h2>Save your first source</h2>
                            <p>Choose <strong>Save to Navigator</strong> on a web result, then select <strong>{{ $workspace['name'] }}</strong> and add a note.</p>
                        </div>
                    @endif
                    @endif
                    @if ($web || isset($results['forum']))
                        @include('components.navigator-discovery')
                    @endif
                    @if ($results['last_page'] > 1 || $results['page'] > 1)
                        <form method="POST" action="{{ $current }}" class="mf-pagination" aria-label="Navigator results pages">
                            @csrf
                            <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
                            <x-navigator-filters :filters="$filters" />
                            @if ($results['page'] > 1)<button class="mf-button mf-secondary" name="page" value="{{ $results['page'] - 1 }}">Previous</button>@endif
                            <span>Page {{ $results['page'] }} of {{ $results['last_page'] }}</span>
                            @if ($results['page'] < $results['last_page'])<button class="mf-button mf-secondary" name="page" value="{{ $results['page'] + 1 }}">Next</button>@endif
                        </form>
                    @endif
                </section>
            </div>
        @endif
    </main>
</x-search-layout>
