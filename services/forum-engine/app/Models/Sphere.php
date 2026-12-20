<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['name', 'slug', 'parent_community_id'])]
class Sphere extends Model
{
    public function parentCommunity(): BelongsTo
    {
        return $this->belongsTo(Community::class, 'parent_community_id');
    }

    public function scopeFull(Builder $query): void
    {
        $query->where(fn ($q) => $q->whereNull('parent_community_id')->orWhereNotNull('promoted_at'));
    }
}
