<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class UpdateSubmissionRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'project_name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                'regex:/\S/',
            ],
            'project_location' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],
            'job_type_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('job_types', 'job_type_id')
                    ->where('is_active', true),
            ],
        ];
    }
}
