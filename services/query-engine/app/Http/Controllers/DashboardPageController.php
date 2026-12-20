<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use App\Services\ForumApi;
use App\Support\ForumSearch;
use App\Support\PostTags;
use App\Support\SearchResultPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DashboardPageController extends Controller
{
    private const PAGE = ['sometimes', 'integer', 'min:1', 'max:100000'];

    public function __construct(private ForumApi $forum, private CommunityApi $api) {}

    private function checkOwner(Request $request, array $data, ?int $id = null): void
    {
        abort_unless(($data['viewer_id'] ?? null) === $request->session()->get('forum.user.id')
            && ($data['navigator_id'] ?? null) === $id, 503);
    }

    public function show(Request $request, int $navigator)
    {
        $workspaces = $this->forum->workspaces($request);
        $workspace = collect($workspaces)->firstWhere('id', $navigator);
        abort_unless($workspace, 404);
        $tab = match (true) {
            $request->routeIs('navigators.customize') => 'customize',
            $request->routeIs('navigators.calendar') => 'calendar',
            $request->routeIs('navigators.watches') => 'watches',
            default => 'dashboard',
        };
        $filters = Validator::make($request->post(), ['page' => self::PAGE] + match ($tab) {
            'dashboard' => ['feed' => ['sometimes', Rule::in(array_keys(config('navigator.feeds')))]],
            'calendar' => ['community_id' => ['nullable', 'integer', 'min:1'], 'past' => ['sometimes', 'boolean']],
            default => [],
        })->validate();
        $endpoint = $tab === 'customize' ? 'dashboard' : $tab;
        $data = $this->api->write('post', "/api/navigators/$navigator/$endpoint", $tab === 'customize' ? ['edit' => true] : $filters);
        $this->checkOwner($request, $data, $navigator);
        if ($endpoint === 'dashboard') {
            $this->checkDashboard($data, $tab === 'customize', $filters);
        } elseif ($tab === 'calendar') {
            CalendarPageController::checkPage($data, $filters);
            abort_unless(is_array($data['entries'] ?? null) && array_is_list($data['entries']), 503);
            foreach ($data['entries'] as $entry) {
                abort_unless(is_int($entry['id'] ?? null) && is_bool($entry['alerts'] ?? null)
                    && array_key_exists('community', $entry) && array_key_exists('event', $entry)
                    && ($entry['community'] === null || (is_int($entry['community']['id'] ?? null)
                        && is_string($entry['community']['name'] ?? null) && is_string($entry['community']['slug'] ?? null)))
                    && ($entry['event'] === null || ($entry['community'] && is_string($entry['event']['title'] ?? null))), 503);
            }
        } else {
            abort_unless(is_array($data['watches'] ?? null) && array_is_list($data['watches']) && is_bool($data['participation'] ?? null), 503);
            foreach ($data['watches'] as $watch) {
                abort_unless(is_int($watch['id'] ?? null) && in_array($watch['origin'] ?? null, ['explicit', 'participation'], true)
                    && is_string($watch['source_url'] ?? null) && SearchResultPresenter::isSourceUrl($watch['source_url']), 503);
            }
            $this->checkActivity($data['activity'] ?? null);
        }

        $request->session()->put('forum.navigator_id', $navigator);

        return view('dashboard', compact('workspace', 'workspaces', 'data', 'tab', 'filters'));
    }

    private function checkDashboard(array $data, bool $edit, array $filters): void
    {
        $settings = $data['settings'] ?? [];
        abort_if(! is_array($settings) || Validator::make($settings, [
            'template' => ['required', Rule::in(config('navigator.templates'))],
            'feed' => ['required', Rule::in(array_keys(config('navigator.feeds')))],
            'layout' => ['required', 'array', 'list', 'size:3'],
            'layout.*' => ['array', 'list'],
            'layout.*.*' => ['string', 'distinct:strict', Rule::in(array_keys(config('navigator.widgets')))],
            'recommendations' => ['required', 'in:off,fewer,regular'],
            'tags' => ['present', 'array'], 'muted' => ['present', 'array'],
            'tags.*' => ['string', 'regex:'.PostTags::PATTERN], 'muted.*' => ['string', 'regex:'.PostTags::PATTERN],
            'pins' => ['present', 'array'], 'spheres' => ['present', 'array'],
        ])->fails() || ! is_int($data['revision'] ?? null), 503);
        foreach ($edit ? ['boards', 'topics', 'pins', 'spheres'] : ['pins', 'spheres'] as $key) {
            abort_unless(is_array($data[$key] ?? null) && array_is_list($data[$key]), 503);
            foreach ($data[$key] as $choice) {
                abort_unless(is_string($choice['name'] ?? null) && is_string($choice['slug'] ?? null), 503);
            }
        }
        if ($edit) {
            return;
        }
        foreach (array_merge(...$settings['layout']) as $key) {
            if ($key === 'suggestions' && $settings['recommendations'] === 'off') {
                continue;
            }
            abort_unless(is_array($data[$key === 'library' ? 'searches' : $key] ?? null), 503);
        }
        if (isset($data['activity'])) {
            $this->checkActivity($data['activity']);
        }
        if (isset($data['events'])) {
            CalendarPageController::checkEvents($data['events']);
        }
        abort_if(isset($data['suggestions']) && ! isset($data['popular']), 503);
        abort_if(Validator::make($data, [
            'questions.*' => ['string'],
            'sources.*.navigator_id' => ['required', Rule::in([$data['navigator_id']])],
            'sources.*.id' => ['required', 'integer', 'min:1'],
            'sources.*.title' => ['required', 'string'],
            'sources.*.review_status' => ['required', Rule::in(array_keys(config('navigator.statuses')))],
            'sources.*.note' => ['present', 'nullable', 'string'],
            'sources.*.collection' => ['nullable', 'string'],
            'searches.*.navigator_id' => ['required', Rule::in([$data['navigator_id']])],
            'searches.*.label' => ['required', 'string'],
            'searches.*.scope' => ['required', Rule::in(array_keys(config('navigator.scopes') + config('navigator.external')))],
            'searches.*.q' => ['nullable', 'string'],
            'searches.*.domains' => ['nullable', 'array', 'list'],
            'searches.*.communities' => ['nullable', 'array', 'list'],
            'suggestions.*.name' => ['required', 'string'],
            'suggestions.*.slug' => ['required', 'string'],
            'popular' => ['array', 'list'],
        ])->fails(), 503);
        if (isset($data['feed'])) {
            $feed = $data['feed'];
            abort_unless(($feed['sort'] ?? null) === ($filters['feed'] ?? $settings['feed'])
                && ($feed['current_page'] ?? null) === (int) ($filters['page'] ?? 1)
                && is_int($feed['last_page'] ?? null) && $feed['last_page'] > 0
                && is_array($feed['data'] ?? null) && array_is_list($feed['data']) && count($feed['data']) <= 8, 503);
            ForumSearch::checkPosts($feed['data'], $data['viewer_id']);
            foreach ($feed['data'] as $post) {
                abort_unless(($post['community_id'] ?? null) === ($post['community']['id'] ?? 0), 503);
            }
        }
    }

    public function update(Request $request, int $navigator)
    {
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'template' => ['sometimes', 'string', Rule::in(config('navigator.templates'))],
        ]);
        if (! isset($input['template'])) {
            $widgets = array_keys(config('navigator.widgets'));
            $fields = $request->validate([
                'column' => ['required', 'array:'.implode(',', $widgets), 'size:'.count($widgets)],
                'column.*' => ['required', 'in:0,1,2,hidden'],
                'position' => ['required', 'array:'.implode(',', $widgets), 'size:'.count($widgets)],
                'position.*' => ['required', 'integer', 'min:1', 'max:8'],
                'feed' => ['required', Rule::in(array_keys(config('navigator.feeds')))],
                'recommendations' => ['required', 'in:off,fewer,regular'],
                'pins' => ['sometimes', 'array', 'list', 'max:24'], 'pins.*' => ['required', 'string', 'max:140'],
                'spheres' => ['sometimes', 'array', 'list', 'max:24'], 'spheres.*' => ['required', 'string', 'max:140'],
                'more_pins' => ['nullable', 'string', 'max:3500'], 'more_spheres' => ['nullable', 'string', 'max:3500'],
                'tags' => ['nullable', 'string', 'max:1100'], 'muted' => ['nullable', 'string', 'max:1100'],
            ]);
            $layout = [[], [], []];
            asort($fields['position'], SORT_NUMERIC);
            foreach ($fields['position'] as $widget => $position) {
                $column = $fields['column'][$widget];
                if ($column !== 'hidden') {
                    $layout[$column][] = $widget;
                }
            }
            $input += ['layout' => $layout, 'feed' => $fields['feed'], 'recommendations' => $fields['recommendations']];
            foreach (['pins', 'spheres'] as $key) {
                $more = preg_split('/[\s,]+/', strtolower($fields['more_'.$key] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
                $input[$key] = array_values(array_unique(array_merge($fields[$key] ?? [], $more)));
            }
            foreach (['tags', 'muted'] as $key) {
                $input[$key] = array_values(array_unique(PostTags::parse($fields[$key] ?? null)));
            }
        }
        $data = $this->api->write('put', "/api/navigators/$navigator/dashboard", $input);
        $this->checkOwner($request, $data, $navigator);
        abort_unless(($data['revision'] ?? null) === (int) $input['revision'] + 1, 503);

        return redirect()->route('navigators.dashboard', $navigator)->with('notice', 'Dashboard updated.');
    }

    public function select(Request $request, ?int $navigator = null, ?int $entry = null)
    {
        $delete = $request->isMethod('delete');
        $input = Validator::make($request->post(), $delete ? [] : ['alerts' => [$entry ? 'required' : 'sometimes', 'boolean']] + ($entry ? [] : [
            'navigator_id' => ['required', 'integer', 'min:1'],
            'community_id' => ['required_without:community_event_id', 'prohibits:community_event_id', 'integer', 'min:1'],
            'community_event_id' => ['required_without:community_id', 'integer', 'min:1'],
        ]))->validate();
        $navigator ??= (int) $input['navigator_id'];
        unset($input['navigator_id']);
        $path = "/api/navigators/$navigator/calendar/entries".($entry ? "/$entry" : '');
        $data = $this->api->write(strtolower($request->method()), $path, $input);
        $this->checkOwner($request, $data, $navigator);
        abort_unless(is_int($data['id'] ?? null) && (! $entry || $data['id'] === $entry) && ($data['deleted'] ?? null) === $delete, 503);

        return redirect()->route('navigators.calendar', $navigator)
            ->with('notice', $delete ? 'Selection removed.' : ($entry ? 'Calendar alerts updated.' : 'Added to your calendar.'));
    }

    public function changeWatch(Request $request, int $navigator, ?int $watch = null)
    {
        $input = $watch ? [] : Validator::make($request->post(), [
            'source_url' => ['required_without:participation', 'prohibits:participation', 'string', 'url:http,https', 'max:2048'],
            'participation' => ['required_without:source_url', 'boolean'],
        ])->validate();
        if (isset($input['source_url'])) {
            abort_unless(SearchResultPresenter::isSourceUrl($input['source_url']) && parse_url($input['source_url'], PHP_URL_USER) === null, 422);
        }
        $path = "/api/navigators/$navigator/watches".($watch ? "/$watch" : '');
        $data = $this->api->write($watch ? 'delete' : 'put', $path, $input);
        $this->checkOwner($request, $data, $navigator);
        abort_unless(($data['updated'] ?? null) === true, 503);

        return redirect()->route($request->post('back') === 'saved' ? 'navigators.show' : 'navigators.watches', $navigator)
            ->with('notice', $watch ? 'Stopped watching this URL.' : (isset($input['participation']) ? 'Watch preference updated.' : 'Watching for new discussions.'));
    }

    private function checkActivity(mixed $activity): void
    {
        abort_unless(is_int($activity['unread'] ?? null) && is_array($activity['data'] ?? null) && array_is_list($activity['data'])
            && is_int($activity['current_page'] ?? null) && is_int($activity['last_page'] ?? null), 503);
        foreach ($activity['data'] as $item) {
            abort_unless(is_int($item['id'] ?? null) && is_bool($item['read'] ?? null) && is_string($item['title'] ?? null)
                && is_string($item['created_at'] ?? null)
                && (in_array($item['kind'] ?? null, ['reply', 'discussion'], true)
                    ? is_int($item['post_id'] ?? null) && ($item['kind'] !== 'reply' || is_int($item['comment_id'] ?? null))
                    : in_array($item['kind'] ?? null, ['scheduled', 'rescheduled', 'cancelled'], true)
                        && is_int($item['event_id'] ?? null) && is_string($item['community'] ?? null)), 503);
        }
    }

    public function inbox(Request $request)
    {
        $filters = $request->validate(['page' => self::PAGE]);
        $data = $this->forum->data($this->forum->call($request, 'get', '/api/inbox', $filters));
        $this->checkOwner($request, $data);
        $this->checkActivity($data['activity'] ?? null);
        abort_unless(is_bool($data['replies'] ?? null), 503);

        return view('inbox', $data);
    }

    public function changeInbox(Request $request, ?int $item = null)
    {
        $input = Validator::make($request->post(), $item ? ['read' => ['required', 'boolean']] : ['replies' => ['required', 'boolean']])->validate();
        $data = $this->api->write('put', '/api/inbox'.($item ? "/$item" : ''), $input);
        $this->checkOwner($request, $data);
        abort_unless(($data['updated'] ?? null) === true, 503);

        return redirect()->route('inbox.index', $request->validate(['page' => self::PAGE]))
            ->with('notice', $item ? 'Read status updated.' : 'Reply preference updated.');
    }
}
