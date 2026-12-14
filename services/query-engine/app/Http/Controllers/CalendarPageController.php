<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use App\Services\ForumApi;
use Illuminate\Http\Request;

class CalendarPageController extends Controller
{
    public static function checkPage(array $data, array $filters, ?int $board = null): void
    {
        abort_unless(is_array($data['data'] ?? null) && is_int($data['last_page'] ?? null) && $data['last_page'] > 0
            && ($data['current_page'] ?? null) === (int) ($filters['page'] ?? 1), 503);
        self::checkEvents($data['data'], $filters, $board);
    }

    public static function checkEvents(array $events, array $filters = [], ?int $board = null): void
    {
        abort_unless(array_is_list($events) && count($events) <= 12, 503);
        foreach ($events as $event) {
            abort_unless(is_int($event['id'] ?? null) && is_int($event['revision'] ?? null)
                && ($event['community_id'] ?? null) === ($board ?? $event['community']['id'] ?? 0)
                && ($board || (is_string($event['community']['name'] ?? null) && is_string($event['community']['slug'] ?? null)))
                && (! isset($filters['community_id']) || (int) $filters['community_id'] === $event['community_id'])
                && (! isset($filters['event']) || (int) $filters['event'] === $event['id'])
                && is_string($event['title'] ?? null) && is_string($event['location'] ?? null)
                && is_string($event['starts_at'] ?? null) && is_string($event['ends_at'] ?? null)
                && strtotime($event['starts_at']) !== false && strtotime($event['ends_at']) > strtotime($event['starts_at'])
                && array_key_exists('cancelled_at', $event) && array_key_exists('details', $event) && is_string($event['details'] ?? ''), 503);
        }
    }

    public function show(Request $request, ForumApi $forum, string $slug)
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'event' => ['sometimes', 'integer', 'min:1'], 'past' => ['sometimes', 'boolean'],
        ]);
        $data = $forum->data($forum->call($request, 'get', "/api/communities/$slug/events", $filters));
        $board = $data['board'] ?? [];
        $viewer = $request->session()->get('forum.user.id');
        abort_unless(($data['viewer_id'] ?? null) === $viewer && is_bool($data['can_manage'] ?? null)
            && is_bool($board['is_private'] ?? null) && ($viewer || (! $board['is_private'] && ! $data['can_manage']))
            && ($board['slug'] ?? null) === $slug && is_string($board['name'] ?? null) && is_int($board['id'] ?? null), 503);
        self::checkPage($data, $filters, $board['id']);
        $workspaces = $viewer ? $forum->workspaces($request) : [];

        return view('community-calendar', compact('board', 'data', 'filters', 'workspaces'));
    }

    public function publish(Request $request, CommunityApi $api, string $slug, ?int $event = null)
    {
        $request->attributes->set('community_back', route('communities.calendar', $slug, false));
        $cancel = $request->isMethod('delete');
        $input = $request->validate(($event ? ['revision' => ['required', 'integer', 'min:1']] : []) + ($cancel ? [] : [
            'title' => ['required', 'string', 'max:160'], 'location' => ['required', 'string', 'max:240'],
            'details' => ['nullable', 'string', 'max:4000'], 'starts_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:now'],
            'ends_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:starts_at'],
        ]));
        $path = "/api/communities/$slug/events".($event ? "/$event" : '');
        $result = $api->write(strtolower($request->method()), $path, $input);
        abort_unless(is_int($result['id'] ?? null) && (! $event || $result['id'] === $event), 503);

        return redirect()->route('communities.calendar', ['slug' => $slug, 'event' => $result['id']])
            ->with('notice', $cancel ? 'Event cancelled.' : ($event ? 'Event updated.' : 'Event published.'));
    }
}
