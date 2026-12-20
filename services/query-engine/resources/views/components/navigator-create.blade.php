<form method="POST" action="{{ route('navigators.store') }}" class="mf-account-form" data-posting-form autocomplete="off">
    @csrf
    <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
    <label for="create-name">Navigator name</label>
    <input id="create-name" name="name" maxlength="80" placeholder="e.g. ARM Computing" required>
    <label for="create-template">Dashboard template</label>
    <select id="create-template" name="template">
        @foreach (config('navigator.templates') as $template)
            <option value="{{ $template }}">{{ ucfirst($template) }}</option>
        @endforeach
    </select>
    <label class="mf-option"><input type="checkbox" name="copy_interests" value="1"> Start with my account interests</label>
    <p class="mf-muted">You can change this layout at any time. Blank starts without widgets or interests.</p>
    <button type="submit" class="mf-button mf-primary">Create Navigator</button>
</form>
