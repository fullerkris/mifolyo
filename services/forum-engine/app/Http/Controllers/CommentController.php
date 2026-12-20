<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCommentRequest;
use App\Models\Comment;
use App\Models\Post;
use App\Models\Vote;
use App\Services\ActivityInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommentController extends Controller
{
    private const MAX_DEPTH = 8;

    public function index(Request $request, Post $post): JsonResponse
    {
        abort_if($post->is_removed, 404);
        if (! $post->accessibleTo($request->user('api'))) {
            return response()->json([
                'message' => 'This post is in a private community.',
            ], 403);
        }

        $comments = Comment::query()
            ->where('post_id', $post->id)
            ->with('author')
            ->orderBy('created_at')
            ->get();

        $grouped = $comments->groupBy(fn (Comment $comment) => (string) ($comment->parent_comment_id ?? 'root'));
        $user = $request->user('api');
        // One viewer-specific lookup for the entire tree, regardless of nesting depth.
        $votes = $user ? Vote::query()->where('user_id', $user->id)->where('votable_type', Comment::class)
            ->whereIn('votable_id', $comments->modelKeys())->pluck('value', 'votable_id') : collect();

        $buildTree = function (string $parentKey) use (&$buildTree, $grouped, $votes): array {
            return ($grouped->get($parentKey) ?? collect())
                ->map(function (Comment $comment) use (&$buildTree, $votes): array {
                    $node = $comment->toArray();
                    $node['author'] = $comment->is_removed ? null : $comment->author?->only(['id', 'username', 'name', 'level']);
                    $node['viewer_vote'] = $comment->is_removed || $comment->author_deleted_at ? 0 : (int) $votes->get($comment->id, 0);
                    if ($comment->is_removed) {
                        $node['author_user_id'] = null;
                        $node['body'] = '[Comment removed]';
                    }
                    $node['children'] = $buildTree((string) $comment->id);

                    return $node;
                })
                ->values()
                ->all();
        };

        return response()->json([
            'data' => $buildTree('root'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(StoreCommentRequest $request, Post $post, ActivityInbox $inbox): JsonResponse
    {
        $validated = $request->validated();
        $comment = DB::transaction(function () use ($request, $post, $validated, $inbox) {
            $actor = $this->lockedActor($request);
            $post = Post::query()->lockForUpdate()->findOrFail($post->id);
            abort_unless($post->accessibleTo($actor), 403, 'You must be a member to comment in this private community.');
            abort_if($post->is_locked || $post->author_deleted_at, 423, 'This post is closed to new comments.');
            abort_if($post->is_removed, 403, 'This post has been removed and cannot receive new comments.');

            $parentComment = null;
            $depth = 0;
            if (! empty($validated['parent_comment_id'])) {
                $parentComment = $post->comments()->lockForUpdate()->find($validated['parent_comment_id']);
                abort_unless($parentComment, 422, 'Parent comment does not belong to this post.');
                abort_if($parentComment->is_locked || $parentComment->is_removed || $parentComment->author_deleted_at, 423, 'This comment is closed to replies.');
                $depth = $parentComment->depth + 1;
                abort_if($depth > self::MAX_DEPTH, 422, 'Maximum comment depth reached.');
            }

            $comment = Comment::query()->create([
                'post_id' => $post->id,
                'parent_comment_id' => $parentComment?->id,
                'author_user_id' => $actor->id,
                'body' => $validated['body'],
                'depth' => $depth,
            ]);

            Post::query()->whereKey($post->id)->increment('comment_count');
            $inbox->replied($post, $comment, $parentComment);

            return $comment;
        }, 3);

        $comment->load(['author', 'parent']);

        return response()->json([
            'data' => $comment,
        ], 201);
    }
}
