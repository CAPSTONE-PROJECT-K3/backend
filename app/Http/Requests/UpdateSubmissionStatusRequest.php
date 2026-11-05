<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class UpdateSubmissionStatusRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['REVISION', 'EVALUATION', 'APPROVED', 'REJECTED'])],
            'note' => ['required_if:status,REVISION,REJECTED', 'nullable', 'string', 'max:2000'],
        ];
    }
}
