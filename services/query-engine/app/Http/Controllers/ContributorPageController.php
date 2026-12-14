<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ContributorPageController extends Controller
{
    public function __invoke(Request $request, string $username, CommunityApi $api)
    {
        $filters = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $viewer = $request->session()->get('forum.user.id');
        $page = $api->page('/api/contributors/'.$username, $filters);
        $total = $page['total'] ?? null;
        abort_unless(($page['username'] ?? null) === $username && array_key_exists('viewer_id', $page)
            && $page['viewer_id'] === $viewer && is_int($total) && $total > 0
            && $page['last_page'] === (int) ceil($total / 12) && $page['current_page'] <= $page['last_page']
            && count($page['data']) === min(12, $total - ($page['current_page'] - 1) * 12), 503);
        abort_if(Validator::make($page['data'], [
            '*.title' => ['required', 'string', 'max:300'],
            '*.excerpt' => ['present', 'string', 'max:241'],
            '*.date' => ['required', 'date_format:Y-m-d'],
            '*.community.slug' => ['required', 'string', 'regex:/\A[a-z0-9_-]{1,140}\z/'],
            '*.community.name' => ['required', 'string'],
        ])->fails(), 503);
        foreach ($page['data'] as $item) {
            $private = $item['community']['is_private'] ?? null;
            abort_unless(is_bool($private) && (! $private || $viewer)
                && is_int($item['post_id'] ?? null) && $item['post_id'] > 0
                && in_array($item['kind'] ?? null, ['post', 'reply'], true)
                && ($item['kind'] === 'reply' || $item['id'] === $item['post_id'])
                && empty($item['is_removed']) && empty($item['author_deleted_at']) && empty($item['is_nsfw'])
                && empty($item['community']['is_nsfw']), 503);
        }

        return response()->view('contributor', compact('page', 'username'))
            ->header('Referrer-Policy', 'no-referrer');
    }
}
