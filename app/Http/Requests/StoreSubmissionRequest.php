<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class StoreSubmissionRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'job_type_id' => ['required', 'integer', Rule::exists('job_types', 'job_type_id')->where('is_active', true)],
            'project_name' => ['required', 'string', 'max:255'],
            'project_location' => ['required', 'string', 'max:255'],
            'job_type_id' => [
                'required',
                'integer',
                Rule::exists('job_types', 'job_type_id')
                    ->where('is_active', true),
            ],
            'project_name' => [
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
        ];
    }
}
