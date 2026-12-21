@props(['layout', 'widgets', 'required' => []])
@foreach (array_unique([...array_merge(...$layout), ...array_keys($widgets)]) as $key)
    @php
        $lane = collect($layout)->search(fn ($items) => in_array($key, $items, true));
        $position = $lane === false ? 1 : array_search($key, $layout[$lane], true) + 1;
    @endphp
    <div class="mf-widget-control">
        <label for="column-{{ $key }}">{{ $widgets[$key] }}</label>
        <select id="column-{{ $key }}" name="column[{{ $key }}]">
            @foreach (['Left', 'Center', 'Right'] as $index => $column)
                <option value="{{ $index }}" @selected($lane === $index)>{{ $column }}</option>
            @endforeach
            @unless (in_array($key, $required, true))<option value="hidden" @selected($lane === false)>Hidden</option>@endunless
        </select>
        <label class="mf-sr-only" for="position-{{ $key }}">Position: {{ $widgets[$key] }}</label>
        <select id="position-{{ $key }}" name="position[{{ $key }}]">
            @for ($i = 1; $i <= count($widgets); $i++)<option @selected($i === $position)>{{ $i }}</option>@endfor
        </select>
    </div>
@endforeach
