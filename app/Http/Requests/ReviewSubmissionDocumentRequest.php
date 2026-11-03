<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewSubmissionDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => [
                'required',
                'string',
                Rule::in([
                    'VALID',
                    'INVALID',
                    'REVISION_REQUIRED',
                ]),
            ],
            'reviewer_note' => [
                'nullable',
                'string',
                'max:2000',
                'required_unless:status,VALID',
            ],
        ];
    }
}
