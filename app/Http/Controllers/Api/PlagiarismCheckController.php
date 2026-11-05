<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StorePlagiarismCheckRequest;
use App\Services\PlagiarismCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlagiarismCheckController extends ApiController
{
    public function __construct(
        private readonly PlagiarismCheckService $checkService
    ) {}

    public function store(
        StorePlagiarismCheckRequest $request
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        $result = $this->checkService->create(
            (int) $request->validated('version_id'),
            $user
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $check = $result['check'];

        return $this->success([
            'plagiarism_check_id' => $check
                ->plagiarism_check_id,
            'version_id' => $check->version_id,
            'status' => $check->status,
            'created_at' => $check->created_at
                ?->utc()
                ->toIso8601String(),
        ], 'Pengecekan plagiarisme dijadwalkan', 202);
    }

    public function show(
        Request $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        $result = $this->checkService->detail(
            $id,
            $user
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        return $this->success($result['data']);
    }

    public function summary(
        Request $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        $result = $this->checkService->summary(
            $id,
            $user
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        return $this->success($result['data']);
    }
}
