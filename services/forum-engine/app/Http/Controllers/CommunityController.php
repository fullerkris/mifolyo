<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCommunityRequest;
use App\Models\Community;
use App\Models\CommunityEvent;
use App\Models\CommunityMembership;
use App\Models\Post;
use App\Models\ResearchLibrary;
use App\Models\Sphere;
use App\Services\CommunityEligibility;
use App\Services\CommunityTheme;
use App\Services\DiscussionSearch;
use App\Services\FeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommunityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'sphere' => ['sometimes', 'string', 'max:140'],
            'mine' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $user = $request->user('api');
        $sphere = isset($input['sphere']) ? Sphere::with('parentCommunity:id,name,slug')->where('slug', $input['sphere'])->firstOrFail() : null;
        $communities = Community::query()->visibleTo($user)
            ->with('placements.sphere')
            ->when($sphere, fn ($q) => $q->whereHas('placements', fn ($p) => $p->where('sphere_id', $sphere->id)));
        if ($input['mine'] ?? false) {
            abort_unless($user, 401);
            $communities->whereHas('memberships', fn ($q) => $q->where('user_id', $user->id));
        }

        $page = $communities->orderByDesc('member_count')->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));
        $roles = $user?->memberships()->whereIn('community_id', $page->modelKeys())->pluck('role', 'community_id');
        $page->each(fn ($item) => $item->viewer_role = $roles?->get($item->id));
        if ($user) {
            CommunityEligibility::record($user);
        }

        return response()->json($page->toArray() + [
            'sphere' => $sphere,
            'spheres' => Sphere::full()->orderBy('name')->get(['slug', 'name']),
            'eligibility' => $user ? CommunityEligibility::progress($user) : null,
            'moderator' => $user && $user->memberships()->whereIn('role', ['moderator', 'owner'])->exists(),
            'invitations' => $user ? DB::table('community_invitations')->join('communities', 'communities.id', '=', 'community_id')
                ->where('user_id', $user->id)->get(['name', 'slug']) : [],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, Community $community, FeedService $feeds, DiscussionSearch $search): JsonResponse
    {
        $user = $request->user('api');
        abort_unless($feeds->canViewCommunityFeed($community, $user), 404);
        $role = $user?->memberships()->where('community_id', $community->id)->value('role');
        $community->load(['placements.sphere.parentCommunity:id,name,slug', 'subSpheres']);
        $sphereIds = $community->placements->pluck('sphere_id');
        $related = Community::visibleTo($user)->whereKeyNot($community->id)
            ->whereHas('placements', fn ($q) => $q->whereIn('sphere_id', $sphereIds))
            ->orderByDesc('member_count')->orderBy('id')->limit(5)->get(['name', 'slug']);
        $recent = $community->subSpheres->isEmpty() ? [] : Post::visibleTo($user)
            ->whereHas('community.placements', fn ($q) => $q->whereIn('sphere_id', $community->subSpheres->modelKeys()))
            ->latest('published_at')->limit(3)->get(['id', 'title']);

        return response()->json(['data' => $community->toArray() + [
            'viewer_role' => $role,
            'theme' => CommunityTheme::published($community),
            'libraries' => $role ? ResearchLibrary::visibleTo($user)->where('community_id', $community->id)
                ->orderBy('title')->get(['id', 'title']) : [],
            'events' => $community->is_nsfw ? [] : CommunityEvent::where('community_id', $community->id)
                ->agenda()->limit(3)->get(['id', 'title', 'starts_at', 'cancelled_at']),
            'related' => $related,
            'popular_tags' => $search->popularTags($search->visible($user)->where('community_id', $community->id)),
            'sub_sphere_posts' => $recent,
            'moderators' => $community->memberships()->whereIn('role', ['owner', 'moderator'])
                ->with('user:id,username')->get()->map(fn ($m) => ['username' => $m->user->username, 'role' => $m->role]),
            'available_spheres' => $role === 'owner' ? Sphere::full()->whereNotIn('id', $sphereIds)->orderBy('name')->get(['slug', 'name']) : [],
            'can_create_sub_sphere' => $role === 'owner' && ! $community->is_private && CommunityEligibility::progress($user)['eligible'],
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function subSphere(StoreCommunityRequest $request, Community $community): JsonResponse
    {
        $input = $request->validated();
        abort_if($community->is_private || ! $community->memberships()->where('user_id', $request->user()->id)->where('role', 'owner')->exists(), 403);
        $request->validate(['name' => ['unique:spheres,name'], 'spheres' => ['prohibited'], 'is_private' => ['prohibited']]);

        return $this->createBoard($input, $request->user()->id, $community);
    }

    public function store(StoreCommunityRequest $request): JsonResponse
    {
        return $this->createBoard($request->validated(), $request->user()->id);
    }

    private function createBoard(array $validated, int $userId, ?Community $parent = null): JsonResponse
    {
        $community = DB::transaction(function () use ($validated, $userId, $parent) {
            $slug = $this->generateUniqueSlug($validated['name'], (bool) $parent);
            if ($parent) {
                $sphereIds = [Sphere::create([
                    'slug' => $slug, 'name' => $validated['name'], 'parent_community_id' => $parent->id,
                ])->id];
            } else {
                $slugs = $validated['spheres'] ?? ['general'];
                $sphereIds = Sphere::full()->whereIn('slug', $slugs)->pluck('id');
                if (count($sphereIds) !== count($slugs)) {
                    throw ValidationException::withMessages(['spheres' => 'Choose available spheres.']);
                }
            }

            $community = Community::query()->create([
                'owner_user_id' => $userId,
                'name' => $validated['name'],
                'slug' => $slug,
                'description' => $validated['description'] ?? null,
                'is_private' => $validated['is_private'] ?? false,
                'is_nsfw' => $validated['is_nsfw'] ?? false,
                'member_count' => 1,
            ]);

            CommunityMembership::query()->create([
                'community_id' => $community->id,
                'user_id' => $userId,
                'role' => 'owner',
            ]);
            foreach ($sphereIds as $id) {
                $community->placements()->create(['sphere_id' => $id]);
            }

            return $community;
        });

        return response()->json([
            'data' => $community->load('owner:id,username', 'placements.sphere'),
        ], 201)->header('Cache-Control', 'private, no-store');
    }

    public function join(Request $request, Community $community): JsonResponse
    {
        $user = $request->user();

        [$membership, $created] = DB::transaction(function () use ($community, $user) {
            $community = Community::lockForUpdate()->findOrFail($community->id);
            if ($community->is_private) {
                $invited = DB::table('community_invitations')->where('community_id', $community->id)->where('user_id', $user->id)->delete();
                abort_unless($invited || $community->memberships()->where('user_id', $user->id)->exists(), 403);
            }
            $membership = CommunityMembership::query()->firstOrCreate(
                [
                    'community_id' => $community->id,
                    'user_id' => $user->id,
                ],
                [
                    'role' => 'member',
                    'is_muted' => false,
                ]
            );

            if ($membership->wasRecentlyCreated) {
                Community::query()->whereKey($community->id)->increment('member_count');
            }

            return [$membership, $membership->wasRecentlyCreated];
        });

        return response()->json([
            'data' => [
                'joined' => $created,
                'membership' => $membership,
            ],
        ]);
    }

    public function decline(Request $request, Community $community): JsonResponse
    {
        $removed = DB::table('community_invitations')->where('community_id', $community->id)
            ->where('user_id', $request->user()->id)->delete();
        abort_unless($removed, 409);

        return response()->json(['data' => ['declined' => true]]);
    }

    public function leave(Request $request, Community $community): JsonResponse
    {
        DB::transaction(function () use ($community, $request) {
            $community = Community::lockForUpdate()->findOrFail($community->id);
            $userId = $request->user()->id;
            $membership = $community->memberships()->where('user_id', $userId)->first();
            abort_if($membership?->role === 'owner' || $community->owner_user_id === $userId, 409);
            if ($membership) {
                $membership->delete();
                $community->update(['member_count' => $community->memberships()->count()]);
            }
        });

        return response()->json(['data' => ['left' => true]]);
    }

    private function generateUniqueSlug(string $name, bool $sphere): string
    {
        $baseSlug = substr(Str::slug($name), 0, 128);

        if ($baseSlug === '') {
            $baseSlug = 'community';
        }

        $candidate = $baseSlug;
        $suffix = 2;

        while (Community::where('slug', $candidate)->exists() || ($sphere && Sphere::where('slug', $candidate)->exists())) {
            $candidate = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }
}
