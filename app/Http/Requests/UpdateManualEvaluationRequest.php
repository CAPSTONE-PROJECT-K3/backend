<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class UpdateManualEvaluationRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'recommendation' => [
                'sometimes',
                'nullable',
                'string',
            ],
            'details' => [
                'sometimes',
                'array',
                'min:1',
            ],
            'details.*.criterion_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists(
                    'evaluation_criteria',
                    'criterion_id'
                ),
            ],
            'details.*.score' => [
                'required',
                'numeric',
                'between:0,100',
            ],
            'details.*.note' => [
                'sometimes',
                'nullable',
                'string',
            ],
            'details.*.risk_flag' => [
                'sometimes',
                'nullable',
                'string',
                'max:20',
            ],
            'template_id' => [
                'prohibited',
            ],
            'submission_id' => [
                'prohibited',
            ],
            'evaluator_id' => [
                'prohibited',
            ],
            'type' => [
                'prohibited',
            ],
            'status' => [
                'prohibited',
            ],
            'score' => [
                'prohibited',
            ],
        ];
    }
}
