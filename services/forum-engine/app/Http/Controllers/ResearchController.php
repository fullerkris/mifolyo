<?php

namespace App\Http\Controllers;

use App\Models\Navigator;
use App\Services\ResearchMap;
use App\Services\ResearchReferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ResearchController extends Controller
{
    private function result(Navigator $workspace, array $data): JsonResponse
    {
        return response()->json(['data' => [
            'navigator_id' => $workspace->id, 'viewer_id' => $workspace->user_id,
        ] + $data])->header('Cache-Control', 'private, no-store');
    }

    public function citations(Request $request, int $navigator): JsonResponse
    {
        $workspace = Navigator::where('user_id', $request->user()->id)->findOrFail($navigator);

        return $this->result($workspace, ['sources' => ResearchReferences::catalog($workspace, $request->post())]);
    }

    public function review(Request $request, int $navigator, int $source): JsonResponse
    {
        $revision = Validator::make($request->post(), ['revision' => ['required', 'integer', 'min:1']])->validate()['revision'];
        $metadata = $request->isMethod('delete') ? null : ResearchReferences::review($request->post());

        return DB::transaction(function () use ($request, $navigator, $source, $revision, $metadata) {
            $workspace = Navigator::where('user_id', $this->lockedActor($request)->id)->findOrFail($navigator);
            $item = $workspace->sources()->findOrFail($source);
            abort_unless($item->revision === (int) $revision, 409);
            $item->citation = $metadata;
            $item->revision++;
            $item->save();

            return $this->result($workspace, $item->only('id', 'revision'));
        }, 3);
    }

    public function map(Request $request, int $navigator): JsonResponse
    {
        $workspace = Navigator::where('user_id', $request->user()->id)->findOrFail($navigator);

        return $this->result($workspace, ResearchMap::read($workspace));
    }

    public function link(Request $request, int $navigator, ?int $link = null): JsonResponse
    {
        return DB::transaction(function () use ($request, $navigator, $link) {
            $workspace = Navigator::where('user_id', $this->lockedActor($request)->id)->findOrFail($navigator);
            $links = DB::table('research_links')->where('navigator_id', $navigator);
            if ($link !== null) {
                abort_unless($links->where('id', $link)->delete(), 404);
            } else {
                $data = Validator::make($request->post(), [
                    'origin' => ['required', 'string', 'max:40', 'different:target'],
                    'target' => ['required', 'string', 'max:40'],
                    'relation' => ['required', 'in:supports,contradicts,answers,quotes,related'],
                    'reason' => ['nullable', 'string', 'max:500'],
                ])->validate();
                $nodes = ResearchMap::nodes($workspace);
                abort_unless(isset($nodes[$data['origin']], $nodes[$data['target']]), 404);
                abort_if($links->where('origin', $data['origin'])->where('target', $data['target'])
                    ->where('relation', $data['relation'])->exists(), 409);
                $link = DB::table('research_links')->insertGetId(['navigator_id' => $navigator] + $data);
            }

            return $this->result($workspace, ['id' => $link]);
        }, 3);
    }
}
