<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use UnexpectedValueException;

class LlmScoringService
{
    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function score(array $payload): array
    {
        $response = Http::acceptJson()
            ->withToken(config('services.llm.api_token'))
            ->connectTimeout(10)
            ->timeout(config('services.llm.timeout'))
            ->withoutRedirecting()
            ->post(config('services.llm.scoring_url'), $payload);

        if (! $response->ok()) {
            throw new UnexpectedValueException('Layanan LLM gagal mengembalikan hasil penilaian');
        }

        $result = $response->json();

        if (! is_array($result)) {
            throw new UnexpectedValueException('Respons layanan LLM tidak valid');
        }

        $validator = Validator::make($result, [
            'submission_id' => ['required', 'integer:strict', Rule::in([$payload['submission']['submission_id']])],
            'template_id' => ['required', 'integer:strict', Rule::in([$payload['template']['template_id']])],
            'model_name' => ['required', 'string', 'max:255'],
            'model_version' => ['required', 'string', 'max:255'],
            'confidence' => ['nullable', 'numeric:strict', 'between:0,1'],
            'recommendation' => ['nullable', 'string'],
            'details' => ['required', 'array', 'list', 'size:'.count($payload['template']['criteria'])],
            'details.*' => ['required', 'array'],
            'details.*.criterion_id' => [
                'required', 'integer:strict', 'distinct',
                Rule::in(array_column($payload['template']['criteria'], 'criterion_id')),
            ],
            'details.*.score' => ['required', 'numeric:strict', 'between:0,100'],
            'details.*.note' => ['nullable', 'string'],
            'details.*.risk_flag' => ['nullable', 'string', 'max:20'],
        ]);

        if ($validator->fails()) {
            throw new UnexpectedValueException('Respons layanan LLM tidak valid');
        }

        return $result;
    }
}
