<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class IndexFindingsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $submissionId = (int) $this->route('id');

        return [
            'severity' => [
                'sometimes',
                'string',
                Rule::in([
                    'LOW',
                    'MEDIUM',
                    'HIGH',
                    'CRITICAL',
                ]),
            ],
            'evaluation_id' => [
                'sometimes',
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
        ];
    }
}
