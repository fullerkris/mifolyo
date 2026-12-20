<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['title', 'location', 'starts_at', 'ends_at', 'details'])]
class CommunityEvent extends Model
{
    protected $attributes = ['revision' => 1];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'cancelled_at' => 'datetime', 'revision' => 'integer'];
    }

    public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    public function scopeVisibleTo(Builder $query, ?User $viewer): void
    {
        $query->whereHas('community', fn ($board) => $board->visibleTo($viewer)->where('is_nsfw', false));
    }

    public function scopeAgenda(Builder $query, bool $past = false): void
    {
        $query->where('ends_at', $past ? '<' : '>=', now())
            ->orderBy('starts_at', $past ? 'desc' : 'asc')->orderBy('id');
    }

    public function scopeSelectedBy(Builder $query, Navigator $navigator): void
    {
        $query->where(fn ($q) => $q
            ->whereIn('community_id', $navigator->calendarEntries()->select('community_id')->toBase())
            ->orWhereIn('id', $navigator->calendarEntries()->select('community_event_id')->toBase()));
    }
}
