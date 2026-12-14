<?php

namespace App\Http\Controllers;

use App\Models\Navigator;
use App\Models\UrlWatch;
use App\Models\User;
use App\Rules\SourceUrlV1;
use App\Services\ActivityInbox;
use App\Services\NavigatorDashboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DashboardController extends Controller
{
    private function owned(User $reader, int $id): Navigator
    {
        return Navigator::where('user_id', $reader->id)->findOrFail($id);
    }

    private function result(User $reader, array $data, ?int $navigator = null): JsonResponse
    {
        return response()->json(['data' => ['viewer_id' => $reader->id, 'navigator_id' => $navigator] + $data])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $navigator, NavigatorDashboard $dashboard): JsonResponse
    {
        $filters = Validator::make($request->post(), [
            'feed' => ['sometimes', 'string', Rule::in(NavigatorDashboard::FEEDS)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'edit' => ['sometimes', 'boolean'],
        ])->validate();
        $reader = $request->user();
        $workspace = $this->owned($reader, $navigator);

        return $this->result($reader, $dashboard->show($reader, $workspace, $filters), $navigator);
    }

    public function update(Request $request, int $navigator, NavigatorDashboard $dashboard): JsonResponse
    {
        return DB::transaction(function () use ($request, $navigator, $dashboard) {
            $reader = $this->lockedActor($request);
            $workspace = $this->owned($reader, $navigator);
            $dashboard->customize($reader, $workspace, $request->post());

            return $this->result($reader, ['revision' => $workspace->dashboard_revision], $navigator);
        }, 3);
    }

    public function watches(Request $request, int $navigator, ActivityInbox $inbox): JsonResponse
    {
        $reader = $request->user();
        $workspace = $this->owned($reader, $navigator);
        $input = Validator::make($request->post(), ['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])->validate();

        return $this->result($reader, [
            'participation' => $workspace->watch_participation,
            'watches' => $workspace->watches()->where('origin', '!=', 'muted')->latest('id')->get(['id', 'source_url', 'origin']),
            'activity' => $inbox->page($reader, $workspace, $input['page'] ?? 1),
        ], $navigator);
    }

    public function changeWatch(Request $request, int $navigator, ?int $watch = null): JsonResponse
    {
        $input = $watch ? [] : Validator::make($request->post(), [
            'source_url' => ['bail', 'required_without:participation', 'prohibits:participation', 'string', new SourceUrlV1],
            'participation' => ['required_without:source_url', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($request, $navigator, $watch, $input) {
            $reader = $this->lockedActor($request);
            $workspace = $this->owned($reader, $navigator);
            if ($watch) {
                $workspace->watches()->where('origin', '!=', 'muted')->lockForUpdate()->findOrFail($watch)->stop();
            } elseif (isset($input['participation'])) {
                $workspace->watch_participation = $input['participation'];
                $workspace->save();
            } else {
                UrlWatch::set($workspace, $input['source_url'], 'explicit');
            }

            return $this->result($reader, ['updated' => true], $navigator);
        }, 3);
    }

    public function inbox(Request $request, ActivityInbox $inbox): JsonResponse
    {
        $reader = $request->user();
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return $this->result($reader, [
            'replies' => $reader->notify_replies, 'activity' => $inbox->page($reader, null, $input['page'] ?? 1),
        ]);
    }

    public function changeInbox(Request $request, ActivityInbox $inbox, ?int $item = null): JsonResponse
    {
        $input = Validator::make($request->post(), $item ? ['read' => ['required', 'boolean']] : ['replies' => ['required', 'boolean']])->validate();

        return DB::transaction(function () use ($request, $inbox, $input, $item) {
            $reader = $this->lockedActor($request);
            if ($item) {
                $message = $inbox->visible($reader)->lockForUpdate()->findOrFail($item);
                $message->read_at = $input['read'] ? now() : null;
                $message->save();
            } else {
                $reader->notify_replies = $input['replies'];
                $reader->save();
            }

            return $this->result($reader, ['updated' => true]);
        }, 3);
    }
}
