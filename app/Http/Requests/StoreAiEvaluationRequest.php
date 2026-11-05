<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAiEvaluationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'documents' => ['prohibited'],
            'score' => ['prohibited'],
            'details' => ['prohibited'],
            'status' => ['prohibited'],
            'template_id' => [
                'sometimes',
                'integer',
                'exists:evaluation_templates,template_id',
            ],
        ];
    }
}
