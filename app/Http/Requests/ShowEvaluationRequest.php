<?php

namespace App\Http\Requests;

class ShowEvaluationRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('include_raw')) {
            $includeRaw = filter_var(
                $this->query('include_raw'),
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            );

            $this->merge([
                'include_raw' => $includeRaw
                    ?? $this->query('include_raw'),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'include_raw' => [
                'sometimes',
                'boolean',
            ],
        ];
    }
}
