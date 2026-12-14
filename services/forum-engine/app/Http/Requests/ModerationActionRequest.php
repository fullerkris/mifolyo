<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ModerationActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'target_type' => ['required', Rule::in(['post', 'comment', 'placement'])],
            'target_id' => ['required', 'integer', 'min:1'],
            'content_revision' => ['sometimes', 'integer', 'min:1', 'prohibited_if:target_type,placement'],
            'action' => ['required', Rule::in($this->input('target_type') === 'placement' ? ['remove'] : ['remove', 'lock'])],
            'reason' => ['nullable', 'string', 'max:2000'],
            'report_id' => ['required_if:target_type,placement', 'nullable', 'integer', 'min:1'],
        ];
    }
}
