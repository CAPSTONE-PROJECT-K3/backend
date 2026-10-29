<?php

namespace App\Http\Requests;

class CompleteManualEvaluationRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['prohibited'],
            'score' => ['prohibited'],
            'evaluated_at' => ['prohibited'],
            'submission_status' => ['prohibited'],
        ];
    }
}
