<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePostRequest;
use App\Models\Post;
use App\Services\PostPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PostController extends Controller
{
    public function show(Request $request, Post $post): JsonResponse
    {
        abort_if($post->is_removed, 404);
        $post->load(['community', 'author:id,username,name,level']);
        $user = $request->user('api');
        abort_unless($post->accessibleTo($user), 403);

        $data = $post->append('tags')->toArray();
        $data['viewer_vote'] = $user && ! $post->author_deleted_at ? (int) ($post->votes()->where('user_id', $user->id)->value('value') ?? 0) : 0;

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function store(StorePostRequest $request, PostPublisher $publisher): JsonResponse
    {
        $post = DB::transaction(fn () => $publisher->publish($this->lockedActor($request), $request->validated()), 3);

        return response()->json(['data' => $post->append('tags')], 201)->header('Cache-Control', 'private, no-store');
    }
}
