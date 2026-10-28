<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class MyAssignmentsRequest extends ApiFormRequest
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
                'string',
                Rule::in([
                    'PENDING',
                    'IN_PROGRESS',
                    'COMPLETED',
                    'CANCELLED',
                ]),
            ],
            'priority' => [
                'sometimes',
                'string',
                Rule::in([
                    'LOW',
                    'MEDIUM',
                    'HIGH',
                ]),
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
            ],
        ];
    }
}
