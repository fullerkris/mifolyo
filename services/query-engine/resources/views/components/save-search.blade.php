@props(['query', 'scope'])
@if (session()->has('forum.user') && trim($query) !== '')
    <form method="POST" action="{{ route('navigators.prepare-bookmark') }}" class="mf-save-query">
        @csrf
        <input type="hidden" name="user_id" value="{{ session('forum.user.id') }}">
        <input type="hidden" name="q" value="{{ $query }}">
        <input type="hidden" name="scope" value="{{ $scope }}">
        <button class="mf-button mf-secondary" type="submit"><x-search-icon name="bookmark" /> Save search</button>
    </form>
@endif
