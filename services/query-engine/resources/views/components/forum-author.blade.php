@props(['author' => null, 'link' => false])
@php
    $username = is_array($author) && is_string($author['username'] ?? null) ? trim($author['username']) : '';
    $authorLevel = $username !== '' && is_int($author['level'] ?? null) && $author['level'] > 0 ? $author['level'] : null;
@endphp
@if ($link && preg_match('/\A[a-z0-9_-]{3,40}\z/', $username))
    <a class="mf-author-name mf-text-link" href="{{ route('contributors.show', $username) }}">{{ $username }}</a>
@else
    <span class="mf-author-name">{{ $username !== '' ? $username : 'Community member' }}</span>
@endif
@if ($authorLevel !== null) <span class="mf-author-level">Level {{ $authorLevel }}</span>@endif
