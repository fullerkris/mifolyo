@php
    $settings = $data['settings'];
    $active = array_merge(...$settings['layout']);
    $widgets = config('navigator.widgets');
@endphp
<div class="mf-dash-editor">
    <form method="POST" action="{{ route('navigators.layout', $id) }}" class="mf-board-stack" data-posting-form>
        <x-community-account />
        @method('PUT')
        <input type="hidden" name="revision" value="{{ $data['revision'] }}">
        <section class="mf-board-card">
            <h2>Arrange widgets</h2>
            <p class="mf-muted">Choose a column or hide a widget. Lower numbers appear first. On small screens the center column comes first, followed by left and right.</p>
            @foreach (array_unique([...$active, ...array_keys($widgets)]) as $key)
                @php
                    $lane = collect($settings['layout'])->search(fn ($items) => in_array($key, $items, true));
                    $position = $lane === false ? 1 : array_search($key, $settings['layout'][$lane], true) + 1;
                @endphp
                <div class="mf-widget-control">
                    <label for="column-{{ $key }}">{{ $widgets[$key] }}</label>
                    <select id="column-{{ $key }}" name="column[{{ $key }}]">
                        @foreach (['Left', 'Center', 'Right'] as $index => $column)
                            <option value="{{ $index }}" @selected($lane === $index)>{{ $column }}</option>
                        @endforeach
                        <option value="hidden" @selected($lane === false)>Hidden</option>
                    </select>
                    <label class="mf-sr-only" for="position-{{ $key }}">Position: {{ $widgets[$key] }}</label>
                    <select id="position-{{ $key }}" name="position[{{ $key }}]">
                        @for ($i = 1; $i <= count($widgets); $i++)<option @selected($i === $position)>{{ $i }}</option>@endfor
                    </select>
                </div>
            @endforeach
        </section>
        <section class="mf-board-card" id="interests">
            <h2>Interests & feed</h2>
            <p class="mf-muted">Following includes posts from any pin, sphere or tag below. These choices are private to {{ $workspace['name'] }}. Up to 24 per list.</p>
            <div class="mf-board-form mf-account-form">
                <label>Default feed
                    <select name="feed">
                        @foreach (config('navigator.feeds') as $key => $label)<option value="{{ $key }}" @selected($key === $settings['feed'])>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label>Recommendations in Explore
                    <select name="recommendations">
                        @foreach (['regular' => 'Regular', 'fewer' => 'Fewer', 'off' => 'Off'] as $key => $label)<option value="{{ $key }}" @selected($key === $settings['recommendations'])>{{ $label }}</option>@endforeach
                    </select>
                </label>
                @foreach (['pins' => ['Pinned communities', 'boards'], 'spheres' => ['Selected spheres', 'topics']] as $field => [$label, $choices])
                    <fieldset>
                        <legend>{{ $label }}</legend>
                        <div class="mf-sphere-choices mf-dash-choices">
                            @foreach (collect($data[$field])->concat($data[$choices])->unique('slug') as $choice)
                                <label><input type="checkbox" name="{{ $field }}[]" value="{{ $choice['slug'] }}" @checked(in_array($choice['slug'], $settings[$field], true))> {{ $choice['name'] }}</label>
                            @endforeach
                        </div>
                        <label>Other {{ $field === 'pins' ? 'community' : 'sphere' }} short names<input name="more_{{ $field }}" maxlength="3500" placeholder="Separate with commas"></label>
                    </fieldset>
                @endforeach
                <label>Followed tags<input name="tags" maxlength="1100" value="{{ implode(', ', $settings['tags']) }}" placeholder="#weather, #raspberrypi"></label>
                <label>Muted tags<input name="muted" maxlength="1100" value="{{ implode(', ', $settings['muted']) }}" placeholder="#spoilers"></label>
                <p class="mf-muted">Muted tags hide posts from all three feeds and popular tags here.</p>
            </div>
        </section>
        <button class="mf-button mf-primary" type="submit">Save dashboard</button>
    </form>
    <section class="mf-board-card">
        <h2>Switch layout</h2>
        <p>Replace the widget arrangement with a template. Interests, saved items, calendar and watches stay here.</p>
        <form class="mf-account-form mf-board-form" method="POST" action="{{ route('navigators.layout', $id) }}" data-posting-form>
            <x-community-account />
            @method('PUT')
            <input type="hidden" name="revision" value="{{ $data['revision'] }}">
            <label>Layout template
                <select name="template">
                    @foreach (config('navigator.templates') as $template)
                        <option value="{{ $template }}" @selected($template === $settings['template'])>{{ ucfirst($template) }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="mf-button mf-secondary">Apply template</button>
        </form>
    </section>
</div>
