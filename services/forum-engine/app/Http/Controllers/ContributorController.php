<?php

namespace App\Http\Controllers;

use App\Services\DiscussionSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ContributorController extends Controller
{
    private const PER_PAGE = 12;

    public function __invoke(Request $request, string $username, DiscussionSearch $search): JsonResponse
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $page = (int) ($input['page'] ?? 1);
        $viewer = $request->user('api');
        $author = DB::table('users')->select('id')->where('username', $username);
        $posts = DB::table('posts')->whereIn('author_user_id', $author)
            ->selectRaw("id, id as post_id, 'post' as kind, published_at as contributed_at, substr(body, 1, 241) as excerpt");
        $replies = DB::table('comments')->whereIn('author_user_id', $author)
            ->where('is_removed', false)->whereNull('author_deleted_at')->where('created_at', '<=', now())
            ->selectRaw("id, post_id, 'reply' as kind, created_at as contributed_at, substr(body, 1, 241) as excerpt");

        // Apply the same parent-thread visibility to both kinds. Count and page in
        // one statement so a membership change cannot split the two snapshots.
        $visible = $search->visible($viewer)->select('id', 'community_id', 'title');
        $rows = DB::query()->fromSub($posts->unionAll($replies), 'activity')
            ->joinSub($visible, 'thread', 'thread.id', '=', 'activity.post_id')
            ->join('communities as board', 'board.id', '=', 'thread.community_id')
            ->select('activity.*', 'thread.title', 'board.slug', 'board.name', 'board.is_private')
            ->selectRaw('count(*) over () as visible_total')
            ->orderByDesc('contributed_at')->orderByDesc('activity.id')->orderBy('kind')
            ->forPage($page, self::PER_PAGE)->get();

        // Unknown names and contributors with no visible activity look identical.
        if ($rows->isEmpty()) {
            return response()->json(['message' => 'No visible contributions on this page.'], 404)
                ->header('Cache-Control', 'private, no-store');
        }
        $total = (int) $rows->first()->visible_total;

        return response()->json([
            'username' => $username, 'viewer_id' => $viewer?->id,
            'current_page' => $page, 'last_page' => (int) ceil($total / self::PER_PAGE), 'total' => $total,
            'data' => $rows->map(fn ($row) => [
                'id' => $row->id, 'kind' => $row->kind, 'post_id' => $row->post_id,
                'title' => $row->title, 'excerpt' => Str::limit($row->excerpt ?? '', 240, '…'),
                'date' => substr($row->contributed_at, 0, 10),
                'community' => ['slug' => $row->slug, 'name' => $row->name, 'is_private' => (bool) $row->is_private],
            ]),
        ])->header('Cache-Control', 'private, no-store');
    }
}
