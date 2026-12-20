<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use App\Services\ForumApi;
use App\Services\ResearchGraph;
use App\Support\Bibliography;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ResearchPageController extends Controller
{
    public function __construct(private CommunityApi $api, private ForumApi $forum) {}

    private function check(Request $request, int $navigator, array $result): void
    {
        abort_unless(($result['navigator_id'] ?? null) === $navigator
            && ($result['viewer_id'] ?? null) === $request->session()->get('forum.user.id'), 503);
    }

    private function catalog(Request $request, int $navigator, array $filters): array
    {
        $result = $this->api->write('post', "/api/navigators/$navigator/citations", $filters);
        $this->check($request, $navigator, $result);
        $sources = $result['sources'] ?? null;
        abort_unless(is_array($sources) && array_is_list($sources), 503);
        foreach ($sources as $item) {
            abort_unless(is_int($item['id'] ?? null) && is_int($item['revision'] ?? null)
                && is_bool($item['reviewed'] ?? null) && is_string($item['collection'] ?? '')
                && (! isset($filters['collection']) || ($item['collection'] ?? null) === $filters['collection']), 503);
            Bibliography::check($item['reference'] ?? null);
        }
        if (isset($filters['sources'])) {
            $ids = array_column($sources, 'id');
            abort_unless(count($ids) === count($filters['sources']) && ! array_diff($filters['sources'], $ids), 503);
        }

        return $sources;
    }

    public function show(Request $request, int $navigator)
    {
        $workspaces = $this->forum->workspaces($request);
        $workspace = collect($workspaces)->firstWhere('id', $navigator);
        abort_unless($workspace, 404);
        $tab = match (true) {
            $request->routeIs('navigators.map') => 'map',
            $request->routeIs('navigators.sharing') => 'sharing',
            default => 'citations',
        };
        $filters = Validator::make($request->post(), [
            'collection' => ['nullable', 'string', 'max:80'], 'focus' => ['nullable', 'string', 'max:40'],
            'style' => ['sometimes', Rule::in(array_keys(Bibliography::STYLES))],
        ])->validate();
        if ($tab === 'map') {
            $result = $this->api->read("/api/navigators/$navigator/map");
            $this->check($request, $navigator, $result);
            $data = ResearchGraph::present($result, $filters['focus'] ?? $request->session()->get("map_focus.$navigator"));
        } else {
            $data = ['sources' => $this->catalog($request, $navigator, Arr::only($filters, 'collection'))];
            if ($tab === 'sharing') {
                $data += LibraryPageController::directory($request, $this->api);
            }
        }
        $request->session()->put('forum.navigator_id', $navigator);

        return view('dashboard', compact('workspaces', 'workspace', 'tab', 'filters', 'data'));
    }

    public function review(Request $request, int $navigator, int $source)
    {
        $delete = $request->isMethod('delete');
        $input = Validator::make($request->post(), ['revision' => ['required', 'integer', 'min:1']] + ($delete ? [] : [
            'title' => ['required', 'string', 'max:300'], 'authors' => ['nullable', 'string', 'max:500'],
            'publisher' => ['nullable', 'string', 'max:200'], 'published' => ['nullable', 'date_format:Y,Y-m-d'],
            'doi' => ['nullable', 'string', 'max:255'], 'isbn' => ['nullable', 'string', 'max:24'],
            'accessed' => ['nullable', 'date_format:Y-m-d'],
        ]))->validate();
        $result = $this->api->write($delete ? 'delete' : 'put', "/api/navigators/$navigator/sources/$source/citation", $input);
        $this->check($request, $navigator, $result);
        abort_unless(($result['id'] ?? null) === $source && ($result['revision'] ?? null) === (int) $input['revision'] + 1, 503);

        return redirect()->route('navigators.citations', $navigator)->withFragment("citation-$source")
            ->with('notice', $delete ? 'Citation reset.' : 'Citation reviewed and saved.');
    }

    public function export(Request $request, int $navigator)
    {
        $input = Validator::make($request->post(), [
            'format' => ['required', 'in:md,txt,bib,ris'], 'style' => ['required', Rule::in(array_keys(Bibliography::STYLES))],
            'sources' => ['required', 'array', 'list', 'max:500'], 'sources.*' => ['required', 'integer', 'distinct', 'min:1'],
        ])->validate();
        $sources = $this->catalog($request, $navigator, Arr::only($input, 'sources'));
        abort_if(in_array(false, array_column($sources, 'reviewed'), true), 422);
        $format = $input['format'];
        $refs = array_column($sources, 'reference');
        usort($refs, fn ($a, $b) => strcasecmp($a['authors'] ?? $a['title'], $b['authors'] ?? $b['title']));

        return response(Bibliography::export($refs, $format, $input['style']), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="references.'.$format.'"',
        ]);
    }

    public function link(Request $request, int $navigator, ?int $link = null)
    {
        $input = $link ? [] : Validator::make($request->post(), [
            'origin' => ['required', 'string', 'different:target', 'max:40'], 'target' => ['required', 'string', 'max:40'],
            'relation' => ['required', Rule::in(array_keys(ResearchGraph::RELATIONS))], 'reason' => ['nullable', 'string', 'max:500'],
        ])->validate();
        $result = $this->api->write($link ? 'delete' : 'post', "/api/navigators/$navigator/links".($link ? "/$link" : ''), $input);
        $this->check($request, $navigator, $result);
        abort_unless(is_int($result['id'] ?? null) && (! $link || $result['id'] === $link), 503);

        $redirect = redirect()->route('navigators.map', $navigator);
        if (! $link) {
            $redirect->with("map_focus.$navigator", $input['origin']);
        }

        return $redirect->with('notice', $link ? 'Connection removed.' : 'Connection added.');
    }
}
