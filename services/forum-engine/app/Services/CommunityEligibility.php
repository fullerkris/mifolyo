<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class CommunityEligibility
{
    public const REQUIRED_DAYS = 30;

    public static function record(User $user): void
    {
        $today = now('UTC')->toDateString();
        if ($user->community_active_days >= self::REQUIRED_DAYS || $user->last_community_activity_on === $today) {
            return;
        }

        // Concurrent requests on the same date must never advance the counter twice.
        DB::table('users')->where('id', $user->id)
            ->where('community_active_days', '<', self::REQUIRED_DAYS)
            ->where(fn ($q) => $q->whereNull('last_community_activity_on')->orWhere('last_community_activity_on', '<', $today))
            ->increment('community_active_days', 1, ['last_community_activity_on' => $today]);
    }

    public static function progress(User $user): array
    {
        $days = (int) User::query()->whereKey($user->id)->value('community_active_days');

        return ['days' => $days, 'required' => self::REQUIRED_DAYS, 'eligible' => $days >= self::REQUIRED_DAYS];
    }
}
