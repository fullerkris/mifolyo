<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reportable_type' => ['required', Rule::in(['post', 'comment', 'placement'])],
            'reportable_id' => ['required', 'integer', 'min:1'],
            'thread_id' => ['sometimes', 'integer', 'min:1'],
            'community_slug' => ['sometimes', 'string', 'max:140'],
            'reason' => ['required', 'string', 'max:200'],
            'details' => ['required_if:reportable_type,placement', 'nullable', 'string', 'max:10000'],
        ];
    }
}
