@props(['fields', 'prefix'])
<label for="{{ $prefix }}-title">Title</label>
<input id="{{ $prefix }}-title" name="title" value="{{ $fields['title'] }}" maxlength="300" required>
<label for="{{ $prefix }}-collection">Collection <span class="mf-muted">(optional)</span></label>
<input id="{{ $prefix }}-collection" name="collection" value="{{ $fields['collection'] ?? '' }}" maxlength="80" placeholder="Choose or type a collection" list="collections-{{ $fields['navigator_id'] ?? $fields['destination'] ?? session('forum.navigator_id') }}">
<label for="{{ $prefix }}-status">Review status</label>
<select id="{{ $prefix }}-status" name="review_status">
    @foreach (config('navigator.statuses') as $key => $label)
        <option value="{{ $key }}" @selected(($fields['review_status'] ?? 'unread') === $key)>{{ $label }}</option>
    @endforeach
</select>
<label for="{{ $prefix }}-note">Private note <span class="mf-muted">(optional)</span></label>
<textarea id="{{ $prefix }}-note" name="note" rows="4" maxlength="5000" placeholder="What do you want to remember or check?">{{ $fields['note'] ?? '' }}</textarea>
