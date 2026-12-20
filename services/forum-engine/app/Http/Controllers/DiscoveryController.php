<?php

namespace App\Http\Controllers;

use App\Models\Community;
use App\Models\PostTag;
use App\Models\Sphere;
use App\Services\DiscussionSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DiscoveryController extends Controller
{
    public function search(Request $request, DiscussionSearch $search): JsonResponse
    {
        $slug = ['nullable', 'string', 'regex:/\A[a-z0-9_-]{1,140}\z/'];
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:500', 'not_regex:/\x00/'],
            'tag' => ['nullable', 'string', 'regex:'.PostTag::PATTERN],
            'community' => $slug,
            'sphere' => $slug,
            'period' => ['nullable', 'in:day,week,month,year'],
            'sort' => ['sometimes', 'in:relevance,new,top,hot'],
            'following' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        if (isset($filters['tag'])) {
            $filters['tag'] = PostTag::normalize($filters['tag']);
        }
        if (isset($filters['community'])) {
            $filters['communities'] = [$filters['community']];
        }
        $viewer = $request->user('api');
        $results = $search->results($viewer, $filters);

        return response()->json($results + [
            'following' => $viewer ? DB::table('tag_follows')->where('user_id', $viewer->id)->orderBy('tag')->pluck('tag') : [],
            'communities' => Community::visibleTo($viewer)->where('is_nsfw', false)
                ->orderByDesc('member_count')->orderBy('name')->limit(100)->get(['slug', 'name']),
            'spheres' => Sphere::orderBy('name')->limit(100)->get(['slug', 'name']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function follow(Request $request): JsonResponse
    {
        $tag = PostTag::normalize($request->validate(['tag' => ['required', 'string', 'regex:'.PostTag::PATTERN]])['tag']);
        $follow = $request->isMethod('put');
        DB::transaction(function () use ($request, $tag, $follow) {
            $viewer = $this->lockedActor($request);
            $follows = DB::table('tag_follows')->where('user_id', $viewer->id);
            $current = (clone $follows)->where('tag', $tag);
            if (! $follow) {
                $current->delete();
            } elseif (! $current->exists()) {
                // A follow stores a reader's term. It never confirms whether a private post exists.
                abort_if($follows->count() >= 100, 409);
                DB::table('tag_follows')->insert(['user_id' => $viewer->id, 'tag' => $tag]);
            }
        }, 3);

        return response()->json(['data' => ['tag' => $tag, 'following' => $follow]])->header('Cache-Control', 'private, no-store');
    }
}
