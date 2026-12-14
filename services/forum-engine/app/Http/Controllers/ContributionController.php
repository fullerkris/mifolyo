<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\Community;
use App\Models\Post;
use App\Models\PostTag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ContributionController extends Controller
{
    public function __invoke(Request $request, int $post, ?int $comment = null): JsonResponse
    {
        $delete = $request->isMethod('delete');
        $rules = ['content_revision' => ['required', 'integer', 'min:1']];
        if (! $delete) {
            if ($comment === null) {
                $rules['title'] = ['sometimes', 'required', 'string', 'max:300'];
                $rules['body'] = ['sometimes', 'nullable', 'string', 'max:50000'];
                $rules += PostTag::RULES;
            } else {
                $rules['body'] = ['required', 'string', 'max:10000'];
            }
        }
        $input = $request->validate($rules);
        if (array_diff_key($request->all(), $rules) || (! $delete && count($input) === 1)) {
            throw ValidationException::withMessages(['content' => 'Only the contribution text and post tags can be edited.']);
        }

        $result = DB::transaction(function () use ($request, $post, $comment, $input, $delete): array {
            $actor = $this->lockedActor($request);
            $thread = Post::query()->lockForUpdate()->findOrFail($post);
            abort_unless($thread->accessibleTo($actor), 403);
            $item = $comment === null ? $thread : $thread->comments()->lockForUpdate()->findOrFail($comment);
            abort_if($thread->is_removed || $item->is_removed || $item->author_deleted_at, 404);
            Gate::forUser($actor)->authorize($delete ? 'delete' : 'update', $item);
            abort_if($thread->is_locked || $item->is_locked, 423, 'This contribution is locked.');
            abort_if($item->content_revision !== (int) $input['content_revision'], 409, 'Review the latest version before changing it.');

            $tagsChanged = false;
            if ($delete) {
                $this->tombstone($thread, $item);
            } else {
                $item->fill(Arr::only($input, ['title', 'body']));
                if ($item instanceof Post && $item->content_type === 'text' && blank($item->body)) {
                    throw ValidationException::withMessages(['body' => 'Text posts require a body.']);
                }
                if ($item->isDirty('title')) {
                    // The original title can also be present in the generated slug.
                    $item->slug = 'thread-'.Str::uuid();
                }
                if ($item instanceof Post && isset($input['tags'])) {
                    $tagsChanged = PostTag::replace($item, $input['tags']);
                }
                if ($item->isDirty() || $tagsChanged) {
                    $item->edited_at = now();
                }
            }
            if ($item->isDirty() || $tagsChanged) {
                $item->content_revision++;
                $item->save();
            }

            return [
                'id' => $item->id, 'post_id' => $post, 'type' => $comment === null ? 'post' : 'comment',
                'content_revision' => $item->content_revision, 'deleted' => $delete,
            ];
        }, 3);

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    private function tombstone(Post $thread, Post|Comment $item): void
    {
        // Keep row IDs, vote truth and the reply tree. Moderation removal is a different state.
        $item->author_user_id = null;
        $item->author_deleted_at = now();
        $item->edited_at = null;
        if ($item instanceof Comment) {
            $item->body = '[Reply deleted]';
            Post::query()->whereKey($thread->id)->where('comment_count', '>', 0)->decrement('comment_count');

            return;
        }

        $item->title = '[Thread deleted]';
        $item->tagLinks()->delete();
        $item->body = null;
        $item->reading_url = null;
        $item->slug = 'deleted-'.Str::uuid();
        $community = Community::query()->lockForUpdate()->findOrFail($thread->community_id);
        $community->post_count = max(0, $community->post_count - 1);
        $community->last_posted_at = $community->posts()->whereKeyNot($thread->id)
            ->published()->max('published_at');
        $community->save();
    }
}
