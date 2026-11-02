<?php

namespace App\Http\Requests;

class NotificationIndexRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_read')) {
            $this->merge(['is_read' => filter_var($this->query('is_read'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $this->query('is_read')]);
        }
    }

    public function rules(): array
    {
        return [
            'category' => ['sometimes', 'in:Pengajuan,Dokumen,Penilaian,Evaluasi,Keputusan,Sistem'],
            'is_read' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }
}
