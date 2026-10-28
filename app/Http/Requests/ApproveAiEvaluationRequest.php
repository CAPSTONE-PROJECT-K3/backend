<?php

namespace App\Http\Requests;

class ApproveAiEvaluationRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'note' => [
                'sometimes',
                'nullable',
                'string',
            ],
            'status' => [
                'prohibited',
            ],
            'evaluated_at' => [
                'prohibited',
            ],
        ];
    }
}
