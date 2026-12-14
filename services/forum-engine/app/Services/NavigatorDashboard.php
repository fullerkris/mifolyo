<?php

namespace App\Services;

use App\Models\Community;
use App\Models\CommunityEvent;
use App\Models\Navigator;
use App\Models\NavigatorAnnotation;
use App\Models\PostTag;
use App\Models\Sphere;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NavigatorDashboard
{
    public const TEMPLATES = [
        'personal' => [['pins', 'library'], ['feed'], ['events', 'suggestions', 'activity']],
        'research' => [['library', 'pins'], ['sources', 'questions'], ['activity', 'events']],
        'community' => [['pins'], ['feed'], ['events', 'activity', 'suggestions']],
        'newsroom' => [['pins', 'activity'], ['feed', 'sources'], ['suggestions']],
        'learning' => [['library'], ['questions', 'feed'], ['events', 'suggestions']],
        'project' => [['pins', 'library'], ['sources', 'activity'], ['questions', 'events']],
        'blank' => [[], [], []],
    ];

    public const FEEDS = ['following', 'latest', 'trending'];

    public const WIDGETS = ['pins', 'library', 'sources', 'questions', 'feed', 'events', 'suggestions', 'activity'];

    public function __construct(private DiscussionSearch $search, private FeedService $feeds, private ActivityInbox $inbox) {}

    public static function defaults(string $template, array $interests = []): array
    {
        $spheres = $interests && $template !== 'blank'
            ? Sphere::whereIn('slug', $interests)->pluck('slug')->all() : [];

        return [
            'template' => $template, 'layout' => self::TEMPLATES[$template],
            'pins' => [], 'spheres' => $spheres, 'tags' => [], 'muted' => [],
            'feed' => $spheres && $template !== 'newsroom' ? 'following' : 'latest',
            'recommendations' => $template === 'blank' ? 'off' : 'regular',
        ];
    }

    private function boards(User $viewer): Builder
    {
        return Community::visibleTo($viewer)->where('is_nsfw', false);
    }

    public function customize(User $viewer, Navigator $workspace, array $input): void
    {
        $rules = [
            'revision' => ['required', 'integer', 'min:1'],
            'template' => ['sometimes', 'string', Rule::in(array_keys(self::TEMPLATES))],
        ];
        if (! isset($input['template'])) {
            $rules += [
                'layout' => ['present', 'array', 'list', 'size:3'],
                'layout.*' => ['array', 'list', 'max:8'],
                'layout.*.*' => ['required', 'string', 'distinct:strict', Rule::in(self::WIDGETS)],
                'feed' => ['required', Rule::in(self::FEEDS)],
                'recommendations' => ['required', Rule::in(['off', 'fewer', 'regular'])],
            ];
            foreach (['pins', 'spheres', 'tags', 'muted'] as $key) {
                $rules[$key] = ['present', 'array', 'list', 'max:24'];
                $rules[$key.'.*'] = ['required', 'string', 'distinct:strict',
                    'regex:'.(in_array($key, ['tags', 'muted']) ? PostTag::PATTERN : '/\A[a-z0-9_-]{1,140}\z/')];
            }
        }
        $data = Validator::make($input, $rules)->validate();
        abort_unless($workspace->dashboard_revision === (int) $data['revision'], 409);
        $settings = $workspace->dashboard ?? self::defaults('research');
        if (isset($data['template'])) {
            $settings['template'] = $data['template'];
            $settings['layout'] = self::TEMPLATES[$data['template']];
        } else {
            if ($this->boards($viewer)->whereIn('slug', $data['pins'])->count() !== count($data['pins'])
                || Sphere::whereIn('slug', $data['spheres'])->count() !== count($data['spheres'])) {
                throw ValidationException::withMessages(['pins' => 'Choose available communities and spheres.']);
            }
            foreach (['tags', 'muted'] as $key) {
                $data[$key] = array_values(array_unique(array_map(PostTag::normalize(...), $data[$key])));
            }
            $settings = Arr::except($data, 'revision') + $settings;
        }
        $workspace->dashboard = $settings;
        $workspace->dashboard_revision++;
        $workspace->save();
    }

    public function show(User $reader, Navigator $workspace, array $filters): array
    {
        $settings = $workspace->dashboard ?? self::defaults('research');
        $pins = $this->boards($reader)->whereIn('slug', $settings['pins'])->get(['name', 'slug'])
            ->sortBy(fn ($board) => array_search($board->slug, $settings['pins'], true))->values();
        $settings['pins'] = $pins->pluck('slug')->all();
        $spheres = Sphere::whereIn('slug', $settings['spheres'])->get(['name', 'slug']);
        $settings['spheres'] = $spheres->pluck('slug')->all();
        $data = [
            'settings' => $settings, 'revision' => $workspace->dashboard_revision, 'pins' => $pins, 'spheres' => $spheres,
        ];
        if ($filters['edit'] ?? false) {
            return $data + [
                'boards' => $this->boards($reader)->orderByDesc('member_count')->orderBy('name')->limit(100)->get(['name', 'slug']),
                'topics' => Sphere::orderBy('name')->limit(100)->get(['name', 'slug']),
            ];
        }
        $widgets = array_merge(...$settings['layout']);
        if (in_array('feed', $widgets) || in_array('suggestions', $widgets)) {
            $data += $this->discussionWidgets($reader, $settings, $filters, $widgets);
        }
        if (in_array('library', $widgets)) {
            $data['searches'] = $workspace->searches()->latest('id')->limit(5)->get(['id', 'navigator_id', 'label', 'scope', 'q', 'domains', 'communities', 'review_status', 'collection']);
        }
        if (in_array('sources', $widgets)) {
            $data['sources'] = $workspace->sources()->latest('updated_at')->latest('id')->limit(5)->get(['id', 'navigator_id', 'title', 'note', 'collection', 'review_status']);
        }
        if (in_array('questions', $widgets)) {
            $data['questions'] = NavigatorAnnotation::whereIn('navigator_source_id', $workspace->sources()->select('id')->toBase())
                ->whereNotNull('question')->where('resolved', false)->latest('id')->limit(5)->pluck('question');
        }
        if (in_array('events', $widgets)) {
            $data['events'] = CommunityEvent::visibleTo($reader)->selectedBy($workspace)->agenda()->with('community:id,name,slug')->limit(4)->get();
        }
        if (in_array('activity', $widgets)) {
            $data['activity'] = $this->inbox->page($reader, $workspace, 1, 5);
        }

        return $data;
    }

    private function discussionWidgets(User $reader, array $settings, array $filters, array $widgets): array
    {
        $posts = $this->search->visible($reader);
        if ($settings['muted']) {
            $posts->whereDoesntHave('tagLinks', fn ($q) => $q->whereIn('tag', $settings['muted']));
        }
        $following = (clone $posts)->where(fn ($q) => $q
            ->whereHas('community', fn ($b) => $b->whereIn('slug', $settings['pins']))
            ->orWhereHas('community.placements.sphere', fn ($s) => $s->whereIn('slug', $settings['spheres']))
            ->orWhereHas('tagLinks', fn ($t) => $t->whereIn('tag', $settings['tags'])));
        $data = [];
        if (in_array('feed', $widgets)) {
            $sort = $filters['feed'] ?? $settings['feed'];
            $feed = clone ($sort === 'following' ? $following : $posts);
            $this->feeds->applySort($feed, $sort === 'trending' ? 'hot' : 'new');
            $page = $feed->with(['community:id,name,slug,is_private', 'author:id,username,level', 'tagLinks'])
                ->paginate(8, ['id', 'community_id', 'author_user_id', 'content_type', 'title', 'body', 'comment_count', 'score', 'published_at', 'reading_url', 'source_url', 'is_locked', 'edited_at'], 'page', $filters['page'] ?? 1);
            $data['feed'] = [
                'sort' => $sort, 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'data' => $page->getCollection()->map(fn ($post) => $post->append('tags')),
            ];
        }
        $limit = ['off' => 0, 'fewer' => 2, 'regular' => 5][$settings['recommendations']];
        if ($limit && in_array('suggestions', $widgets)) {
            $boards = $this->boards($reader)->whereNotIn('slug', $settings['pins']);
            $focused = $settings['spheres'] || $settings['tags'] || $settings['pins'];
            if ($focused) {
                $boards->where(fn ($q) => $q->whereIn('id', (clone $following)->select('community_id'))
                    ->orWhereHas('placements.sphere', fn ($s) => $s->whereIn('slug', $settings['spheres']))
                    ->orWhereHas('placements', fn ($p) => $p->whereIn('sphere_id', fn ($related) => $related
                        ->from('community_placements')->select('sphere_id')
                        ->whereIn('community_id', $this->boards($reader)->whereIn('slug', $settings['pins'])->select('id')))));
            }
            $data['suggestions'] = $boards->orderByDesc('member_count')->orderBy('id')->limit($limit)->get(['name', 'slug']);
            $data['popular'] = array_slice($this->search->popularTags($focused ? $following : $posts), 0, $limit);
        }

        return $data;
    }
}
