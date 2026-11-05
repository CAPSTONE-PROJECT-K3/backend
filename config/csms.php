<?php

return [
    'documents' => [
        'max_upload_kb' => (int) env(
            'CSMS_DOCUMENT_MAX_UPLOAD_KB',
            10240
        ),
    ],

    'plagiarism' => [
        'risk_threshold' => env(
            'PLAGIARISM_RISK_THRESHOLD'
        ),
    ],

    'ai' => [
        'plagiarism' => [
            'endpoint' => env('PLAGIARISM_AI_ENDPOINT'),
            'token' => env('PLAGIARISM_AI_TOKEN'),
            'connect_timeout' => (int) env(
                'AI_CONNECT_TIMEOUT_SECONDS',
                5
            ),
            'timeout' => (int) env(
                'AI_REQUEST_TIMEOUT_SECONDS',
                120
            ),
            'retry_attempts' => (int) env(
                'AI_RETRY_ATTEMPTS',
                3
            ),
            'retry_sleep_ms' => (int) env(
                'AI_RETRY_SLEEP_MILLISECONDS',
                500
            ),
        ],

        'scoring' => [
            'endpoint' => env('SCORING_AI_ENDPOINT'),
            'token' => env('SCORING_AI_TOKEN'),
            'connect_timeout' => (int) env(
                'AI_CONNECT_TIMEOUT_SECONDS',
                5
            ),
            'timeout' => (int) env(
                'AI_REQUEST_TIMEOUT_SECONDS',
                120
            ),
            'retry_attempts' => (int) env(
                'AI_RETRY_ATTEMPTS',
                3
            ),
            'retry_sleep_ms' => (int) env(
                'AI_RETRY_SLEEP_MILLISECONDS',
                500
            ),
        ],
    ],
];
