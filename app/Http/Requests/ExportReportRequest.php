<?php

namespace App\Http\Requests;

class ExportReportRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->role?->name, ['admin', 'auditor'], true);
    }

    public function rules(): array
    {
        return [
            'format' => ['required', 'in:pdf,docx'],
            'search' => ['sometimes', 'string', 'max:200'],
            'status' => ['sometimes', 'in:DRAFT,SUBMITTED,DOCUMENT_REVIEW,REVISION,EVALUATION,FINAL_REVIEW,APPROVED,REJECTED'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
        ];
    }
}
