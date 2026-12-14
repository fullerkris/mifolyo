@props(['workspaces', 'fields'])
@if ($workspaces)
    @php($destination = $fields['destination'] ?? (string) session('forum.navigator_id'))
    <label for="destination">Save in</label>
    <select id="destination" name="destination" required>
        <option value="" disabled @selected($destination !== 'new' && !in_array((int) $destination, array_column($workspaces, 'id'), true))>Choose a Navigator</option>
        @foreach ($workspaces as $item)
            <option value="{{ $item['id'] }}" @selected($destination === (string) $item['id'])>{{ $item['name'] }}</option>
        @endforeach
        <option value="new" @selected($destination === 'new')>+ Create a new Navigator</option>
    </select>
@else
    <input type="hidden" name="destination" value="new">
@endif
<label class="mf-new-name" for="new-name">New Navigator name</label>
<input class="mf-new-name" id="new-name" name="name" value="{{ $fields['name'] ?? '' }}" maxlength="80" placeholder="e.g. ARM Computing" @required(!$workspaces)>
