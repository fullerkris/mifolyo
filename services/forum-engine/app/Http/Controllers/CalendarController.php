<?php

namespace App\Http\Controllers;

use App\Models\Community;
use App\Models\CommunityEvent;
use App\Models\Navigator;
use App\Services\ActivityInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CalendarController extends Controller
{
    private const FILTERS = [
        'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        'past' => ['sometimes', 'boolean'],
    ];

    private function result(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }

    public function community(Request $request, Community $community): JsonResponse
    {
        $viewer = $request->user('api');
        $input = $request->validate(self::FILTERS + ['event' => ['sometimes', 'integer', 'min:1']]);
        $board = Community::visibleTo($viewer)->where('is_nsfw', false)->findOrFail($community->id);
        $events = CommunityEvent::where('community_id', $board->id);
        if (isset($input['event'])) {
            $events->whereKey($input['event']);
        } else {
            $events->agenda($input['past'] ?? false);
        }
        $page = $events->paginate(12);
        abort_if(isset($input['event']) && $page->isEmpty(), 404);

        return $this->result([
            'viewer_id' => $viewer?->id, 'board' => $board->only('id', 'slug', 'name', 'is_private'),
            'can_manage' => $viewer && $board->memberships()->where('user_id', $viewer->id)->where('role', 'owner')->exists(),
            'data' => $page->items(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function publish(Request $request, Community $community, ActivityInbox $inbox, ?int $event = null): JsonResponse
    {
        $cancel = $request->isMethod('delete');
        $input = $request->validate(($event ? ['revision' => ['required', 'integer', 'min:1']] : []) + ($cancel ? [] : [
            'title' => ['required', 'string', 'max:160'],
            'details' => ['nullable', 'string', 'max:4000'],
            'location' => ['required', 'string', 'max:240'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:now'],
            'ends_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:starts_at'],
        ]));

        return DB::transaction(function () use ($request, $community, $event, $input, $cancel, $inbox) {
            $actor = $this->lockedActor($request);
            $board = Community::where('is_nsfw', false)->lockForUpdate()->findOrFail($community->id);
            abort_unless($board->memberships()->where('user_id', $actor->id)->where('role', 'owner')->exists(), 403);
            if ($event) {
                $item = CommunityEvent::where('community_id', $board->id)->lockForUpdate()->findOrFail($event);
                abort_if($item->cancelled_at || $item->ends_at->isPast() || $item->revision !== (int) $input['revision'], 409);
                $item->revision++;
            } else {
                $item = new CommunityEvent;
                $item->community()->associate($board);
            }
            if ($cancel) {
                $item->cancelled_at = now();
            } else {
                $item->fill(Arr::except($input, 'revision') + ['details' => null]);
                if ($event && ! $item->isDirty(['title', 'location', 'details', 'starts_at', 'ends_at'])) {
                    return $this->result(['id' => $event, 'revision' => $item->revision - 1]);
                }
            }
            $item->save();
            $inbox->scheduled($item, $actor);

            return $this->result($item->only('id', 'revision'), $event ? 200 : 201);
        }, 3);
    }

    public function agenda(Request $request, int $navigator): JsonResponse
    {
        $viewer = $request->user();
        $workspace = Navigator::where('user_id', $viewer->id)->findOrFail($navigator);
        $input = Validator::make($request->post(), self::FILTERS + ['community_id' => ['nullable', 'integer', 'min:1']])->validate();
        $page = CommunityEvent::visibleTo($viewer)->selectedBy($workspace)->agenda($input['past'] ?? false)
            ->when(isset($input['community_id']), fn ($q) => $q->where('community_id', $input['community_id']))
            ->with('community:id,name,slug')->paginate(12, ['*'], 'page', $input['page'] ?? 1);
        // Keep an opaque removal handle for selections that are no longer accessible.
        $entries = $workspace->calendarEntries()->with([
            'community' => fn ($q) => $q->visibleTo($viewer)->where('is_nsfw', false)->select('id', 'name', 'slug'),
            'event' => fn ($q) => $q->visibleTo($viewer)->with('community:id,name,slug'),
        ])->get()->map(fn ($entry) => [
            'id' => $entry->id, 'alerts' => $entry->alerts, 'community' => $entry->community ?? $entry->event?->community,
            'event' => $entry->event?->only('id', 'title', 'cancelled_at'),
        ]);

        return $this->result([
            'viewer_id' => $viewer->id, 'navigator_id' => $navigator, 'entries' => $entries,
            'data' => $page->items(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function select(Request $request, int $navigator, ?int $entry = null): JsonResponse
    {
        $delete = $request->isMethod('delete');
        $input = Validator::make($request->post(), $delete ? [] : ['alerts' => [$entry ? 'required' : 'sometimes', 'boolean']] + ($entry ? [] : [
            'community_id' => ['required_without:community_event_id', 'prohibits:community_event_id', 'integer', 'min:1'],
            'community_event_id' => ['required_without:community_id', 'integer', 'min:1'],
        ]))->validate();

        return DB::transaction(function () use ($request, $navigator, $entry, $input, $delete) {
            $viewer = $this->lockedActor($request);
            $workspace = Navigator::where('user_id', $viewer->id)->findOrFail($navigator);
            if ($entry) {
                $item = $workspace->calendarEntries()->lockForUpdate()->findOrFail($entry);
            } else {
                $item = $workspace->calendarEntries()->firstOrNew(Arr::except($input, 'alerts'));
            }
            if ($delete) {
                $item->delete();
            } else {
                if ($item->community_id) {
                    Community::visibleTo($viewer)->where('is_nsfw', false)->findOrFail($item->community_id);
                } else {
                    $event = CommunityEvent::visibleTo($viewer)->findOrFail($item->community_event_id);
                    abort_if(! $entry && ($event->cancelled_at || $event->ends_at->isPast()), 409);
                }
                // Re-saving with an unchecked box never changes a previous explicit choice.
                if ($entry || ! $item->exists || ($input['alerts'] ?? false)) {
                    $item->alerts = $input['alerts'] ?? false;
                    if (! $item->alerts && $item->exists) {
                        DB::table('inbox_targets')->where('calendar_entry_id', $item->id)->delete();
                    }
                    $item->save();
                }
            }

            return $this->result(['viewer_id' => $viewer->id, 'navigator_id' => $navigator, 'id' => $item->id, 'deleted' => $delete]);
        }, 3);
    }
}
