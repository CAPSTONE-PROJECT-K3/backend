<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class StoreFinalDecisionRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => [
                'required',
                Rule::in([
                    'QUALIFIED',
                    'CONDITIONAL',
                    'REJECTED',
                ]),
            ],
            'note' => [
                'sometimes',
                'nullable',
                'string',
            ],
            'reason' => [
                'required_if:decision,CONDITIONAL,REJECTED',
                'nullable',
                'string',
                'regex:/\S/',
            ],
            'qualification' => [
                'required_if:decision,QUALIFIED,CONDITIONAL',
                'prohibited_if:decision,REJECTED',
                'array:level,valid_from,valid_until',
            ],
            'qualification.level' => [
                'required_if:decision,QUALIFIED,CONDITIONAL',
                'nullable',
                'string',
                'max:255',
                'regex:/\S/',
            ],
            'qualification.valid_from' => [
                'required_if:decision,QUALIFIED,CONDITIONAL',
                'nullable',
                'date_format:Y-m-d\TH:i:s\Z',
            ],
            'qualification.valid_until' => [
                'required_if:decision,QUALIFIED,CONDITIONAL',
                'nullable',
                'date_format:Y-m-d\TH:i:s\Z',
                'after:qualification.valid_from',
            ],
        ];
    }
}
