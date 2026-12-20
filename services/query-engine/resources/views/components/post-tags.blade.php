@props(['tags', 'community' => null])
@if ($tags)
    <div class="mf-post-tags">
        @foreach ($tags as $item)
            @php($tag = is_string($item) ? $item : ($item['tag'] ?? null))
            @if (is_string($tag) && preg_match(\App\Support\PostTags::PATTERN, $tag))
                <a class="mf-board-tag" href="{{ route('tags.show', ['tag' => $tag, 'community' => $community]) }}">#{{ $tag }}@if (isset($item['total']))<span>{{ number_format($item['total']) }}</span>@endif</a>
            @endif
        @endforeach
    </div>
@endif
