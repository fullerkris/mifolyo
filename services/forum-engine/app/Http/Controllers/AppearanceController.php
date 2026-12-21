<?php

namespace App\Http\Controllers;

use App\Models\Community;
use App\Services\CommunityTheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AppearanceController extends Controller
{
    private function authorizeOwner(Community $board, int $viewer): void
    {
        abort_unless($board->memberships()->where('user_id', $viewer)->where('role', 'owner')->exists(), 403);
    }

    private function result(Community $board, int $viewer, array $data): JsonResponse
    {
        return response()->json(['data' => ['viewer_id' => $viewer, 'board' => $board->only('slug', 'name')] + $data])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, Community $community): JsonResponse
    {
        $viewer = $request->user()->id;
        $this->authorizeOwner($community, $viewer);
        $versions = DB::table('community_themes')->where('community_id', $community->id)->orderByDesc('revision');
        $latest = (clone $versions)->first();
        // An obsolete design must not lock its owner out of version history.
        $design = $latest ? CommunityTheme::stored($latest->design) : null;
        $draft = $design ?? CommunityTheme::preset('forum');
        // A concurrent publication must not appear ahead of this editor's snapshot.
        $history = $versions->where('published', true)->where('revision', '<=', $latest?->revision ?? 0)
            ->get(['revision', 'created_at']);

        return $this->result($community, $viewer, [
            'draft' => $draft, 'revision' => $latest?->revision ?? 0, 'history' => $history,
            'preview' => CommunityTheme::render($draft), 'fallback' => $latest !== null && $design === null,
        ]);
    }

    public function update(Request $request, Community $community): JsonResponse
    {
        $input = Validator::make($request->post(), [
            'revision' => ['required', 'integer', 'min:0'],
            'action' => ['required', 'in:preset,save,publish,restore'],
            'preset' => ['required_if:action,preset', 'string', Rule::in(array_keys(CommunityTheme::PRESETS))],
            'version' => ['required_if:action,restore', 'integer', 'min:1'],
        ])->validate();

        return DB::transaction(function () use ($request, $community, $input) {
            $viewer = $this->lockedActor($request)->id;
            $board = Community::lockForUpdate()->findOrFail($community->id);
            $this->authorizeOwner($board, $viewer);
            $versions = DB::table('community_themes')->where('community_id', $board->id);
            $last = (clone $versions)->orderByDesc('revision')->first();
            $revision = (int) $input['revision'];
            abort_unless($revision === ($last?->revision ?? 0), 409);
            $action = $input['action'];
            if ($action === 'preset') {
                $design = CommunityTheme::preset($input['preset']);
            } elseif ($action === 'save') {
                $design = CommunityTheme::design($request->post());
            } else {
                $stored = $action === 'publish' ? ($last && ! $last->published ? $last : null)
                    : (clone $versions)->where('published', true)->where('revision', $input['version'])->first();
                $design = $stored ? CommunityTheme::stored($stored->design) : null;
                abort_unless($design, 409);
            }
            // Keep one owner-only draft and immutable publication history, including restores.
            (clone $versions)->where('published', false)->delete();
            $versions->insert([
                'community_id' => $board->id, 'revision' => ++$revision,
                'published' => in_array($action, ['publish', 'restore'], true),
                'design' => json_encode($design, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return $this->result($board, $viewer, compact('revision'));
        }, 3);
    }
}
