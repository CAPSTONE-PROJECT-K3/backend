<?php

namespace App\Http\Requests;

class AgreementRateRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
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
            'tolerance' => [
                'sometimes',
                'numeric',
                'min:0',
                'max:100',
            ],
        ];
    }
}
