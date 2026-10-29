<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

class TriggerAiEvaluationRequest extends ApiFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'template_id' => ['required', 'integer', 'exists:evaluation_templates,template_id'],
            'documents' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'documents.*' => ['required', 'array:name,content'],
            'documents.*.name' => ['required', 'string', 'max:255'],
            'documents.*.content' => ['required', 'string', 'max:100000'],
            'score' => ['prohibited'],
            'details' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
