<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['passage', 'commentary', 'question', 'resolved', 'accessed_on'])]
class NavigatorAnnotation extends Model
{
    protected function casts(): array
    {
        return ['resolved' => 'boolean'];
    }
}
