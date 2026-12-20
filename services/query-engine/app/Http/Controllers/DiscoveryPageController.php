<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use App\Support\ForumSearch;
use App\Support\PostTags;
use App\Support\SearchContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DiscoveryPageController extends Controller
{
    public function index(Request $request, CommunityApi $api, ?string $tag = null)
    {
        $filters = array_filter($request->validate(ForumSearch::FILTERS), fn ($v) => $v !== null && $v !== '');
        $query = $filters['q'] ?? '';
        abort_unless(mb_check_encoding($query, 'UTF-8'), 422);
        if ($tag === null && str_starts_with($query, '#') && preg_match(PostTags::PATTERN, mb_strtolower(substr($query, 1)))) {
            unset($filters['q']);

            return redirect()->route('tags.show', ['tag' => mb_strtolower(substr($query, 1))] + $filters);
        }
        if ($tag !== null) {
            $tag = mb_strtolower($tag);
            abort_unless(preg_match(PostTags::PATTERN, $tag), 404);
        }
        $viewer = $request->session()->get('forum.user.id');
        if (! $viewer && isset($filters['following'])) {
            return redirect()->route('account.sign-in', ['return_to' => SearchContext::url($request->getRequestUri())]);
        }
        $page = $api->page('/api/threads/search', $filters + ($tag !== null ? ['tag' => $tag] : []));
        ForumSearch::checkPage($page, $viewer, (int) ($filters['page'] ?? 1), isset($filters['community']) ? [$filters['community']] : null);
        abort_if(Validator::make($page, [
            'following' => ['present', 'array', 'list', $viewer ? 'max:100' : 'max:0'],
            'following.*' => ['required', 'string', 'regex:'.PostTags::PATTERN],
            'popular_tags' => ['present', 'array', 'list', 'max:10'],
            'popular_tags.*.tag' => ['required', 'string', 'regex:'.PostTags::PATTERN],
            'popular_tags.*.total' => ['required', 'integer', 'min:1', 'max:'.$page['total']],
            'communities' => ['present', 'array', 'list', 'max:100'],
            'communities.*.slug' => ['required', 'string', 'regex:/\A[a-z0-9_-]{1,140}\z/'],
            'communities.*.name' => ['required', 'string'],
            'spheres' => ['present', 'array', 'list', 'max:100'],
            'spheres.*.slug' => ['required', 'string', 'regex:/\A[a-z0-9_-]{1,140}\z/'],
            'spheres.*.name' => ['required', 'string'],
        ])->fails(), 503);
        unset($filters['page']);

        return response()->view('forum-search', compact('page', 'filters', 'tag', 'query', 'viewer'))
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function follow(Request $request, CommunityApi $api, string $tag)
    {
        $tag = mb_strtolower($tag);
        abort_unless(preg_match(PostTags::PATTERN, $tag), 404);
        $filters = $request->validate(ForumSearch::FILTERS);
        $follow = $request->isMethod('PUT');
        $result = $api->write($follow ? 'put' : 'delete', '/api/tag-follows', ['tag' => $tag]);
        abort_unless(($result['tag'] ?? null) === $tag && ($result['following'] ?? null) === $follow, 503);

        return redirect()->route('tags.show', ['tag' => $tag] + $filters)
            ->with('notice', $follow ? "Following #$tag." : "Unfollowed #$tag.");
    }
}
