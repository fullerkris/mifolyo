<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReportRequest;
use App\Jobs\ProcessReportCreatedJob;
use App\Models\Comment;
use App\Models\CommunityPlacement;
use App\Models\Post;
use App\Models\Report;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function store(StoreReportRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $report = DB::transaction(function () use ($validated, $request) {
            $query = match ($validated['reportable_type']) {
                'post' => Post::query(),
                'comment' => Comment::query(),
                'placement' => CommunityPlacement::query(),
            };
            $target = $query->lockForUpdate()->findOrFail($validated['reportable_id']);
            $placement = $target instanceof CommunityPlacement;
            $subject = $target instanceof Comment ? $target->post : $target;
            $community = $subject->community;
            $user = $request->user();
            abort_if($community->is_private && ! $user->memberships()->where('community_id', $community->id)->exists(), 403);
            abort_if(isset($validated['community_slug']) && $validated['community_slug'] !== $community->slug, 422);
            if (! $placement) {
                abort_if($subject->is_removed || $target->is_removed || $target->author_deleted_at, 404);
                abort_if(isset($validated['thread_id']) && (int) $validated['thread_id'] !== $subject->id, 422);
            }
            $identity = [
                'reporter_user_id' => $user->id,
                'community_id' => $community->id,
                'reportable_type' => $target::class,
                'reportable_id' => $target->id,
                'status' => 'open',
            ];
            abort_if(Report::where($identity)->exists(), 409, 'You already have an open report for this item.');

            return Report::create($identity + [
                'reason' => $placement ? 'Incorrect sphere placement' : $validated['reason'],
                'placement_name' => $placement ? $target->sphere->name : null,
                'details' => $validated['details'] ?? null,
            ]);
        });

        ProcessReportCreatedJob::dispatch((int) $report->id);

        return response()->json([
            'data' => $report->load(['reporter:id,username', 'community:id,name,slug']),
        ], 201)->header('Cache-Control', 'private, no-store');
    }
}
