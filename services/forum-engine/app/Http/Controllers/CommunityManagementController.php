<?php

namespace App\Http\Controllers;

use App\Models\Community;
use App\Models\Sphere;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CommunityManagementController extends Controller
{
    public function update(Request $request, Community $community): JsonResponse
    {
        $this->requireOwner($request, $community);
        $input = $request->validate([
            'description' => ['nullable', 'string', 'max:4000'],
            'welcome' => ['nullable', 'string', 'max:2000'],
            'rules' => ['nullable', 'string', 'max:4000'],
            'resources' => ['nullable', 'array', 'list', 'max:5'],
            'resources.*' => ['array:label,url'],
            'resources.*.label' => ['nullable', 'required_with:resources.*.url', 'string', 'max:100'],
            'resources.*.url' => ['nullable', 'required_with:resources.*.label', 'string', 'url:http,https', 'max:2048'],
        ]);
        if (isset($input['resources'])) {
            $input['resources'] = array_values(array_filter($input['resources'], fn ($r) => isset($r['url'])));
        }
        $community->update($input);

        return response()->json(['data' => ['updated' => true]]);
    }

    public function placement(Request $request, Community $community, ?int $placement = null): JsonResponse
    {
        $this->requireOwner($request, $community);
        if ($placement !== null) {
            abort_unless($community->placements()->whereKey($placement)->delete(), 404);
        } else {
            $input = $request->validate(['sphere' => ['required', 'string', 'max:140']]);
            $sphere = Sphere::full()->where('slug', $input['sphere'])->firstOrFail();
            $community->placements()->firstOrCreate(['sphere_id' => $sphere->id]);
        }

        return response()->json(['data' => ['updated' => true]]);
    }

    public function member(Request $request, Community $community): JsonResponse
    {
        $this->requireOwner($request, $community);
        $input = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'operation' => ['required', Rule::in(['invite', 'remove', 'member', 'moderator'])],
        ]);
        DB::transaction(function () use ($input, $community) {
            $community = Community::lockForUpdate()->findOrFail($community->id);
            $user = User::where('username', $input['username'])->firstOrFail();
            $membership = $community->memberships()->where('user_id', $user->id)->lockForUpdate()->first();
            abort_if($community->owner_user_id === $user->id || $membership?->role === 'owner', 409);
            $key = ['community_id' => $community->id, 'user_id' => $user->id];
            if ($input['operation'] === 'invite') {
                abort_unless($community->is_private && ! $membership, 409);
                DB::table('community_invitations')->insertOrIgnore($key);
            } elseif ($input['operation'] === 'remove') {
                abort_unless($community->is_private, 422);
                DB::table('community_invitations')->where($key)->delete();
                $membership?->delete();
                $community->update(['member_count' => $community->memberships()->count()]);
            } else {
                abort_unless($membership, 404);
                $membership->update(['role' => $input['operation']]);
            }
        }, 3);

        return response()->json(['data' => ['updated' => true]]);
    }

    private function requireOwner(Request $request, Community $community): void
    {
        abort_unless($community->memberships()->where('user_id', $request->user()->id)->where('role', 'owner')->exists(), 403);
    }
}
