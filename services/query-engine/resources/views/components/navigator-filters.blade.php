@props(['filters'])
@foreach (['q', 'scope', 'collection', 'review_status'] as $field)
    <input type="hidden" name="{{ $field }}" value="{{ $filters[$field] ?? '' }}">
@endforeach
@foreach (['domains', 'communities'] as $key)
    @if (!empty($filters[$key]))<input type="hidden" name="{{ $key }}" value="{{ implode(', ', $filters[$key]) }}">@endif
@endforeach
