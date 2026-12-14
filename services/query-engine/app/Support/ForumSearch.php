<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;

class ForumSearch
{
    public const FILTERS = [
        'q' => ['nullable', 'string', 'max:500', 'not_regex:/\x00/'],
        'community' => ['nullable', 'string', 'regex:/\A[a-z0-9_-]{1,140}\z/'],
        'sphere' => ['nullable', 'string', 'regex:/\A[a-z0-9_-]{1,140}\z/'],
        'sort' => ['sometimes', 'in:relevance,new,hot,top'],
        'period' => ['nullable', 'in:day,week,month,year'],
        'following' => ['sometimes', 'in:1'],
        'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
    ];

    public static function url(string $path, array $query): ?string
    {
        if (preg_match('~\A/contributors/[a-z0-9_-]{3,40}\z~', $path)) {
            $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);

            return $page === false ? null : $path.($page > 1 ? '?page='.$page : '');
        }
        if ($path !== '/forum') {
            if (! str_starts_with($path, '/tags/') || ! preg_match(PostTags::PATTERN, rawurldecode(substr($path, 6)))) {
                return null;
            }
            $path = '/tags/'.rawurlencode(rawurldecode(substr($path, 6)));
        }
        $fields = Validator::make($query, self::FILTERS);
        if ($fields->fails() || ! mb_check_encoding($fields->validated(), 'UTF-8')) {
            return null;
        }
        $params = http_build_query($fields->validated(), '', '&', PHP_QUERY_RFC3986);

        return $path.($params === '' ? '' : '?'.$params);
    }

    public static function checkPage(array $page, ?int $viewer, int $number, ?array $communities = null): void
    {
        abort_unless(array_key_exists('viewer_id', $page) && $page['viewer_id'] === $viewer
            && ($page['current_page'] ?? null) === $number && is_int($page['last_page'] ?? null) && $page['last_page'] > 0
            && is_int($page['total'] ?? null) && $page['total'] >= 0 && is_array($page['data'] ?? null)
            && array_is_list($page['data']) && count($page['data']) <= min(12, $page['total']), 503);
        self::checkPosts($page['data'], $viewer, $communities);
    }

    public static function checkPosts(array $posts, ?int $viewer, ?array $communities = null): void
    {
        foreach ($posts as $post) {
            $board = $post['community'] ?? [];
            abort_unless(is_int($post['id'] ?? null) && $post['id'] > 0 && is_string($post['title'] ?? null)
                && is_string($post['body'] ?? '') && PostTags::valid($post['tags'] ?? null)
                && empty($post['is_removed']) && empty($post['author_deleted_at']) && empty($post['is_nsfw']) && empty($board['is_nsfw'])
                && is_bool($board['is_private'] ?? null) && (! $board['is_private'] || $viewer)
                && is_string($board['name'] ?? null) && is_string($board['slug'] ?? null)
                && preg_match('/\A[a-z0-9_-]{1,140}\z/', $board['slug'])
                && (! $communities || in_array($board['slug'], $communities, true))
                && is_int($post['score'] ?? null) && is_int($post['comment_count'] ?? null)
                && is_string($post['published_at'] ?? null) && in_array($post['content_type'] ?? null, ['link', 'text'], true)
                && (! isset($post['matching_comment_id']) || is_int($post['matching_comment_id'])), 503);
        }
    }
}
