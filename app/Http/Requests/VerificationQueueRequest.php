<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class VerificationQueueRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('assigned')) {
            $assigned = filter_var(
                $this->query('assigned'),
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            );

            $this->merge([
                'assigned' => $assigned
                    ?? $this->query('assigned'),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'status' => [
                'sometimes',
                'string',
                Rule::in([
                    'SUBMITTED',
                    'DOCUMENT_REVIEW',
                ]),
            ],
            'assigned' => [
                'sometimes',
                'boolean',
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
