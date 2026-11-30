@props(['selected' => []])
@php($selection = old('interests', $selected))
<fieldset class="mf-interest-picker" aria-describedby="interests-help">
    <legend>Your interests <span>optional</span></legend>
    <p id="interests-help">Choose 1–3 topics for discussion suggestions. Leave all unchecked to skip or clear your interests. You can change them in your account.</p>
    <div class="mf-interest-options">
        @foreach (config('topics') as $slug => $name)
            <label><input type="checkbox" name="interests[]" value="{{ $slug }}" @checked(is_array($selection) && in_array($slug, $selection, true))> {{ $name }}</label>
        @endforeach
    </div>
</fieldset>
