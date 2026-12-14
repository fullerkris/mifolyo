<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable([
    'community_id',
    'author_user_id',
    'title',
    'slug',
    'body',
    'url',
    'reading_url',
    'source_url',
    'source_url_hash',
    'source_url_canonicalization_version',
    'source_domain',
    'source_path',
    'content_type',
    'score',
    'comment_count',
    'upvote_count',
    'downvote_count',
    'is_locked',
    'is_removed',
    'is_nsfw',
    'published_at',
])]
class Post extends Model
{
    use HasFactory;

    protected $attributes = ['content_revision' => 1];

    protected $hidden = ['tagLinks'];

    public function tagLinks(): HasMany
    {
        return $this->hasMany(PostTag::class)->orderBy('tag');
    }

    public function getTagsAttribute(): array
    {
        return $this->tagLinks->pluck('tag')->all();
    }

    public function scopePublished(Builder $query): void
    {
        $query->where('is_removed', false)->whereNull('author_deleted_at')->where('published_at', '<=', now());
    }

    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        $query->published()->whereHas('community', fn ($board) => $board->visibleTo($user));
    }

    protected function casts(): array
    {
        return [
            'is_locked' => 'boolean',
            'is_removed' => 'boolean',
            'content_revision' => 'integer',
            'edited_at' => 'datetime',
            'author_deleted_at' => 'datetime',
            'is_nsfw' => 'boolean',
            'source_url_canonicalization_version' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    public function accessibleTo(?User $user): bool
    {
        return ! $this->community->is_private
            || ($user && $this->community->memberships()->where('user_id', $user->id)->exists());
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function votes(): MorphMany
    {
        return $this->morphMany(Vote::class, 'votable');
    }

    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    public function moderationActions(): MorphMany
    {
        return $this->morphMany(ModerationAction::class, 'actionable');
    }
}
