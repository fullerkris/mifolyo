<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use App\Support\ThreadContext;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class ModerationPageController extends Controller
{
    public function report(Request $request, CommunityApi $api)
    {
        $input = $request->validate([
            'reportable_type' => ['required', 'in:post,comment,placement'],
            'reportable_id' => ['required', 'integer', 'min:1'],
            'thread_id' => ['required_unless:reportable_type,placement', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:200'],
            'details' => ['required_if:reportable_type,placement', 'nullable', 'string', 'max:10000'],
        ]);
        $type = $input['reportable_type'];
        $target = (int) $input['reportable_id'];
        if ($type === 'placement') {
            $slug = $request->validate(['community' => ['required', 'regex:/\A[a-z0-9_-]{1,140}\z/']])['community'];
            $input['community_slug'] = $slug;
            $back = route('communities.show', $slug, false);
        } else {
            $thread = (int) $input['thread_id'];
            abort_if($type === 'post' && $target !== $thread, 422);
            $back = ThreadContext::url($request, $thread, $type === 'comment' ? $target : null);
        }
        $request->attributes->set('community_back', $back);
        $data = $api->write('post', '/api/reports', $input);
        abort_unless(($data['status'] ?? null) === 'open' && (int) ($data['reportable_id'] ?? 0) === $target, 503);

        return redirect($back)->with('notice', 'Report sent to the community moderators.');
    }

    public function index(Request $request, CommunityApi $api)
    {
        $input = $request->validate([
            'view' => ['sometimes', 'in:open,resolved,dismissed,history'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $view = $input['view'] ?? 'open';
        $history = $view === 'history';
        $page = $api->page($history ? '/api/mod/actions' : '/api/mod/queue',
            ['page' => $input['page'] ?? 1] + ($history ? [] : ['status' => $view]));
        foreach ($page['data'] as $item) {
            abort_unless(in_array($item['target_type'] ?? null, ['post', 'comment', 'placement'], true)
                && is_string(data_get($item, 'community.name')) && is_string(data_get($item, 'community.slug'))
                && is_int($item[$history ? 'actionable_id' : 'reportable_id'] ?? null)
                && ($history ? in_array($item['action'] ?? null, ['remove', 'lock'], true) : ($item['status'] ?? null) === $view), 503);
        }

        return view('moderation', compact('page', 'view', 'history'));
    }

    public function review(Request $request, CommunityApi $api, int $report)
    {
        $input = $request->validate([
            'target_type' => ['required', 'in:post,comment,placement'],
            'target_id' => ['required', 'integer', 'min:1'],
            'content_revision' => ['sometimes', 'integer', 'min:1'],
            'action' => ['required', 'in:lock,remove,dismiss'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        if ($input['action'] === 'dismiss') {
            $result = $api->write('post', "/api/mod/reports/{$report}/dismiss", Arr::only($input, ['reason', 'content_revision']));
            abort_unless(($result['report_status'] ?? null) === 'dismissed', 503);
            $notice = 'Report dismissed.';
        } else {
            abort_if($input['target_type'] === 'placement' && $input['action'] === 'lock', 422);
            $result = $api->write('post', '/api/mod/actions', $input + ['report_id' => $report]);
            $flag = $input['action'] === 'lock' ? 'is_locked' : 'is_removed';
            abort_unless(($result['report_status'] ?? null) === 'resolved'
                && data_get($result, 'target.id') === (int) $input['target_id']
                && data_get($result, 'target.type') === $input['target_type'] && data_get($result, 'target.'.$flag) === true, 503);
            $notice = $input['target_type'] === 'placement' ? 'Placement removed. The community is still available.'
                : ucfirst($input['target_type']).($flag === 'is_locked' ? ' locked.' : ' removed.');
        }

        return redirect()->route('moderation.index')->with('notice', $notice);
    }
}
