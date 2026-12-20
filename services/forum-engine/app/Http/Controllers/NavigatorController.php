<?php

namespace App\Http\Controllers;

use App\Models\Navigator;
use App\Models\NavigatorDiscussion;
use App\Models\NavigatorSearch;
use App\Models\NavigatorSource;
use App\Models\UrlWatch;
use App\Models\User;
use App\Rules\SourceUrlV1;
use App\Services\DiscussionSearch;
use App\Services\NavigatorDashboard;
use App\Support\SourceUrlNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NavigatorController extends Controller
{
    private const DESTINATION = [
        'navigator_id' => ['required_without:name', 'prohibits:name', 'integer', 'min:1'],
        'name' => ['required_without:navigator_id', 'string', 'max:80'],
    ];

    private function sourceFields(): array
    {
        return [
            'title' => ['required', 'string', 'max:300'],
            'collection' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:5000'],
            'review_status' => ['sometimes', 'string', Rule::in(NavigatorSource::STATUSES)],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $workspaces = Navigator::query()->where('user_id', $request->user('api')->id)
            ->select('id', 'name', 'dashboard')->withCount('sources')
            ->withExists(['calendarEntries', 'watches' => fn ($q) => $q->where('origin', '!=', 'muted')])
            ->orderBy('id')->get();
        $collections = NavigatorSource::query()->whereIn('navigator_id', $workspaces->modelKeys())
            ->whereNotNull('collection')->distinct()->orderBy('collection')
            ->get(['navigator_id', 'collection'])->groupBy('navigator_id');
        foreach ($workspaces as $workspace) {
            $workspace->template = $workspace->dashboard['template'] ?? 'research';
            unset($workspace->dashboard);
            $workspace->collections = $collections->get($workspace->id, collect())->pluck('collection');
        }

        return $this->result($workspaces->toArray());
    }

    // Accept private filters only in the request body.
    public function search(Request $request, int $navigator, DiscussionSearch $search): JsonResponse
    {
        $input = Validator::make($request->post(), [
            'q' => ['required_if:scope,indexed,combined', 'nullable', 'string', 'max:200', 'not_regex:/\x00/'],
            'scope' => ['sometimes', 'string', Rule::in(NavigatorSearch::PRIVATE_SCOPES)],
            'review_status' => ['prohibited_if:scope,indexed,communities', 'nullable', 'string', Rule::in(NavigatorSource::STATUSES)],
            'collection' => ['prohibited_if:scope,indexed,communities', 'nullable', 'string', 'max:80'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'web_urls' => ['prohibited_unless:scope,combined', 'array', 'list', 'max:12'],
            'web_urls.*' => ['nullable', 'string', 'max:2048'],
        ] + NavigatorSearch::RESTRICTIONS)->validate();
        $workspace = $this->owned($request->user('api'), $navigator);
        $scope = $input['scope'] ?? 'all';
        $number = (int) ($input['page'] ?? 1);
        $page = in_array($scope, ['communities', 'indexed'], true) ? null : $workspace->sources()->matching($input)
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(12, [
                'id', 'navigator_id', 'title', 'source_url', 'source_url_hash', 'collection', 'note', 'review_status', 'revision', 'created_at',
            ], 'page', $number);
        if ($page && $page->count()) {
            $watches = $workspace->watches()->where('origin', '!=', 'muted')
                ->whereIn('source_url_hash', $page->pluck('source_url_hash'))->pluck('id', 'source_url_hash');
            foreach ($page as $item) {
                $item->watch_id = $watches->get($item->source_url_hash);
                unset($item->source_url_hash);
            }
        }

        $forum = in_array($scope, ['combined', 'communities'], true)
            ? $search->results($request->user('api'), $input, false) : null;
        $matches = [];
        if ($scope === 'combined') {
            $web = $input['web_urls'] ?? [];
            $urls = array_merge($web, $forum['data']->pluck('source_url')->all());
            $related = $workspace->relatedSources($input, $urls, $page->perPage());
            $matches = array_slice($related, 0, count($web));
            $forum['data'] = $forum['data']->map(fn ($post, $index) => $post + ['saved_source' => $related[count($web) + $index]]);
        }

        return $this->result([
            'navigator_id' => $workspace->id, 'sources' => $page?->items() ?? [],
            'total' => $page?->total() ?? 0, 'page' => $number, 'last_page' => $page?->lastPage() ?? 1,
            'forum' => $forum, 'web_matches' => $matches,
            'searches' => $workspace->searches()->latest('id')->get(['id', 'navigator_id', 'label', 'q', 'scope', 'collection', 'review_status', 'domains', 'communities']),
            'discussions' => $workspace->discussionBookmarks(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'template' => ['sometimes', 'string', Rule::in(array_keys(NavigatorDashboard::TEMPLATES))],
            'copy_interests' => ['sometimes', 'boolean'],
        ]);

        return DB::transaction(function () use ($request, $input) {
            $owner = $this->lockOwner($request);
            $workspace = $this->named($owner, $input['name']);
            $workspace->dashboard = NavigatorDashboard::defaults($input['template'] ?? 'research',
                ($input['copy_interests'] ?? false) ? ($owner->interests ?? []) : []);
            $workspace->save();

            return $this->result($workspace->only('id', 'name'), 201);
        }, 3);
    }

    public function rename(Request $request, int $navigator): JsonResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:80']]);

        return DB::transaction(function () use ($request, $input, $navigator) {
            $owner = $this->lockOwner($request);
            $workspace = $this->named($owner, $input['name'], $this->owned($owner, $navigator));

            return $this->result($workspace->only('id', 'name'));
        }, 3);
    }

    public function destroy(Request $request, int $navigator): JsonResponse
    {
        return DB::transaction(function () use ($request, $navigator) {
            $workspace = $this->owned($this->lockOwner($request), $navigator);
            abort_if($workspace->sources()->exists() || $workspace->searches()->exists()
                || $workspace->discussions()->exists() || $workspace->calendarEntries()->exists()
                || $workspace->watches()->where('origin', '!=', 'muted')->exists(), 409, 'Only empty Navigators can be deleted.');
            $workspace->delete();

            return $this->result(['id' => $navigator, 'deleted' => true]);
        }, 3);
    }

    public function saveSource(Request $request): JsonResponse
    {
        $input = Validator::make($request->post(), $this->sourceFields() + self::DESTINATION + [
            'source_url' => ['bail', 'required', 'string', new SourceUrlV1],
            'watch' => ['sometimes', 'boolean'],
            'passage' => ['nullable', 'string', 'max:3000'],
            'accessed_on' => ['exclude_without:passage', 'nullable', 'date_format:Y-m-d'],
        ])->validate();
        $identity = SourceUrlNormalizer::normalizeV1($input['source_url']);

        return DB::transaction(function () use ($request, $input, $identity) {
            // First save can create its destination atomically. Replays never overwrite a note.
            $workspace = $this->destination($request, $input);
            if ($input['watch'] ?? false) {
                UrlWatch::set($workspace, $input['source_url'], 'explicit');
            }
            $source = $workspace->sources()->where('source_url_hash', $identity['source_url_hash'])->first();
            if ($source) {
                return $this->result($source->only('id', 'navigator_id') + ['created' => false]);
            }
            $source = $workspace->sources()->make(Arr::only($input, array_keys($this->sourceFields())));
            // Preserve the exact reading link, including its fragment, alongside the V1 identity.
            $source->source_url = $input['source_url'];
            $source->source_url_hash = $identity['source_url_hash'];
            $source->save();
            if (isset($input['passage'])) {
                $source->annotations()->create([
                    'passage' => $input['passage'], 'accessed_on' => $input['accessed_on'] ?? today()->toDateString(),
                ]);
            }

            return $this->result($source->only('id', 'navigator_id') + ['created' => true], 201);
        }, 3);
    }

    private function destination(Request $request, array $input): Navigator
    {
        $owner = $this->lockOwner($request);

        return isset($input['name'])
            ? $this->named($owner, $input['name'])
            : $this->owned($owner, (int) $input['navigator_id']);
    }

    public function changeSource(Request $request, int $navigator, int $source): JsonResponse
    {
        $delete = $request->isMethod('delete');
        $input = $request->validate(['revision' => ['required', 'integer', 'min:1']] + ($delete ? [] : $this->sourceFields()));

        return DB::transaction(function () use ($request, $navigator, $source, $input, $delete) {
            $workspace = $this->owned($this->lockOwner($request), $navigator);
            $item = $workspace->sources()->findOrFail($source);
            abort_if($item->revision !== (int) $input['revision'], 409, 'Review the latest note before changing it.');
            if ($delete) {
                $item->delete();
            } else {
                $item->fill(Arr::except($input, 'revision'));
                $item->revision++;
                $item->save();
            }

            return $this->result($item->only('id', 'navigator_id', 'revision') + ['deleted' => $delete]);
        }, 3);
    }

    public function annotation(Request $request, int $navigator, int $source, ?int $annotation = null): JsonResponse
    {
        $delete = $request->isMethod('delete');
        $input = $request->validate(['revision' => ['required', 'integer', 'min:1']] + ($delete ? [] : [
            'passage' => ['required_without_all:commentary,question', 'nullable', 'string', 'max:3000'],
            'commentary' => ['nullable', 'string', 'max:5000'],
            'question' => ['nullable', 'string', 'max:500'],
            'resolved' => ['sometimes', 'boolean'],
            'accessed_on' => ['required', 'date_format:Y-m-d'],
        ]));

        return DB::transaction(function () use ($request, $navigator, $source, $annotation, $input, $delete) {
            $workspace = $this->owned($this->lockOwner($request), $navigator);
            $item = $workspace->sources()->findOrFail($source);
            // The revision covers the source and all its annotations, including stale source deletes.
            abort_if($item->revision !== (int) $input['revision'], 409);
            $entry = $annotation === null ? $item->annotations()->make() : $item->annotations()->findOrFail($annotation);
            if ($delete) {
                $entry->delete();
            } else {
                $entry->fill([
                    'passage' => $input['passage'] ?? null, 'commentary' => $input['commentary'] ?? null,
                    'question' => $input['question'] ?? null, 'accessed_on' => $input['accessed_on'],
                    'resolved' => isset($input['question']) && ($input['resolved'] ?? false),
                ])->save();
            }
            $item->revision++;
            $item->save();

            return $this->result([
                'navigator_id' => $navigator, 'source_id' => $source, 'id' => $entry->id,
                'revision' => $item->revision, 'deleted' => $delete,
            ], $annotation === null ? 201 : 200);
        }, 3);
    }

    public function savedSearch(Request $request, ?int $navigator = null, ?int $search = null): JsonResponse
    {
        $delete = $request->isMethod('delete');
        $rules = $delete ? [] : ['label' => ['required', 'string', 'max:80']];
        if ($search === null) {
            $public = in_array($request->input('scope'), NavigatorSearch::PUBLIC_SCOPES, true);
            $library = ! $public && ! in_array($request->input('scope'), ['indexed', 'communities'], true);
            $rules += self::DESTINATION + NavigatorSearch::RESTRICTIONS + [
                'scope' => ['required', 'string', Rule::in([...NavigatorSearch::PRIVATE_SCOPES, ...NavigatorSearch::PUBLIC_SCOPES])],
                'q' => ['required_if:scope,indexed,combined', $public ? 'required' : 'nullable', 'string', $public ? 'max:500' : 'max:200', 'not_regex:/\x00/'],
                'collection' => $library ? ['nullable', 'string', 'max:80'] : ['prohibited'],
                'review_status' => $library ? ['nullable', 'string', Rule::in(NavigatorSource::STATUSES)] : ['prohibited'],
            ];
        }
        $input = $request->validate($rules);

        return DB::transaction(function () use ($request, $navigator, $search, $input, $delete) {
            $workspace = $navigator === null ? $this->destination($request, $input) : $this->owned($this->lockOwner($request), $navigator);
            $item = $search === null
                ? $workspace->searches()->make(Arr::only($input, ['q', 'scope', 'collection', 'review_status', 'domains', 'communities']))
                : $workspace->searches()->findOrFail($search);
            if ($delete) {
                $item->delete();
            } else {
                $item->label = Str::squish($input['label']);
                $item->label_key = hash('sha256', mb_strtolower($item->label));
                $duplicate = $workspace->searches()->where('label_key', $item->label_key)
                    ->when($search !== null, fn ($query) => $query->whereKeyNot($search))->exists();
                if ($item->label === '' || $duplicate) {
                    throw ValidationException::withMessages(['label' => 'Choose a distinct saved search name.']);
                }
                $item->save();
            }

            return $this->result($item->only('id', 'navigator_id') + ['deleted' => $delete], $search === null ? 201 : 200);
        }, 3);
    }

    public function saveDiscussion(Request $request): JsonResponse
    {
        $input = $request->validate(self::DESTINATION + ['post_id' => ['required', 'integer', 'min:1']]);

        return DB::transaction(function () use ($request, $input) {
            $workspace = $this->destination($request, $input);
            $post = NavigatorDiscussion::readablePosts($workspace->user_id)->findOrFail($input['post_id']);
            $bookmark = $workspace->discussions()->where('post_id', $post->id)->first();
            if (! $bookmark) {
                $bookmark = $workspace->discussions()->make();
                $bookmark->post_id = $post->id;
                $bookmark->save();
            }

            return $this->result($bookmark->only('id', 'navigator_id', 'post_id') + ['created' => $bookmark->wasRecentlyCreated],
                $bookmark->wasRecentlyCreated ? 201 : 200);
        }, 3);
    }

    public function removeDiscussion(Request $request, int $navigator, int $bookmark): JsonResponse
    {
        return DB::transaction(function () use ($request, $navigator, $bookmark) {
            $workspace = $this->owned($this->lockOwner($request), $navigator);
            $workspace->discussions()->findOrFail($bookmark)->delete();

            return $this->result(['id' => $bookmark, 'navigator_id' => $navigator, 'deleted' => true]);
        }, 3);
    }

    private function owned(User $user, int $id): Navigator
    {
        return Navigator::query()->where('user_id', $user->id)->findOrFail($id);
    }

    private function named(User $owner, string $name, ?Navigator $existing = null): Navigator
    {
        $name = Str::squish($name);
        $key = hash('sha256', mb_strtolower($name));
        $sameName = Navigator::query()->where('user_id', $owner->id)->where('name_key', $key);
        if ($existing) {
            $sameName->whereKeyNot($existing->id);
        }
        if ($name === '' || $sameName->exists()) {
            throw ValidationException::withMessages(['name' => 'Choose a distinct Navigator name.']);
        }
        $workspace = $existing ?? new Navigator;
        $workspace->user_id = $owner->id;
        $workspace->name = $name;
        $workspace->name_key = $key;
        $workspace->save();

        return $workspace;
    }

    // Serialize private writes with each other, token rotation and account deletion.
    private function lockOwner(Request $request): User
    {
        $owner = User::query()->lockForUpdate()->find($request->user('api')->id);
        abort_unless($owner && $owner->api_token && $request->bearerToken()
            && hash_equals($owner->api_token, hash('sha256', $request->bearerToken()))
            && ! $owner->api_token_expires_at?->isPast(), 401);

        return $owner;
    }

    private function result(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
