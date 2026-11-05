<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class IndexSubmissionsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => [
                'sometimes',
                Rule::in([
                    'DRAFT',
                    'SUBMITTED',
                    'DOCUMENT_REVIEW',
                    'REVISION',
                    'EVALUATION',
                    'FINAL_REVIEW',
                    'APPROVED',
                    'REJECTED',
                ]),
            ],
            'contractor_id' => [
                'sometimes',
                'integer',
                'exists:contractors,contractor_id',
            ],
            'job_type_id' => [
                'sometimes',
                'integer',
                'exists:job_types,job_type_id',
            ],
            'date_from' => [
                'sometimes',
                'date_format:Y-m-d',
            ],
            'date_to' => [
                'sometimes',
                'date_format:Y-m-d',
                ...($this->filled('date_from')
                    ? ['after_or_equal:date_from']
                    : []),
            ],
            'search' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],
            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
            'limit' => [
                'sometimes',
                'integer',
                'min:1',
                'max:50',
            ],
        ];
    }
}
