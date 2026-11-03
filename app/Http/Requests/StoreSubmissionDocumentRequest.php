<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\File;

class StoreSubmissionDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'document_type_id' => [
                'required',
                'integer',
                'exists:document_types,document_type_id',
            ],
            'file' => [
                'required',
                File::types(['pdf'])
                    ->max(config('csms.documents.max_upload_kb')),
            ],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => [
                'nullable',
                'date_format:Y-m-d',
                ...($this->filled('valid_from')
                    ? ['after:valid_from']
                    : []),
            ],
        ];
    }
}
