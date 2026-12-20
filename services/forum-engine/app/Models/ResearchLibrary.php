<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class ResearchLibrary extends Model
{
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        $query->where(function ($q) use ($user) {
            $q->where('audience', 'public');
            if (! $user) {
                return;
            }
            $q->orWhere(fn ($invite) => $invite->where('audience', 'invite')
                ->where(fn ($member) => $member->where('user_id', $user->id)
                    ->orWhereIn('id', DB::table('library_invitations')->select('library_id')
                        ->where('user_id', $user->id)->where('accepted', true))))
                ->orWhere(fn ($board) => $board->where('audience', 'community')
                    ->whereHas('community.memberships', fn ($m) => $m->where('user_id', $user->id)));
        });
    }

    public function summary(?User $user): array
    {
        return $this->only('id', 'title', 'audience') + [
            'owner' => $this->owner->username,
            'mine' => $this->user_id === $user?->id,
            'community' => $this->community?->only('id', 'name', 'slug'),
        ];
    }

    public function canContribute(User $user): bool
    {
        // Call only on a library retrieved through visibleTo.
        return $this->user_id === $user->id || $this->audience !== 'public';
    }

    public function references(?User $user, bool $approvedOnly = false): array
    {
        $query = DB::table('library_references')->where('library_id', $this->id);
        if ($approvedOnly || ! $user || $this->user_id !== $user->id) {
            $query->where('approved', true);
        }

        return $query->orderBy('id')->get()->map(fn ($item) => [
            'id' => $item->id,
            'approved' => (bool) $item->approved,
            'reference' => json_decode($item->reference, true, flags: JSON_THROW_ON_ERROR),
        ])->all();
    }
}
