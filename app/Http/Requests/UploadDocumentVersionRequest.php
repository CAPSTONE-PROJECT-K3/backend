<?php

namespace App\Http\Requests;

class UploadDocumentVersionRequest extends UploadSubmissionDocumentRequest
{
    public function rules(): array
    {
        return ['file' => parent::rules()['file']];
    }
}
