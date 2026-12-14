<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use App\Support\BoardTheme;
use App\Support\PostTags;
use Illuminate\Http\Request;

class CommunityPageController extends Controller
{
    private const PAGE = ['sometimes', 'integer', 'min:1', 'max:100000'];

    private function checkBoard(Request $request, array $board): void
    {
        $role = $board['viewer_role'] ?? null;
        abort_unless(is_int($board['id'] ?? null) && $board['id'] > 0 && is_string($board['name'] ?? null)
            && is_string($board['slug'] ?? null) && preg_match('/\A[a-z0-9_-]{1,140}\z/', $board['slug'])
            && is_int($board['member_count'] ?? null) && is_array($board['placements'] ?? null)
            && is_bool($board['is_private'] ?? null), 503);
        // Never render private content or account controls from an inconsistent Forum response.
        if ($board['is_private'] || $role !== null) {
            abort_unless($request->session()->has('forum.user.id') && in_array($role, ['owner', 'moderator', 'member'], true), 503);
        }
    }

    public function index(Request $request, CommunityApi $api, ?string $sphere = null)
    {
        $input = $request->validate(['page' => self::PAGE, 'mine' => ['sometimes', 'in:1']]);
        $page = $api->page('/api/communities', $input + ($sphere !== null ? ['sphere' => $sphere] : []));
        abort_unless(is_array($page['spheres'] ?? null) && ($page['sphere']['slug'] ?? null) === $sphere, 503);
        abort_if(! $request->session()->has('forum.user.id') && ! empty($page['invitations']), 503);
        foreach ($page['data'] as $board) {
            $this->checkBoard($request, $board);
        }

        return view('communities', ['page' => $page, 'mine' => isset($input['mine']), 'sphere' => $page['sphere'] ?? null]);
    }

    public function show(Request $request, CommunityApi $api, string $slug)
    {
        $input = $request->validate(['page' => self::PAGE, 'sort' => ['sometimes', 'in:new,top,hot']]) + ['sort' => 'new'];
        $board = $api->read('/api/communities/'.$slug);
        $this->checkBoard($request, $board);
        abort_unless($board['slug'] === $slug, 503);
        foreach (['moderators', 'related', 'sub_spheres', 'sub_sphere_posts', 'available_spheres'] as $key) {
            abort_unless(is_array($board[$key] ?? null), 503);
        }
        $page = $api->page('/api/feeds/community/'.$slug, $input);
        foreach ($page['data'] as $item) {
            abort_unless(($item['community_id'] ?? null) === $board['id'] && ($item['is_removed'] ?? null) === false
                && empty($item['author_deleted_at']) && is_string($item['title'] ?? null)
                && PostTags::valid($item['tags'] ?? []), 503);
        }

        $role = $board['viewer_role'] ?? null;
        $preview = $request->routeIs('communities.appearance.preview');
        $plain = ! $preview && $request->query('plain') === '1';
        if ($preview) {
            abort_unless($role === 'owner', 403);
            // The iframe loads separately. Never show a newer draft beside an older publish form.
            $draft = AppearancePageController::draft($request, $api, $slug);
            $request->attributes->set('community_back', route('communities.appearance', $slug, false));
            abort_unless($request->query('revision') === (string) $draft['revision'], 409);
            $board['theme'] = $draft['preview'];
        }
        $theme = BoardTheme::forBoard($plain ? null : ($board['theme'] ?? null), $board);
        $board['libraries'] ??= [];
        abort_unless(is_array($board['libraries']) && ($role || ! $board['libraries']), 503);
        foreach ($board['libraries'] as $library) {
            abort_unless(is_int($library['id'] ?? null) && is_string($library['title'] ?? null), 503);
        }

        return view('community', compact('board', 'page', 'role', 'theme', 'preview', 'plain') + ['sort' => $input['sort']]);
    }

    public function create(Request $request, CommunityApi $api, ?string $slug = null)
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:4000'],
        ] + ($slug !== null ? [] : [
            'spheres' => ['required', 'array', 'list', 'min:1', 'max:8'],
            'spheres.*' => ['required', 'string', 'max:140', 'distinct'],
            'is_private' => ['sometimes', 'boolean'],
        ]));
        $board = $api->write('post', $slug !== null ? "/api/communities/{$slug}/sub-spheres" : '/api/communities', $input);
        abort_unless(is_string($board['slug'] ?? null) && preg_match('/\A[a-z0-9_-]{1,140}\z/', $board['slug']), 503);

        return redirect()->route('communities.show', $board['slug'])->with('notice', $slug !== null ? 'Sub-sphere created.' : 'Community created.');
    }

    public function membership(Request $request, CommunityApi $api, string $slug)
    {
        $choice = $request->validate(['choice' => ['required', 'in:join,leave,decline']])['choice'];
        if ($choice === 'join') {
            $result = $api->write('post', "/api/communities/{$slug}/join");
            abort_unless(is_bool($result['joined'] ?? null), 503);

            return redirect()->route('communities.show', $slug)->with('notice', 'You’re a member of this community.');
        }
        $decline = $choice === 'decline';
        $result = $api->write('delete', "/api/communities/{$slug}/".($decline ? 'invitation' : 'membership'));
        abort_unless(($result[$decline ? 'declined' : 'left'] ?? false) === true, 503);

        return redirect()->route('communities.index')->with('notice', $decline ? 'Invitation declined.' : 'You left the community.');
    }

    public function manage(Request $request, CommunityApi $api, string $slug)
    {
        $section = $request->validate(['section' => ['required', 'in:profile,add,remove,members']])['section'];
        $path = '/api/communities/'.$slug;
        $result = match ($section) {
            'profile' => $api->write('put', $path, $request->validate([
                'description' => ['nullable', 'string', 'max:4000'],
                'rules' => ['nullable', 'string', 'max:4000'],
                'welcome' => ['nullable', 'string', 'max:2000'],
                'resources' => ['array', 'list', 'max:5'],
                'resources.*' => ['array:label,url'],
                'resources.*.label' => ['nullable', 'string', 'max:100', 'required_with:resources.*.url'],
                'resources.*.url' => ['nullable', 'string', 'url:http,https', 'max:2048', 'required_with:resources.*.label'],
            ])),
            'add' => $api->write('post', $path.'/placements', $request->validate(['sphere' => ['required', 'string', 'max:140']])),
            'remove' => $api->write('delete', $path.'/placements/'.$request->validate(['placement' => ['required', 'integer', 'min:1']])['placement']),
            'members' => $api->write('post', $path.'/members', $request->validate([
                'username' => ['required', 'string', 'max:255'],
                'operation' => ['required', 'in:invite,remove,member,moderator'],
            ])),
        };
        abort_unless(($result['updated'] ?? false) === true, 503);

        return redirect()->route('communities.show', $slug)->with('notice', 'Community updated.');
    }

    public function discuss(Request $request, CommunityApi $api, ?string $slug = null)
    {
        $original = $request->routeIs('communities.publish', 'communities.compose');
        $slug ??= $request->validate(['board' => ['required', 'string', 'regex:/\A[a-z0-9_-]{1,140}\z/']])['board'];
        $input = $request->validate([
            'source_url' => $original ? ['missing'] : ['required', 'string', 'url:http,https', 'max:2048'],
            'title' => ['required', 'string', 'max:300'],
            'body' => [$original ? 'required' : 'nullable', 'string', 'max:50000'],
            'tags' => PostTags::rules(),
        ]);
        $input['tags'] = PostTags::parse($input['tags'] ?? null);
        if ($original) {
            $input['content_type'] = 'text';
        }
        $post = $api->write('post', $original ? '/api/posts' : '/api/threads', $input + ['community_slug' => $slug]);
        abort_unless(is_int($post['id'] ?? null) && $post['id'] > 0, 503);

        return redirect()->route('threads.show', $post['id'])->with('notice', $original ? 'Your post is live.' : 'Your discussion is live.');
    }
}
