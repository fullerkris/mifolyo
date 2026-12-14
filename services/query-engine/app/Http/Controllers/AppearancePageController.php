<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use App\Support\BoardTheme;
use App\Support\WidgetLayout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AppearancePageController extends Controller
{
    private static function check(Request $request, string $slug, array $data): void
    {
        abort_unless(($data['viewer_id'] ?? null) === $request->session()->get('forum.user.id')
            && ($data['board']['slug'] ?? null) === $slug && is_string($data['board']['name'] ?? null)
            && is_int($data['revision'] ?? null) && $data['revision'] >= 0, 503);
    }

    public static function draft(Request $request, CommunityApi $api, string $slug): array
    {
        $data = $api->read("/api/communities/$slug/appearance");
        self::check($request, $slug, $data);
        abort_unless(is_array($data['draft'] ?? null) && is_array($data['history'] ?? null) && array_is_list($data['history'])
            && BoardTheme::valid($data['preview'] ?? null) && BoardTheme::valid($data['draft'] + ['panel' => []])
            && is_string($data['draft']['html'] ?? '') && is_string($data['draft']['css'] ?? ''), 503);
        $previous = null;
        foreach ($data['history'] as $version) {
            abort_unless(is_int($version['revision'] ?? null) && $version['revision'] > 0
                && $version['revision'] <= $data['revision'] && ($previous === null || $version['revision'] < $previous)
                && is_string($version['created_at'] ?? null), 503);
            $previous = $version['revision'];
        }

        return $data;
    }

    public function show(Request $request, CommunityApi $api, string $slug)
    {
        return view('appearance', self::draft($request, $api, $slug));
    }

    public function update(Request $request, CommunityApi $api, string $slug)
    {
        $request->attributes->set('community_back', route('communities.appearance', $slug, false));
        $input = Validator::make($request->post(), [
            'revision' => ['required', 'integer', 'min:0'], 'action' => ['required', 'in:preset,save,publish,restore'],
            'preset' => ['required_if:action,preset', Rule::in(BoardTheme::PRESETS)],
            'version' => ['required_if:action,restore', 'integer', 'min:1'],
        ])->validate();
        if ($input['action'] === 'save') {
            $input += Validator::make($request->post(), BoardTheme::rules() + [
                'html' => ['nullable', 'string', 'max:5000'], 'css' => ['nullable', 'string', 'max:3000'],
            ])->validate();
            $input['layout'] = WidgetLayout::fromForm($request->post(), array_keys(BoardTheme::WIDGETS));
        }
        $result = $api->write('put', "/api/communities/$slug/appearance", $input);
        self::check($request, $slug, $result);
        abort_unless($result['revision'] === (int) $input['revision'] + 1, 503);
        if (in_array($input['action'], ['publish', 'restore'], true)) {
            return redirect()->route('communities.show', $slug)->with('notice', $input['action'] === 'restore' ? 'Earlier theme restored.' : 'Theme published.');
        }

        return redirect()->route('communities.appearance', $slug)->withFragment('preview')->with('notice', 'Draft saved. Only you can preview it.');
    }
}
