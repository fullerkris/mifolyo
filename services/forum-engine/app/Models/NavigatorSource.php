<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['title', 'collection', 'note', 'review_status'])]
class NavigatorSource extends Model
{
    public const STATUSES = ['unread', 'reviewing', 'relevant', 'needs_verification', 'conflicting', 'referenced', 'archived'];

    public function annotations(): HasMany
    {
        return $this->hasMany(NavigatorAnnotation::class)->latest('id');
    }

    public function scopeMatching(Builder $query, array $filters): void
    {
        foreach (['review_status', 'collection'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $scope = $filters['scope'] ?? 'all';
        $term = $filters['q'] ?? '';
        $pattern = '%'.strtr(mb_strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        if (in_array($scope, ['questions', 'highlights'], true)) {
            // A source can have many annotations. Show only matching entries in these views.
            $query->withWhereHas('annotations', function ($entries) use ($scope, $pattern) {
                if ($scope === 'questions') {
                    $entries->where('resolved', false)->whereRaw("LOWER(question) LIKE ? ESCAPE '!'", [$pattern]);
                } else {
                    $entries->whereRaw("LOWER(passage) LIKE ? ESCAPE '!'", [$pattern]);
                }
            });

            return;
        }
        $query->with('annotations');
        if ($term === '' && in_array($scope, ['all', 'sources'], true)) {
            return;
        }
        $sourceFields = match ($scope) {
            'sources' => ['title', 'source_url', 'collection'],
            'notes' => ['note'],
            default => ['title', 'source_url', 'collection', 'note'],
        };
        $annotationFields = match ($scope) {
            'sources' => [],
            'notes' => ['commentary', 'question'],
            default => ['passage', 'commentary', 'question'],
        };

        // Group both sets of ORs. Neither can escape the workspace or source filters.
        $match = static function ($builder, $fields) use ($pattern) {
            foreach ($fields as $field) {
                $builder->orWhereRaw("LOWER({$field}) LIKE ? ESCAPE '!'", [$pattern]);
            }
        };
        $query->where(function ($sources) use ($match, $sourceFields, $annotationFields) {
            $match($sources, $sourceFields);
            if ($annotationFields) {
                $sources->orWhereHas('annotations', function ($annotations) use ($match, $annotationFields) {
                    $annotations->where(fn ($query) => $match($query, $annotationFields));
                });
            }
        });
    }

    protected function casts(): array
    {
        return ['revision' => 'integer', 'citation' => 'array'];
    }
}
