<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class NavigatorDiscussion extends Model
{
    // Bookmarks hold a reference, never a cached copy of a member-only title or post body.
    public static function readablePosts(int $userId): Builder
    {
        return Post::query()->published()
            ->whereHas('community', function ($community) use ($userId) {
                $community->where('is_private', false)
                    ->orWhereHas('memberships', fn ($membership) => $membership->where('user_id', $userId));
            });
    }
}
