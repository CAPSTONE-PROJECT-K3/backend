<?php

namespace App\Http\Requests;

class IndexAuditLogsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_id' => [
                'sometimes',
                'integer',
                'exists:users,user_id',
            ],
            'submission_id' => [
                'sometimes',
                'integer',
                'exists:submissions,submission_id',
            ],
            'action' => [
                'sometimes',
                'string',
                'max:255',
            ],
            'entity_type' => [
                'sometimes',
                'string',
                'max:255',
            ],
            'date_from' => [
                'sometimes',
                'date_format:Y-m-d',
            ],
            'date_to' => [
                'sometimes',
                'date_format:Y-m-d',
                ...($this->filled('date_from')
                    ? ['after_or_equal:date_from']
                    : []),
            ],
            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
            'limit' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
        ];
    }
}
