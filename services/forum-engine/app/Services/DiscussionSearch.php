<?php

namespace App\Services;

use App\Models\Comment;
use App\Models\Post;
use App\Models\PostTag;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DiscussionSearch
{
    public function __construct(private FeedService $feeds) {}

    public function visible(?User $viewer): Builder
    {
        return Post::visibleTo($viewer)->where('is_nsfw', false)
            ->whereHas('community', fn ($board) => $board->where('is_nsfw', false));
    }

    public function popularTags(Builder $posts): array
    {
        // Count only posts that survived *all* visibility and search predicates.
        $ids = (clone $posts)->reorder()->select('posts.id');

        return PostTag::whereIn('post_id', $ids)->select('tag')->selectRaw('count(*) as total')
            ->groupBy('tag')->orderByDesc('total')->orderBy('tag')->limit(10)->get()->toArray();
    }

    public function results(?User $viewer, array $filters, bool $includeTags = true): array
    {
        $posts = $this->visible($viewer)->select('posts.*')
            ->with(['community:id,slug,name,is_private', 'author:id,username,level', 'tagLinks']);
        if (isset($filters['communities'])) {
            $posts->whereHas('community', fn ($q) => $q->whereIn('slug', $filters['communities']));
        }
        if (isset($filters['sphere'])) {
            $posts->whereHas('community.placements.sphere', fn ($q) => $q->where('slug', $filters['sphere']));
        }
        if (isset($filters['period'])) {
            $days = ['day' => 1, 'week' => 7, 'month' => 30, 'year' => 365][$filters['period']];
            $posts->where('published_at', '>=', now()->subDays($days));
        }
        if ($filters['following'] ?? false) {
            abort_unless($viewer, 401);
            $posts->whereHas('tagLinks', fn ($q) => $q->whereIn('tag',
                DB::table('tag_follows')->select('tag')->where('user_id', $viewer->id)));
        }

        $sort = $filters['sort'] ?? 'relevance';
        $tags = isset($filters['tag']) ? [$filters['tag']] : [];
        $words = [];
        foreach (preg_split('/\s+/u', $filters['q'] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (str_starts_with($word, '#') && preg_match(PostTag::PATTERN, $word)) {
                $tags[] = PostTag::normalize($word);
            } else {
                $words[] = $word;
            }
        }
        if (count($words) > 20 || count($tags) > 8) {
            throw ValidationException::withMessages(['q' => 'Search with up to 20 terms and eight tags.']);
        }
        foreach (array_unique($tags) as $tag) {
            $posts->whereHas('tagLinks', fn ($link) => $link->where('tag', $tag));
        }
        if ($words) {
            $this->matchText($posts, implode(' ', $words), $sort === 'relevance');
        }
        $this->feeds->applySort($posts, $sort === 'relevance' ? 'new' : $sort);
        $popular = $includeTags ? $this->popularTags($posts) : [];
        $page = $posts->paginate(12, ['*'], 'page', (int) ($filters['page'] ?? 1));

        return [
            'viewer_id' => $viewer?->id,
            'total' => $page->total(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'popular_tags' => $popular,
            'data' => $page->getCollection()->map(fn (Post $post) => $post->only([
                'id', 'title', 'body', 'content_type', 'source_url', 'reading_url', 'tags',
                'score', 'comment_count', 'published_at', 'edited_at', 'is_locked',
                'community', 'author', 'matching_comment_id',
            ])),
        ];
    }

    private function matchText(Builder $posts, string $text, bool $rank): void
    {
        $replies = Comment::where('is_removed', false)->whereNull('author_deleted_at');
        if (DB::getDriverName() === 'pgsql') {
            // Keep these expressions identical to the partial GIN indexes in the migration.
            $vector = "(setweight(to_tsvector('simple', title), 'A') || setweight(to_tsvector('simple', coalesce(body, '')), 'B'))";
            $match = "$vector @@ plainto_tsquery('simple', ?)";
            $replies->whereRaw("to_tsvector('simple', body) @@ plainto_tsquery('simple', ?)", [$text]);
            $bindings = [$text];
            if ($rank) {
                $posts->orderByRaw("ts_rank($vector, plainto_tsquery('simple', ?)) DESC", [$text]);
            }
        } else {
            // SQLite development databases have no PostgreSQL text search configuration.
            $patterns = array_map(fn ($word) => '%'.strtr(mb_strtolower($word), ['!' => '!!', '%' => '!%', '_' => '!_']).'%', explode(' ', $text));
            $clauses = $bindings = [];
            foreach ($patterns as $pattern) {
                $clauses[] = "(lower(title) LIKE ? ESCAPE '!' OR lower(body) LIKE ? ESCAPE '!')";
                array_push($bindings, $pattern, $pattern);
                $replies->whereRaw("lower(body) LIKE ? ESCAPE '!'", [$pattern]);
            }
            $match = implode(' AND ', $clauses);
            if ($rank) {
                $posts->orderByRaw("CASE WHEN lower(title) LIKE ? ESCAPE '!' THEN 2 WHEN $match THEN 1 ELSE 0 END DESC", [$patterns[0], ...$bindings]);
            }
        }

        // A matching reply or tag must never bypass the parent post's predicates or multiply its count.
        $posts->where(function ($query) use ($match, $bindings, $text, $replies) {
            $query->whereRaw($match, $bindings)
                ->orWhereIn('posts.id', (clone $replies)->select('post_id'));
            if (preg_match(PostTag::PATTERN, $text)) {
                $query->orWhereHas('tagLinks', fn ($q) => $q->where('tag', PostTag::normalize($text)));
            }
        });
        $posts->addSelect(['matching_comment_id' => $replies->select('id')
            ->whereColumn('post_id', 'posts.id')->orderBy('id')->limit(1)]);
    }
}
