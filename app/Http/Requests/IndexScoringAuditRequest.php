<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class IndexScoringAuditRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => [
                'sometimes',
                'string',
                Rule::in(['AI', 'HUMAN']),
            ],
            'status' => [
                'sometimes',
                'string',
                Rule::in(['DRAFT', 'COMPLETED']),
            ],
            'contractor_id' => [
                'sometimes',
                'integer',
                'exists:contractors,contractor_id',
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
            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
            'limit' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
        ];
    }
}
