<?php

namespace App\Http\Controllers;

use App\Services\ForumApi;
use App\Services\IndexedPages;
use App\Support\ForumSearch;
use App\Support\SearchContext;
use App\Support\SearchResultPresenter;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use MongoDB\Driver\Exception\Exception as MongoException;

class NavigatorController extends Controller
{
    private const DESTINATION = [
        'destination' => ['required', 'string', 'regex:/\A(?:new|[1-9][0-9]*)\z/'],
        'name' => ['exclude_unless:destination,new', 'nullable', 'string', 'max:80'],
    ];

    public function __construct(private ForumApi $forum) {}

    private function sourceFields(): array
    {
        return [
            'title' => ['required', 'string', 'max:300'],
            'collection' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:5000'],
            'review_status' => ['sometimes', 'string', Rule::in(array_keys(config('navigator.statuses')))],
        ];
    }

    private function privateFilters(): array
    {
        return [
            'q' => ['required_if:scope,indexed,combined', 'nullable', 'string', 'max:200', 'not_regex:/\x00/'],
            'scope' => ['required', 'string', Rule::in(array_keys(config('navigator.scopes')))],
            'collection' => ['exclude_if:scope,indexed,communities', 'nullable', 'string', 'max:80'],
            'review_status' => ['exclude_if:scope,indexed,communities', 'nullable', 'string', Rule::in(array_keys(config('navigator.statuses')))],
            'domains' => ['exclude_unless:scope,indexed,combined', 'nullable', 'string', 'max:2048'],
            'communities' => ['exclude_unless:scope,communities,combined', 'nullable', 'string', 'max:1200'],
        ];
    }

    private const LIMITS = [
        'domains' => ['nullable', 'array', 'list', 'min:1', 'max:8'],
        'domains.*' => ['required', 'string', 'distinct:ignore_case', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/i'],
        'communities' => ['nullable', 'array', 'list', 'min:1', 'max:8'],
        'communities.*' => ['required', 'string', 'distinct:strict', 'regex:/\A[a-z0-9_-]{1,140}\z/'],
    ];

    private function restrictions(array $fields): array
    {
        foreach (['domains', 'communities'] as $key) {
            if (isset($fields[$key])) {
                $fields[$key] = preg_split('/[\s,]+/', strtolower($fields[$key]), -1, PREG_SPLIT_NO_EMPTY);
            } else {
                unset($fields[$key]);
            }
        }
        Validator::make($fields, self::LIMITS)->validate();

        return $fields;
    }

    public function show(Request $request, ?int $navigator = null)
    {
        // Only accept research terms in a POST body, never via a web-search URL.
        $filters = $request->isMethod('POST') ? Validator::make($request->post() + ['scope' => 'all'], $this->privateFilters() + [
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ])->validate() : [];
        $filters = $this->restrictions($filters) + ['q' => '', 'scope' => 'all', 'page' => 1, 'collection' => null, 'review_status' => null];
        $workspaces = $this->forum->workspaces($request);
        $workspace = collect($workspaces)->firstWhere('id', $navigator ?? $request->session()->get('forum.navigator_id'));
        abort_if($navigator !== null && ! $workspace, 404);
        $workspace ??= $workspaces[0] ?? null;
        if ($navigator === null && $workspace && ($workspace['id'] === $request->session()->get('forum.navigator_id')
            || ($workspace['template'] ?? 'research') !== 'research')) {
            return redirect()->route('navigators.dashboard', $workspace['id']);
        }
        $results = $web = null;
        if ($workspace) {
            $id = $workspace['id'];
            $input = $filters;
            if (in_array($filters['scope'], ['indexed', 'combined'], true)) {
                try {
                    [$pages, $count] = app(IndexedPages::class)->search($filters['q'], (int) $filters['page'], 12, $filters['domains'] ?? []);
                    $web = ['data' => $pages, 'total' => $count];
                    if ($filters['scope'] === 'combined') {
                        $input['web_urls'] = array_map(fn ($item) => SearchResultPresenter::isSourceUrl($item['_id']) ? $item['_id'] : null, $pages);
                    }
                } catch (MongoException|QueryException) {
                    $web = ['unavailable' => true, 'total' => 0, 'data' => []];
                }
            }
            $results = $this->data($request, 'post', "/api/navigators/$id/search", $input);
            $results += ['searches' => [], 'discussions' => []];
            abort_unless(($results['navigator_id'] ?? null) === $id && is_array($results['sources'] ?? null)
                && array_is_list($results['sources']) && is_int($results['total'] ?? null)
                && ($results['page'] ?? null) === (int) $filters['page'] && is_int($results['last_page'] ?? null), 503);
            foreach ($results['sources'] as $source) {
                abort_unless(($source['navigator_id'] ?? null) === $id && is_int($source['id'] ?? null)
                    && is_int($source['revision'] ?? null) && is_string($source['title'] ?? null)
                    && is_string($source['source_url'] ?? null) && is_string($source['created_at'] ?? null)
                    && array_key_exists('note', $source) && is_string($source['note'] ?? '')
                    && array_key_exists('collection', $source) && is_string($source['collection'] ?? ''), 503);
            }
            $this->validateResearch($results);
            if (in_array($filters['scope'], ['combined', 'communities'], true)) {
                abort_unless(is_array($results['forum'] ?? null), 503);
                ForumSearch::checkPage($results['forum'], $request->session()->get('forum.user.id'), (int) $filters['page'], $filters['communities'] ?? null);
            } else {
                unset($results['forum']);
            }
            if (in_array($filters['scope'], ['communities', 'indexed'], true)) {
                abort_unless($results['sources'] === [] && $results['total'] === 0, 503);
            }
            if ($filters['scope'] === 'combined') {
                $matches = $results['web_matches'] ?? null;
                abort_unless(is_array($matches) && array_is_list($matches) && count($matches) === count($web['data']), 503);
                $ids = array_column($results['sources'], 'id');
                foreach (array_merge($matches, array_column($results['forum']['data'], 'saved_source')) as $match) {
                    abort_unless($match === null || (is_int($match['id'] ?? null) && $match['id'] > 0
                        && is_int($match['page'] ?? null) && $match['page'] > 0 && $match['page'] <= $results['last_page']
                        && ($match['page'] !== $results['page'] || in_array($match['id'], $ids, true))), 503);
                }
                $web['matches'] = $matches;
            }
            $results['last_page'] = max($results['last_page'], $results['forum']['last_page'] ?? 1, (int) ceil(($web['total'] ?? 0) / 12));
            $request->session()->put('forum.navigator_id', $id);
        }

        return view('navigator', compact('workspaces', 'workspace', 'results', 'filters', 'web'));
    }

    public function store(Request $request)
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'template' => ['sometimes', 'string', Rule::in(config('navigator.templates'))],
            'copy_interests' => ['sometimes', 'boolean'],
        ]);
        $workspace = $this->data($request, 'post', '/api/navigators', $input);
        abort_unless(is_int($workspace['id'] ?? null) && is_string($workspace['name'] ?? null), 503);

        return redirect()->route(isset($input['template']) ? 'navigators.dashboard' : 'navigators.show', $workspace['id'])
            ->with('notice', 'Navigator created.');
    }

    public function manage(Request $request, int $navigator)
    {
        $path = "/api/navigators/$navigator";
        if ($request->isMethod('DELETE')) {
            $result = $this->data($request, 'delete', $path);
            abort_unless(($result['id'] ?? null) === $navigator && ($result['deleted'] ?? null) === true, 503);

            return redirect()->route('navigators.index')->with('notice', 'Empty Navigator deleted.');
        }
        $input = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $result = $this->data($request, 'put', $path, $input);
        abort_unless(($result['id'] ?? null) === $navigator && is_string($result['name'] ?? null), 503);

        return redirect()->route('navigators.show', $navigator)->with('notice', 'Navigator renamed.');
    }

    public function prepare(Request $request)
    {
        $fields = $request->validate([
            'source_url' => ['required', 'string'], 'title' => $this->sourceFields()['title'],
            'excerpt' => ['nullable', 'string', 'max:3000'],
        ]);
        abort_unless($this->validSource($fields['source_url']), 422);

        return $this->saveForm($request, $fields);
    }

    public function save(Request $request)
    {
        $fields = Validator::make($request->post(), $this->sourceFields() + self::DESTINATION + [
            'source_url' => ['required', 'string'],
            'watch' => ['sometimes', 'boolean'],
            'passage' => ['nullable', 'string', 'max:3000'],
            'accessed_on' => ['exclude_without:passage', 'nullable', 'date_format:Y-m-d'],
        ])->validate();
        abort_unless($this->validSource($fields['source_url']), 422);
        $new = $fields['destination'] === 'new';
        if ($new && ! isset($fields['name'])) {
            return $this->saveForm($request, $fields, 'Enter a name for your new Navigator.');
        }
        $input = Arr::except($fields, ['destination']);
        if (! $new) {
            $input['navigator_id'] = (int) $fields['destination'];
        }
        $this->keepDraft($request, $input);
        $response = $this->forum->call($request, 'post', '/api/navigator-sources', $input);
        if ($response->status() === 422) {
            return $this->saveForm($request, $fields, $response->json('errors.name')
                ? 'That name is in use. Select the existing Navigator or choose another name.'
                : 'Check your source URL, title and note before saving.');
        }
        $result = $this->forum->data($response);
        $id = $result['navigator_id'] ?? null;
        abort_unless(is_int($id) && ($new || $id === $input['navigator_id'])
            && is_int($result['id'] ?? null) && is_bool($result['created'] ?? null), 503);
        if (! $result['created']) {
            if ($input['watch'] ?? false) {
                return redirect()->route('navigators.show', $id)->with('notice', 'Already saved. Watching for new discussions.');
            }

            return $this->saveForm($request, $fields, 'Already saved in this Navigator. Your existing note is unchanged.', $id);
        }

        return redirect()->route('navigators.show', $id)->with('notice', ($input['watch'] ?? false) ? 'Source saved privately. Watching for new discussions.' : 'Source saved privately.')
            ->with('navigator_return', SearchContext::url($request->input('from')));
    }

    public function changeSource(Request $request, int $navigator, int $source)
    {
        $delete = $request->isMethod('DELETE');
        $input = $request->validate(['revision' => ['required', 'integer', 'min:1']] + ($delete ? [] : $this->sourceFields()));
        $this->keepDraft($request, $input);
        $result = $this->data($request, $delete ? 'delete' : 'put', "/api/navigators/$navigator/sources/$source", $input);
        abort_unless(($result['id'] ?? null) === $source && ($result['navigator_id'] ?? null) === $navigator
            && ($result['deleted'] ?? null) === $delete && ($delete || ($result['revision'] ?? null) === (int) $input['revision'] + 1), 503);

        return redirect()->route('navigators.show', $navigator)
            ->with('notice', $delete ? 'Source and note removed from this Navigator.' : 'Changes saved.');
    }

    public function annotation(Request $request, int $navigator, int $source, ?int $annotation = null)
    {
        $delete = $request->isMethod('DELETE');
        $input = $request->validate(['revision' => ['required', 'integer', 'min:1']] + ($delete ? [] : [
            'passage' => ['required_without_all:commentary,question', 'nullable', 'string', 'max:3000'],
            'commentary' => ['nullable', 'string', 'max:5000'],
            'question' => ['nullable', 'string', 'max:500'],
            'resolved' => ['sometimes', 'boolean'],
            'accessed_on' => ['required', 'date_format:Y-m-d'],
        ]));
        $this->keepDraft($request, $input);
        $path = "/api/navigators/$navigator/sources/$source/annotations".($annotation === null ? '' : "/$annotation");
        $result = $this->data($request, strtolower($request->method()), $path, $input);
        abort_unless(($result['source_id'] ?? null) === $source && ($result['navigator_id'] ?? null) === $navigator
            && is_int($result['id'] ?? null) && ($annotation === null || $result['id'] === $annotation)
            && ($result['deleted'] ?? null) === $delete && ($result['revision'] ?? null) === (int) $input['revision'] + 1, 503);

        return redirect()->route('navigators.show', $navigator)->withFragment("saved-$source")
            ->with('notice', $delete ? 'Annotation removed.' : 'Annotation saved.');
    }

    // For recovery on a failed write, keep validated text in this request only.
    private function keepDraft(Request $request, array $input): void
    {
        $lines = array_filter(Arr::only($input, ['note', 'passage', 'commentary', 'question']), 'is_string');
        if ($lines) {
            $request->attributes->set('navigator_note', implode("\n\n", $lines));
        }
    }

    public function prepareBookmark(Request $request)
    {
        $fields = $request->validate($request->has('post_id')
            ? ['post_id' => ['required', 'integer', 'min:1']] : $this->externalFilters());

        return $this->bookmarkForm($request, $fields);
    }

    private function bookmarkForm(Request $request, array $fields, ?string $error = null)
    {
        if (isset($fields['post_id'])) {
            $post = $this->data($request, 'get', '/api/posts/'.(int) $fields['post_id']);
            abort_if(! empty($post['author_deleted_at']) || ! empty($post['is_removed']), 404);
            abort_unless(($post['id'] ?? null) === (int) $fields['post_id'] && is_string($post['title'] ?? null), 503);
            $fields['title'] = $post['title'];
        }
        $workspaces = $this->forum->workspaces($request);

        return response()->view('navigator-bookmark', compact('workspaces', 'fields', 'error'), $error ? 422 : 200);
    }

    private function externalFilters(): array
    {
        return [
            'scope' => ['required', 'string', Rule::in(array_keys(config('navigator.external')))],
            'q' => ['required', 'string', 'max:500'],
            'collection' => ['prohibited'],
            'review_status' => ['prohibited'],
            'domains' => ['prohibited'],
            'communities' => ['prohibited'],
        ];
    }

    public function bookmark(Request $request)
    {
        $discussion = $request->routeIs('navigators.discussions.store');
        if ($discussion) {
            $rules = ['post_id' => ['required', 'integer', 'min:1']];
        } else {
            $rules = in_array($request->input('scope'), array_keys(config('navigator.external')), true)
                ? $this->externalFilters() : $this->privateFilters();
            $rules['label'] = ['required', 'string', 'max:80'];
        }
        $fields = $request->validate(self::DESTINATION + $rules);
        if (! $discussion && ! isset(config('navigator.external')[$fields['scope']])) {
            $fields = $this->restrictions($fields);
        }
        $input = $fields;
        if ($input['destination'] !== 'new') {
            $input['navigator_id'] = (int) $input['destination'];
        } elseif (! isset($input['name'])) {
            return $this->bookmarkForm($request, $fields, 'Enter a name for your new Navigator.');
        }
        unset($input['destination']);
        $path = $discussion ? '/api/navigator-discussions' : '/api/navigator-searches';
        $response = $this->forum->call($request, 'post', $path, $input);
        if ($response->status() === 422) {
            return $this->bookmarkForm($request, $fields, $response->json('errors.name')
                ? 'That name is in use. Select the existing Navigator or choose another name.'
                : 'Choose a different search name in this Navigator.');
        }
        $result = $this->forum->data($response);
        $id = $result['navigator_id'] ?? null;
        abort_unless(is_int($id) && ($input['navigator_id'] ?? $id) === $id && is_int($result['id'] ?? null), 503);
        if ($discussion) {
            abort_unless(($result['post_id'] ?? null) === (int) $input['post_id'] && is_bool($result['created'] ?? null), 503);
        }

        return redirect()->route('navigators.show', $id)
            ->with('notice', $discussion ? ($result['created'] ? 'Discussion saved.' : 'Discussion already saved.') : 'Search saved.')
            ->with('navigator_panel', $discussion ? 'discussions' : 'searches');
    }

    public function manageBookmark(Request $request, int $navigator, int $item)
    {
        $panel = $request->routeIs('navigators.discussions.manage') ? 'discussions' : 'searches';
        $delete = $request->isMethod('DELETE');
        $input = $delete ? [] : $request->validate(['label' => ['required', 'string', 'max:80']]);
        $result = $this->data($request, $delete ? 'delete' : 'put', "/api/navigators/$navigator/$panel/$item", $input);
        abort_unless(($result['id'] ?? null) === $item && ($result['navigator_id'] ?? null) === $navigator
            && ($result['deleted'] ?? null) === $delete, 503);

        return redirect()->route('navigators.show', $navigator)->with('navigator_panel', $panel)
            ->with('notice', $delete ? 'Removed from this Navigator.' : 'Saved search renamed.');
    }

    private function validateResearch(array $results): void
    {
        $scopes = array_keys(config('navigator.scopes') + config('navigator.external'));
        $statuses = array_keys(config('navigator.statuses'));
        $validator = Validator::make($results, [
            'searches' => ['array', 'list'],
            'searches.*.id' => ['required', 'integer', 'min:1'],
            'searches.*.navigator_id' => ['required', 'integer', Rule::in([$results['navigator_id']])],
            'searches.*.label' => ['required', 'string'],
            'searches.*.scope' => ['required', 'string', Rule::in($scopes)],
            'searches.*.q' => ['nullable', 'string'],
            'searches.*.collection' => ['nullable', 'string'],
            'searches.*.review_status' => ['nullable', 'string', Rule::in($statuses)],
            'discussions' => ['array', 'list'],
            'discussions.*.id' => ['required', 'integer', 'min:1'],
            'discussions.*.navigator_id' => ['required', 'integer', Rule::in([$results['navigator_id']])],
            'discussions.*.post_id' => ['present', 'nullable', 'integer', 'min:1'],
            'discussions.*.title' => ['present', 'nullable', 'string'],
            'sources.*.review_status' => ['string', Rule::in($statuses)],
            'sources.*.annotations' => ['array', 'list'],
            'sources.*.annotations.*.id' => ['required', 'integer', 'min:1'],
            'sources.*.annotations.*.accessed_on' => ['required', 'date_format:Y-m-d'],
            'sources.*.annotations.*.passage' => ['present', 'nullable', 'string'],
            'sources.*.annotations.*.commentary' => ['present', 'nullable', 'string'],
            'sources.*.annotations.*.question' => ['present', 'nullable', 'string'],
            'sources.*.annotations.*.resolved' => ['present', 'boolean'],
        ]);
        abort_if($validator->fails(), 503);
        foreach ($results['searches'] as $search) {
            abort_if(Validator::make($search, self::LIMITS)->fails(), 503);
            $scope = $search['scope'];
            abort_if((isset($search['domains']) && ! in_array($scope, ['indexed', 'combined'], true))
                || (isset($search['communities']) && ! in_array($scope, ['communities', 'combined'], true))
                || (in_array($scope, ['indexed', 'communities'], true) && (isset($search['review_status']) || isset($search['collection'])))
                || (in_array($scope, ['combined', 'indexed'], true) && blank($search['q'] ?? null)), 503);
            if (isset(config('navigator.external')[$search['scope']])) {
                abort_if(Validator::make($search, $this->externalFilters())->fails(), 503);
            }
        }
        foreach ($results['sources'] as $source) {
            foreach ($source['annotations'] ?? [] as $entry) {
                abort_unless(($entry['navigator_source_id'] ?? null) === $source['id'], 503);
            }
        }
    }

    private function saveForm(Request $request, array $fields, ?string $error = null, ?int $existing = null)
    {
        $workspaces = $this->forum->workspaces($request);
        $from = SearchContext::url($request->input('from'));

        return view('navigator-save', compact('fields', 'workspaces', 'from', 'error', 'existing'));
    }

    private function validSource(string $url): bool
    {
        return SearchResultPresenter::isSourceUrl($url) && parse_url($url, PHP_URL_USER) === null;
    }

    private function data(Request $request, string $method, string $path, array $input = []): array
    {
        $response = $this->forum->call($request, $method, $path, $input);
        if (in_array($response->status(), [409, 422], true)) {
            abort($response->status());
        }

        return $this->forum->data($response);
    }
}
