<x-search-layout :title="$workspace['name'].' — Navigator'" :home="true">
    @php
        $id = $workspace['id'];
    @endphp
    <main class="mf-page mf-boards mf-dash" id="main" tabindex="-1">
        <header class="mf-nav-heading">
            <div>
                <p class="mf-eyebrow">Private Navigator{{ isset($data['settings']) ? ' · '.ucfirst($data['settings']['template']) : '' }}</p>
                <h1>{{ $workspace['name'] }}</h1>
            </div>
            <div class="mf-board-actions">
                <details name="workspace" class="mf-switch">
                    <summary>Switch Navigator</summary>
                    <nav class="mf-nav-list" aria-label="Switch Navigator">
                        @foreach ($workspaces as $item)
                            <a href="{{ route('navigators.'.$tab, $item['id']) }}" @if ($id === $item['id']) aria-current="page" @endif>
                                <span>{{ $item['name'] }}</span><span aria-hidden="true">{{ $item['sources_count'] }}</span>
                            </a>
                        @endforeach
                    </nav>
                </details>
                <details name="workspace" class="mf-switch mf-research">
                    <summary>New Navigator</summary>
                    <div><x-navigator-create /></div>
                </details>
            </div>
        </header>
        <x-navigator-tabs :id="$id" :tab="$tab" />
        @switch($tab)
            @case('citations')
            @case('sharing')
                @include('components.research-references')
                @break
            @case('map')
                @include('components.research-map')
                @break
            @case('customize')
                @include('components.dashboard-settings')
                @break
            @case('calendar')
                @include('components.dashboard-calendar')
                @break
            @case('watches')
                @include('components.dashboard-watches')
                @break
            @default
                @php
                    $settings = $data['settings'];
                    $layout = $settings['layout'];
                    $presenter = new \App\Support\SearchResultPresenter('');
                @endphp
                @if (!array_filter($layout))
                    <section class="mf-empty-state">
                        <h2>Start with a blank dashboard</h2>
                        <p>Choose widgets for {{ $workspace['name'] }} or try a template.</p>
                        <a class="mf-button mf-primary" href="{{ route('navigators.customize', $id) }}">Add widgets</a>
                    </section>
                @else
                    <div class="mf-dash-grid">
                        @foreach ($layout as $index => $widgets)
                            @if ($widgets)
                                <div class="mf-board-stack mf-dash-lane-{{ $index }}">
                                    @foreach ($widgets as $widget)
                                        @include('components.dashboard-widget')
                                    @endforeach
                                </div>
                            @endif
                        @endforeach
                    </div>
                @endif
        @endswitch
    </main>
</x-search-layout>
