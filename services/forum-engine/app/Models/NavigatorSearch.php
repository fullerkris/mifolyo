<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['scope', 'q', 'review_status', 'collection', 'domains', 'communities'])]
class NavigatorSearch extends Model
{
    public const PRIVATE_SCOPES = ['all', 'sources', 'notes', 'highlights', 'questions', 'indexed', 'communities', 'combined'];

    public const PUBLIC_SCOPES = ['web', 'exact', 'images'];

    public const RESTRICTIONS = [
        'domains' => ['prohibited_unless:scope,indexed,combined', 'array', 'list', 'min:1', 'max:8'],
        'domains.*' => ['required', 'string', 'distinct:ignore_case', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/i'],
        'communities' => ['prohibited_unless:scope,communities,combined', 'array', 'list', 'min:1', 'max:8'],
        'communities.*' => ['required', 'string', 'distinct:strict', 'regex:/\A[a-z0-9_-]{1,140}\z/'],
    ];

    protected function casts(): array
    {
        return ['domains' => 'array', 'communities' => 'array'];
    }
}
