<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class StoreManualEvaluationRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'template_id' => [
                'required',
                'integer',
                Rule::exists(
                    'evaluation_templates',
                    'template_id'
                ),
            ],
            'recommendation' => [
                'sometimes',
                'nullable',
                'string',
            ],
            'details' => [
                'required',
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
