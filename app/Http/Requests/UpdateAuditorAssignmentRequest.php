<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class UpdateAuditorAssignmentRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'auditor_id' => [
                'sometimes',
                'integer',
                Rule::exists('users', 'id')->where(
                    fn ($query) => $query
                        ->where('role', 'auditor')
                        ->where('is_active', true)
                ),
            ],
            'due_date' => [
                'sometimes',
                'nullable',
                'date',
                'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/',
            ],
            'priority' => [
                'sometimes',
                'string',
                Rule::in(['LOW', 'MEDIUM', 'HIGH']),
            ],
            'status' => [
                'sometimes',
                'string',
                Rule::in(['PENDING', 'IN_PROGRESS', 'CANCELLED']),
            ],
        ];
    }
}
