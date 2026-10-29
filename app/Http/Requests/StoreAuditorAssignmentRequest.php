<?php

namespace App\Http\Requests;

use App\Models\Role;
use Illuminate\Validation\Rule;

class StoreAuditorAssignmentRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'auditor_id' => [
                'required',
                'integer',
                Rule::exists('users', 'user_id')->where(
                    fn ($query) => $query
                        ->where('role_id', Role::where('name', 'auditor')->value('id_role'))
                        ->where('is_active', true)
                ),
            ],
            'due_date' => [
                'nullable',
                'date',
                'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/',
            ],
            'priority' => [
                'sometimes',
                'string',
                Rule::in(['LOW', 'MEDIUM', 'HIGH']),
            ],
        ];
    }
}
