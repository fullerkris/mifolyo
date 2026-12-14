<?php

namespace App\Http\Controllers;

use App\Http\Requests\ModerationActionRequest;
use App\Http\Requests\ModerationHistoryRequest;
use App\Http\Requests\ModerationQueueRequest;
use App\Jobs\ProcessModerationActionJob;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityMembership;
use App\Models\CommunityPlacement;
use App\Models\ModerationAction;
use App\Models\Post;
use App\Models\Report;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ModerationController extends Controller
{
    private const TYPES = ['post' => Post::class, 'comment' => Comment::class, 'placement' => CommunityPlacement::class];

    public function actions(ModerationHistoryRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $communityIds = $this->moderatedCommunityIds((int) $request->user()->id);

        if ($communityIds === []) {
            return response()->json([
                'message' => 'Moderator access required.',
            ], 403);
        }

        if (! empty($validated['community_id']) && ! in_array((int) $validated['community_id'], $communityIds, true)) {
            return response()->json([
                'message' => 'Moderator access required for this community.',
            ], 403);
        }

        $query = ModerationAction::query()
            ->whereIn('community_id', $communityIds)
            ->with(['actor:id,username', 'community:id,name,slug', 'report', 'actionable'])
            ->orderByDesc('created_at')->orderByDesc('id');

        if (! empty($validated['community_id'])) {
            $query->where('community_id', (int) $validated['community_id']);
        }

        if (! empty($validated['action'])) {
            $query->where('action', $validated['action']);
        }

        if (! empty($validated['target_type'])) {
            $query->where('actionable_type', self::TYPES[$validated['target_type']]);
        }

        $items = $query->paginate((int) ($validated['per_page'] ?? 20));
        $items->each(fn ($item) => $item->target_type = array_search($item->actionable_type, self::TYPES, true));

        return response()->json($items)->header('Cache-Control', 'private, no-store');
    }

    public function queue(ModerationQueueRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $communityIds = $this->moderatedCommunityIds((int) $request->user()->id);

        if ($communityIds === []) {
            return response()->json([
                'message' => 'Moderator access required.',
            ], 403);
        }

        $query = Report::query()
            ->whereIn('community_id', $communityIds)
            ->with(['reporter:id,username', 'reviewedBy:id,username', 'community:id,name,slug',
                'reportable' => fn ($target) => $target->morphWith([Post::class => ['tagLinks']]),
            ])
            ->orderByDesc('created_at')->orderByDesc('id');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        } else {
            $query->where('status', 'open');
        }

        $items = $query->paginate((int) ($validated['per_page'] ?? 20));
        $items->each(function (Report $item) {
            $item->target_type = array_search($item->reportable_type, self::TYPES, true);
            if ($item->reportable instanceof Post && ! $item->reportable->is_removed && ! $item->reportable->author_deleted_at) {
                $item->reportable->append('tags');
            }
        });

        return response()->json($items)->header('Cache-Control', 'private, no-store');
    }

    public function dismiss(Request $request, Report $report): JsonResponse
    {
        $input = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'content_revision' => ['sometimes', 'integer', 'min:1'],
        ]);
        DB::transaction(function () use ($request, $report, $input) {
            // Match the lock order for removals. A tag-only edit also invalidates a review.
            $revision = $input['content_revision'] ?? null;
            $target = $revision === null ? null : $report->reportable()->lockForUpdate()->first();
            $this->requireModerator($request->user()->id, $report->community_id);
            abort_if($revision !== null && (int) $revision !== $target?->content_revision, 409);
            $report = Report::lockForUpdate()->findOrFail($report->id);
            abort_unless($report->status === 'open', 409);
            $report->update([
                'status' => 'dismissed', 'review_note' => $input['reason'],
                'reviewed_by_user_id' => $request->user()->id, 'reviewed_at' => now(),
            ]);
        });

        return response()->json(['data' => ['report_status' => 'dismissed']])->header('Cache-Control', 'private, no-store');
    }

    public function action(ModerationActionRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $actorUserId = (int) $request->user()->id;
        $result = DB::transaction(function () use ($validated, $actorUserId): array {
            $class = self::TYPES[$validated['target_type']];
            $target = $class::lockForUpdate()->findOrFail($validated['target_id']);
            $communityId = $target instanceof Comment ? $target->post->community_id : $target->community_id;
            $this->requireModerator($actorUserId, $communityId);
            $report = null;
            if (! empty($validated['report_id'])) {
                $report = Report::lockForUpdate()->findOrFail($validated['report_id']);
                abort_unless($report->community_id === $communityId && $report->reportable_type === $class
                    && $report->reportable_id === $target->id, 422, 'Report does not match moderation target.');
                abort_unless($report->status === 'open', 409, 'This report has already been reviewed.');
            }

            if ($target instanceof CommunityPlacement) {
                $currentState = ['sphere_id' => $target->sphere_id];
                $target->delete();
                $target->is_removed = true;
            } else {
                $currentState = $target->only('is_removed', 'is_locked');
                abort_if(isset($validated['content_revision']) && (int) $validated['content_revision'] !== $target->content_revision, 409);
                $remove = $validated['action'] === 'remove';
                abort_if($target->is_removed || $target->author_deleted_at || (! $remove && $target->is_locked), 409);
                $target->update([$remove ? 'is_removed' : 'is_locked' => true]);
                if ($remove && $target instanceof Comment) {
                    Post::whereKey($target->post_id)->where('comment_count', '>', 0)->decrement('comment_count');
                } elseif ($remove) {
                    $board = Community::lockForUpdate()->findOrFail($communityId);
                    $board->update([
                        'post_count' => max(0, $board->post_count - 1),
                        'last_posted_at' => $board->posts()->published()->max('published_at'),
                    ]);
                }
            }

            if ($report) {
                $report->forceFill([
                    'status' => 'resolved',
                    'review_note' => $validated['reason'] ?? null,
                    'reviewed_by_user_id' => $actorUserId,
                    'reviewed_at' => now(),
                ])->save();
            }

            $action = ModerationAction::query()->create([
                'actor_user_id' => $actorUserId,
                'community_id' => $communityId,
                'report_id' => $report?->id,
                'actionable_type' => $target::class,
                'actionable_id' => $target->id,
                'action' => $validated['action'],
                'reason' => $validated['reason'] ?? null,
                'metadata' => [
                    'previous' => $currentState,
                    'current' => [
                        'is_removed' => (bool) $target->is_removed,
                        'is_locked' => (bool) $target->is_locked,
                    ],
                ],
            ]);

            return [
                'action' => $action,
                'target' => $target,
                'report' => $report,
            ];
        }, 3);

        ProcessModerationActionJob::dispatch((int) $result['action']->id);

        return response()->json([
            'data' => [
                'moderation_action' => $result['action']->load(['actor:id,username', 'report']),
                'target' => [
                    'id' => $result['target']->id,
                    'type' => $validated['target_type'],
                    'is_removed' => (bool) $result['target']->is_removed,
                    'is_locked' => (bool) $result['target']->is_locked,
                ],
                'report_status' => $result['report']?->status,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function moderatedCommunityIds(int $userId): array
    {
        return CommunityMembership::query()
            ->where('user_id', $userId)
            ->whereIn('role', ['moderator', 'owner'])
            ->pluck('community_id')
            ->all();
    }

    private function requireModerator(int $userId, int $communityId): void
    {
        $role = CommunityMembership::query()
            ->where('community_id', $communityId)
            ->where('user_id', $userId)
            ->whereIn('role', ['moderator', 'owner'])
            ->lockForUpdate()->first();

        abort_unless($role, 403, 'Moderator access required for this community.');
    }
}
