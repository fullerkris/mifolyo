<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['sphere_id', 'community_id'])]
class CommunityPlacement extends Model
{
    public $timestamps = false;

    public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    public function sphere(): BelongsTo
    {
        return $this->belongsTo(Sphere::class);
    }
}
