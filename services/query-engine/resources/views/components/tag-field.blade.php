@props(['id', 'value' => ''])
<label for="{{ $id }}">Tags (optional)</label>
<input id="{{ $id }}" name="tags" value="{{ $value }}" maxlength="400" placeholder="#weather, #raspberrypi" aria-describedby="{{ $id }}-hint">
<p id="{{ $id }}-hint" class="mf-muted">Up to 8 tags, separated by spaces or commas. Use letters, numbers, hyphens or underscores.</p>
