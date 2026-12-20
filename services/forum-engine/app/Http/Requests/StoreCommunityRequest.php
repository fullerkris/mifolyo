<?php

namespace App\Http\Requests;

use App\Services\CommunityEligibility;
use Illuminate\Foundation\Http\FormRequest;

class StoreCommunityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return CommunityEligibility::progress($this->user())['eligible'];
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120', 'unique:communities,name'],
            'description' => ['nullable', 'string', 'max:4000'],
            'is_private' => ['sometimes', 'boolean'],
            'is_nsfw' => ['sometimes', 'boolean'],
            'spheres' => ['sometimes', 'array', 'list', 'min:1', 'max:8'],
            'spheres.*' => ['required', 'string', 'distinct', 'max:140'],
        ];
    }
}
