<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreThreadRequest;
use App\Http\Requests\ThreadsByUrlRequest;
use App\Models\Community;
use App\Models\Post;
use App\Models\User;
use App\Support\SourceUrlNormalizationException;
use App\Support\SourceUrlNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ThreadController extends Controller
{
    public function store(StoreThreadRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $community = Community::query()->where('slug', $validated['community_slug'])->firstOrFail();
        $user = $request->user();

        if (! $this->canCreateInCommunity($community, $user)) {
            return response()->json([
                'message' => 'You must be a member to create a thread in this private community.',
            ], 403);
        }

        $source = $this->normalizeSourceUrl($validated['source_url'], 'source_url');

        $thread = DB::transaction(function () use ($validated, $community, $user, $source): Post {
            $thread = Post::query()->create(array_merge([
                'community_id' => $community->id,
                'author_user_id' => $user->id,
                'title' => $validated['title'],
                'slug' => $this->generateUniqueSlug($community->id, $validated['title']),
                'body' => $validated['body'] ?? null,
                'url' => $source['source_url'],
                'content_type' => 'link',
                'is_nsfw' => $validated['is_nsfw'] ?? false,
                'published_at' => now(),
            ], $source));

            Community::query()->whereKey($community->id)->update([
                'post_count' => DB::raw('post_count + 1'),
                'last_posted_at' => now(),
            ]);

            return $thread;
        });

        $thread->load(['author', 'community']);

        return response()->json([
            'data' => $this->serializeThread($thread),
        ], 201);
    }

    public function byUrl(ThreadsByUrlRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $source = $this->normalizeSourceUrl($validated['url'], 'url');
        $sort = $validated['sort'] ?? 'top';
        $perPage = (int) ($validated['per_page'] ?? 20);
        $query = $this->visibleThreads($request->user('api'))
            ->with(['author', 'community'])
            ->where('source_url_canonicalization_version', SourceUrlNormalizer::CANONICALIZATION_VERSION)
            ->where('source_url_hash', $source['source_url_hash'])
            ->where('source_url', $source['source_url']);

        if ($sort === 'new') {
            $query->orderByDesc('published_at')->orderByDesc('id');
        } else {
            $query
                ->orderByDesc('upvote_count')
                ->orderByDesc('score')
                ->orderByDesc('comment_count')
                ->orderByDesc('published_at')
                ->orderByDesc('id');
        }

        $threads = $query->paginate($perPage);

        return response()->json([
            'data' => $threads->getCollection()->map(fn (Post $post): array => $this->serializeThread($post))->values(),
            'meta' => [
                'source_url' => $source['source_url'],
                'source_url_hash' => $source['source_url_hash'],
                'source_url_canonicalization_version' => $source['source_url_canonicalization_version'],
                'source_domain' => $source['source_domain'],
                'source_path' => $source['source_path'],
                'sort' => $sort,
                'total' => $threads->total(),
                'per_page' => $threads->perPage(),
                'current_page' => $threads->currentPage(),
                'last_page' => $threads->lastPage(),
            ],
        ]);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $input = $request->validate([
            'topic' => ['sometimes', 'required', 'string', Rule::in(array_keys(config('topics')))],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ]);
        $interests = $request->user('api')?->interests ?? [];
        $topics = isset($input['topic']) ? [$input['topic']] : ($interests ?: array_keys(config('topics')));
        $threads = $this->visibleThreads($request->user('api'))
            ->with(['author', 'community'])
            // Recommendations only promote public, published, source-linked conversations.
            ->whereHas('community', fn (Builder $query) => $query->where('is_private', false)->where('is_nsfw', false)->whereIn('slug', $topics))
            ->where('is_nsfw', false)
            ->whereNotNull('source_url')
            ->where('source_url_canonicalization_version', SourceUrlNormalizer::CANONICALIZATION_VERSION)
            ->where('published_at', '<=', now())
            ->orderByDesc('comment_count')->orderByDesc('score')->orderByDesc('published_at')->orderByDesc('id')
            ->paginate(12);

        return response()->json([
            'data' => $threads->getCollection()->map(fn (Post $post): array => $this->serializeThread($post))->values(),
            'meta' => [
                'topics' => $topics,
                'personalized' => ! isset($input['topic']) && $interests !== [],
                'total' => $threads->total(),
                'current_page' => $threads->currentPage(),
                'last_page' => $threads->lastPage(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function counts(Request $request): JsonResponse
    {
        $input = $request->validate([
            'urls' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'urls.*' => ['required', 'string', 'max:2048'],
        ]);
        $sources = [];
        foreach ($input['urls'] as $url) {
            try {
                $sources[$url] = SourceUrlNormalizer::normalizeV1($url);
            } catch (SourceUrlNormalizationException) {
                // One unsupported source must not turn every other count into zero.
                $sources[$url] = null;
            }
        }
        $identities = array_filter($sources);
        $counts = collect();
        if ($identities !== []) {
            $counts = $this->visibleThreads($request->user('api'))
                ->where('source_url_canonicalization_version', SourceUrlNormalizer::CANONICALIZATION_VERSION)
                ->where(function (Builder $query) use ($identities): void {
                    foreach ($identities as $source) {
                        $query->orWhere(fn (Builder $match) => $match
                            ->where('source_url_hash', $source['source_url_hash'])
                            ->where('source_url', $source['source_url']));
                    }
                })
                ->select(['source_url_hash', 'source_url'])
                ->selectRaw('COUNT(*) as conversation_count')
                ->groupBy('source_url_hash', 'source_url')->get()
                ->keyBy(fn (Post $post) => $post->source_url_hash."\n".$post->source_url);
        }

        return response()->json(['data' => array_map(function (string $url) use ($sources, $counts): array {
            $source = $sources[$url];
            $count = $source === null ? null : (int) ($counts->get($source['source_url_hash']."\n".$source['source_url'])?->conversation_count ?? 0);

            return ['url' => $url, 'count' => $count];
        }, $input['urls'])])->header('Cache-Control', 'private, no-store');
    }

    private function visibleThreads(?User $user): Builder
    {
        return Post::query()->where('is_removed', false)->whereNull('author_deleted_at')
            ->where(function (Builder $query) use ($user): void {
                $query->whereHas('community', fn (Builder $community) => $community->where('is_private', false));
                if ($user !== null) {
                    $query->orWhereHas('community.memberships', fn (Builder $membership) => $membership->where('user_id', $user->id));
                }
            });
    }

    private function canCreateInCommunity(Community $community, User $user): bool
    {
        if (! $community->is_private) {
            return true;
        }

        return $community->memberships()->where('user_id', $user->id)->exists();
    }

    private function generateUniqueSlug(int $communityId, string $title): string
    {
        $baseSlug = Str::slug($title);

        if ($baseSlug === '') {
            $baseSlug = 'thread';
        }

        $candidate = $baseSlug;
        $suffix = 2;

        while (Post::query()->where('community_id', $communityId)->where('slug', $candidate)->exists()) {
            $candidate = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function serializeThread(Post $post): array
    {
        return [
            'id' => $post->id,
            'title' => $post->title,
            'slug' => $post->slug,
            'body' => $post->body,
            'content_revision' => $post->content_revision,
            'edited_at' => $post->edited_at?->toISOString(),
            'score' => $post->score,
            'upvote_count' => $post->upvote_count,
            'downvote_count' => $post->downvote_count,
            'comment_count' => $post->comment_count,
            'created_at' => $post->created_at?->toISOString(),
            'published_at' => $post->published_at?->toISOString(),
            'source_url' => $post->source_url,
            'source_url_hash' => $post->source_url_hash,
            'source_url_canonicalization_version' => $post->source_url_canonicalization_version,
            'source_domain' => $post->source_domain,
            'source_path' => $post->source_path,
            'author' => $post->author ? [
                'id' => $post->author->id,
                'username' => $post->author->username,
                'level' => $post->author->level,
            ] : null,
            'community' => [
                'id' => $post->community->id,
                'name' => $post->community->name,
                'slug' => $post->community->slug,
            ],
        ];
    }

    /**
     * @return array{source_url: string, source_url_hash: string, source_domain: string, source_path: string, source_url_canonicalization_version: int}
     *
     * @throws ValidationException
     */
    private function normalizeSourceUrl(string $url, string $attribute): array
    {
        try {
            return SourceUrlNormalizer::normalizeV1($url);
        } catch (SourceUrlNormalizationException $exception) {
            throw ValidationException::withMessages([
                $attribute => $exception->reason,
            ]);
        }
    }
}
