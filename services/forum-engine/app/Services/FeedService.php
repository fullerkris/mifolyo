<?php

namespace App\Services;

use App\Models\Community;
use App\Models\Post;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class FeedService
{
    public function homeFeed(?User $user, string $sort, int $perPage, array $spheres = []): LengthAwarePaginator
    {
        $query = Post::query()->visibleTo($user)
            ->with(['community', 'author:id,username,name,level', 'tagLinks']);
        if ($spheres) {
            // EXISTS keeps a post unique even when several placements match.
            $query->whereHas('community.placements.sphere', fn ($q) => $q->whereIn('slug', $spheres));
        }

        $this->applySort($query, $sort);

        return $query->paginate($perPage)->through(fn (Post $post) => $post->append('tags'));
    }

    public function communityFeed(Community $community, string $sort, int $perPage): LengthAwarePaginator
    {
        $query = Post::query()->published()
            ->with(['community', 'author:id,username,name,level', 'tagLinks'])
            ->where('community_id', $community->id);

        $this->applySort($query, $sort);

        return $query->paginate($perPage)->through(fn (Post $post) => $post->append('tags'));
    }

    public function canViewCommunityFeed(Community $community, ?User $user): bool
    {
        if (! $community->is_private) {
            return true;
        }

        if (! $user) {
            return false;
        }

        return $community->memberships()->where('user_id', $user->id)->exists();
    }

    public function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'new' => $query
                ->orderByDesc('published_at')
                ->orderByDesc('id'),
            'top' => $query
                ->orderByDesc('score')
                ->orderByDesc('comment_count')
                ->orderByDesc('published_at')
                ->orderByDesc('id'),
            default => $query
                ->orderByRaw('(score * 2 + comment_count) DESC')
                ->orderByDesc('published_at')
                ->orderByDesc('id'),
        };
    }
}
