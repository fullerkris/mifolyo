@props(['reference'])
<h3><a class="mf-text-link" rel="noreferrer nofollow" href="{{ $reference['source_url'] }}">{{ $reference['title'] }} <x-search-icon name="external" /></a></h3>
<p class="mf-muted"><bdi dir="ltr">{{ $reference['source_url'] }}</bdi></p>
<dl class="mf-ref-details">
    @foreach (\App\Support\Bibliography::FIELDS as $field => $label)
        @if ($field !== 'title' && isset($reference[$field]))
            <div><dt>{{ $label }}</dt><dd>{{ $reference[$field] }}</dd></div>
        @endif
    @endforeach
</dl>
