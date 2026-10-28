<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class StoreFindingRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $submissionId = (int) $this->route('id');

        return [
            'evaluation_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists(
                    'evaluations',
                    'evaluation_id'
                )->where(
                    fn ($query) => $query->where(
                        'submission_id',
                        $submissionId
                    )
                ),
            ],
            'finding_type' => [
                'required',
                'string',
                'max:255',
            ],
            'description' => [
                'required',
                'string',
            ],
            'severity' => [
                'required',
                'string',
                Rule::in([
                    'LOW',
                    'MEDIUM',
                    'HIGH',
                    'CRITICAL',
                ]),
            ],
            'evidence' => [
                'sometimes',
                'nullable',
                'file',
            ],
            'submission_id' => [
                'prohibited',
            ],
            'created_by' => [
                'prohibited',
            ],
        ];
    }
}
