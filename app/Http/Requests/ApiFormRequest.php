<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

abstract class ApiFormRequest extends FormRequest
{
    protected function failedValidation(
        Validator $validator
    ): void {
        $errors = collect($validator->errors()->toArray())
            ->flatMap(fn (array $messages, string $field) => collect($messages)
                ->map(fn (string $message) => [
                    'field' => $field,
                    'message' => $message,
                ]))
            ->values()
            ->all();

        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Data tidak valid.',
                'errors' => $errors,
            ], 422)
        );
    }
}
