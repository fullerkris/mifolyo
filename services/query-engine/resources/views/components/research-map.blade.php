@php
    $nodes = $data['nodes'];
    $links = $data['links'];
    $focus = $data['focus'];
    $relations = \App\Services\ResearchGraph::RELATIONS;
    $labels = $relations + ['indexed' => 'links to'];
@endphp
<div class="mf-board-stack">
    <div class="mf-nav-heading">
        <div>
            <h2>Research map</h2>
            <p>{{ count($nodes) }} {{ Str::plural('item', count($nodes)) }} · {{ count($links) }} {{ Str::plural('connection', count($links)) }}</p>
        </div>
        <a class="mf-text-link" href="#connections">View as a list ↓</a>
    </div>
    @if (!$data['indexAvailable'])<p role="status">Indexed links are temporarily unavailable. Your own connections are shown below.</p>@endif
    @if ($nodes)
        <form class="mf-account-form mf-board-form" method="POST" action="{{ route('navigators.map', $id) }}">
            <x-community-account />
            <label>Focus on
                <select name="focus">
                    @foreach ($nodes as $key => $node)
                        <option value="{{ $key }}" @selected($key === $focus)>{{ $node['kind'] }} · {{ $node['label'] }}</option>
                    @endforeach
                </select>
            </label>
            <button class="mf-button mf-secondary">Explore item</button>
        </form>
        <section class="mf-research-graph" aria-label="Connections around the selected item">
            <div class="mf-board-card mf-map-focus">
                <p class="mf-eyebrow">{{ $nodes[$focus]['kind'] }}{{ !empty($nodes[$focus]['resolved']) ? ' · Resolved' : '' }}</p>
                <h3>{{ $nodes[$focus]['label'] }}</h3>
                @if (isset($nodes[$focus]['post_id']))
                    <a class="mf-text-link" href="{{ route('threads.show', $nodes[$focus]['post_id']) }}">Open discussion →</a>
                @else
                    <form method="POST" action="{{ route('navigators.show', $id) }}#saved-{{ $nodes[$focus]['source_id'] }}">
                        <x-community-account />
                        <button class="mf-text-link" name="page" value="{{ $nodes[$focus]['page'] }}">View source and notes →</button>
                    </form>
                @endif
            </div>
            @foreach (['origin' => 'Incoming', 'target' => 'Outgoing'] as $end => $direction)
                <form class="mf-map-side mf-map-{{ $end }}" action="{{ route('navigators.map', $id) }}" method="POST">
                    <x-community-account />
                    <h3>{{ $direction }}</h3>
                    @forelse (array_filter($links, fn ($edge) => $edge[$end === 'origin' ? 'target' : 'origin'] === $focus) as $edge)
                        @php($other = $nodes[$edge[$end]])
                        <button class="mf-board-card" name="focus" value="{{ $edge[$end] }}">
                            <span class="mf-eyebrow">{{ isset($edge['id']) ? 'Your link' : 'Web index' }} · {{ $labels[$edge['relation']] }} →</span>
                            <strong>{{ $other['kind'] }} · {{ $other['label'] }}</strong>
                            @if (!empty($edge['reason']))<span>{{ $edge['reason'] }}</span>@endif
                        </button>
                    @empty
                        <p class="mf-muted">No {{ strtolower($direction) }} connections.</p>
                    @endforelse
                </form>
            @endforeach
        </section>
        @if (count($nodes) > 1)
            <section class="mf-board-card">
                <h2>Connect two items</h2>
                <form class="mf-account-form mf-board-form" method="POST" action="{{ route('navigators.links.store', $id) }}">
                    <x-community-account />
                    @foreach (['origin' => 'From item', 'target' => 'To item'] as $field => $label)
                        <label>{{ $label }}
                            <select name="{{ $field }}" required>
                                <option value="">Choose an item</option>
                                @foreach ($nodes as $key => $node)
                                    <option value="{{ $key }}" @selected($field === 'origin' && $key === $focus)>{{ $node['kind'] }} · {{ $node['label'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        @if ($field === 'origin')
                            <label>Relationship
                                <select name="relation">
                                    @foreach ($relations as $key => $text)<option value="{{ $key }}">{{ $text }}</option>@endforeach
                                </select>
                            </label>
                        @endif
                    @endforeach
                    <label>Why these are connected (optional)<input name="reason" maxlength="500"></label>
                    <button class="mf-button mf-primary">Add connection</button>
                </form>
            </section>
        @endif
    @else
        <p class="mf-board-card">Save a source or discussion first. Notes, highlights and questions also become items you can connect.</p>
    @endif
    <section class="mf-board-card" id="connections">
        <h2>All connections</h2>
        <p class="mf-muted">The web index shows links between saved pages. Only you can add or remove your own connections here.</p>
        @forelse ($links as $edge)
            <article class="mf-message">
                <p class="mf-eyebrow">{{ isset($edge['id']) ? 'Added by you' : 'Web index' }}</p>
                <form method="POST" action="{{ route('navigators.map', $id) }}">
                    <x-community-account />
                    <button class="mf-text-link" name="focus" value="{{ $edge['origin'] }}">{{ $nodes[$edge['origin']]['kind'] }} · {{ $nodes[$edge['origin']]['label'] }}</button>
                    {{ $labels[$edge['relation']] }}
                    <button class="mf-text-link" name="focus" value="{{ $edge['target'] }}">{{ $nodes[$edge['target']]['kind'] }} · {{ $nodes[$edge['target']]['label'] }}</button>
                </form>
                @if (!empty($edge['reason']))<p>{{ $edge['reason'] }}</p>@endif
                @if (isset($edge['id']))
                    <form method="POST" action="{{ route('navigators.links.remove', [$id, $edge['id']]) }}">
                        <x-community-account />
                        @method('DELETE')
                        <button class="mf-text-link">Remove connection</button>
                    </form>
                @endif
            </article>
        @empty
            <p>No connections yet.</p>
        @endforelse
    </section>
</div>
