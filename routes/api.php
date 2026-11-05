<?php

use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\AuditorAssignmentController;
use App\Http\Controllers\Api\AuditorController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContractEvaluationTemplateController;
use App\Http\Controllers\Api\ContractorController;
use App\Http\Controllers\Api\ContractorDashboardController;
use App\Http\Controllers\Api\DocumentRequirementController;
use App\Http\Controllers\Api\DocumentTypeController;
use App\Http\Controllers\Api\EvaluationController;
use App\Http\Controllers\Api\EvaluationCriterionController;
use App\Http\Controllers\Api\FinalDecisionController;
use App\Http\Controllers\Api\FindingController;
use App\Http\Controllers\Api\JobTypeController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PlagiarismCheckController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SubmissionController;
use App\Http\Controllers\Api\SubmissionDocumentController;
use App\Http\Controllers\Api\VerificationQueueController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function (): void {
    Route::get('/submissions', [SubmissionController::class, 'index']);
    Route::post('/submissions', [SubmissionController::class, 'store']);
    Route::get('/submissions/{id}', [SubmissionController::class, 'show']);
    Route::put('/submissions/{id}', [SubmissionController::class, 'update']);
    Route::get('/submissions/{id}/document-checklist', [SubmissionController::class, 'checklist']);
    Route::post('/submission-documents/{documentId}/versions', [SubmissionController::class, 'uploadVersion']);
    Route::get('/submission-documents/{documentId}/versions', [SubmissionController::class, 'versions']);
    Route::post('/submissions/{id}/documents', [SubmissionController::class, 'upload']);
    Route::get('/submissions/{id}/documents/{documentId}/download', [SubmissionController::class, 'download']);
    Route::post('/submissions/{id}/submit', [SubmissionController::class, 'submit']);
    Route::get('/submissions/{id}/status', [SubmissionController::class, 'status']);
    Route::put('/submissions/{id}/status', [SubmissionController::class, 'updateStatus']);
});

Route::get('/evaluation-criteria', [
    EvaluationCriterionController::class, 'index',
]);
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::get('/evaluation-criteria', [
    EvaluationCriterionController::class, 'index',
]);

Route::middleware('auth:api')->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::put('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::put('/notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id');
    Route::get('/reports/evaluations/export', [ReportController::class, 'export'])->middleware('throttle:6,1');
    Route::get('/contractor/dashboard', ContractorDashboardController::class);

    Route::get('/user', [AuthController::class, 'show']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::put('/user/password', [AuthController::class, 'password'])->middleware('throttle:6,1');

    Route::apiResource('contractors', ContractorController::class)->parameters(['contractors' => 'id'])->whereNumber('id');

    Route::put('/contractors/{id}/status', [ContractorController::class, 'status'])->whereNumber('id');

    Route::get('/contractor-categories', [ContractorController::class, 'categories']);

    Route::get('/evaluation-criteria', [
        EvaluationCriterionController::class, 'index',
    ]);

    Route::post('/evaluation-criteria', [
        EvaluationCriterionController::class, 'store',
    ]);

    Route::put('/evaluation-criteria/{id}', [
        EvaluationCriterionController::class, 'update',
    ]);

    Route::get('/job-types', [
        JobTypeController::class, 'index',
    ]);

    Route::post('/job-types', [
        JobTypeController::class, 'store',
    ]);

    Route::put('/job-types/{id}', [
        JobTypeController::class, 'update',
    ]);

    Route::get('/evaluation-templates', [
        ContractEvaluationTemplateController::class, 'index',
    ]);

    Route::post('/evaluation-templates', [
        ContractEvaluationTemplateController::class, 'store',
    ]);

    Route::get('/evaluation-templates/{id}', [
        ContractEvaluationTemplateController::class, 'show',
    ]);

    Route::put('/evaluation-templates/{id}/status', [
        ContractEvaluationTemplateController::class, 'status',
    ]);

    Route::get('/auditors', [
        AuditorController::class, 'index',
    ]);

    Route::post('/auditors', [
        AuditorController::class, 'store',
    ]);

    Route::get('/auditors/{id}', [
        AuditorController::class, 'show',
    ]);

    Route::put('/auditors/{id}', [
        AuditorController::class, 'update',
    ]);

    Route::put('/assignments/{id}', [
        AuditorAssignmentController::class, 'update',
    ]);

    Route::get('/verification/queue', [
        VerificationQueueController::class, 'index',
    ]);

    Route::post('/submissions/{id}/assignments', [
        AuditorAssignmentController::class, 'store',
    ]);

    Route::get('/assignments/me', [
        AuditorAssignmentController::class, 'indexMine',
    ]);

    Route::get('/evaluations/{id}', [
        EvaluationController::class, 'show',
    ]);

    Route::put('/evaluations/{id}/approve', [
        EvaluationController::class, 'approve',
    ]);

    Route::put('/evaluations/{id}/complete', [
        EvaluationController::class, 'completeManual',
    ]);

    Route::get('/submissions/{id}/evaluations', [
        EvaluationController::class, 'indexBySubmission',
    ]);

    Route::post('/submissions/{id}/findings', [
        FindingController::class, 'store',
    ]);

    Route::get('/submissions/{id}/findings', [
        FindingController::class, 'index',
    ]);

    Route::post('/submissions/{id}/evaluations/manual', [
        EvaluationController::class, 'storeManual',
    ]);

    Route::put('/evaluations/{id}', [
        EvaluationController::class, 'updateManual',
    ]);

    Route::get('/document-types', [
        DocumentTypeController::class, 'index',
    ]);

    Route::post('/document-types', [
        DocumentTypeController::class, 'store',
    ]);

    Route::put('/document-types/{id}', [
        DocumentTypeController::class, 'update',
    ]);

    Route::get('/job-types/{id}/document-requirements', [
        DocumentRequirementController::class, 'index',
    ]);

    Route::put('/job-types/{id}/document-requirements', [
        DocumentRequirementController::class, 'update',
    ]);

    Route::get('/audit-logs', [
        AuditController::class, 'logs',
    ]);

    Route::get('/audit/scoring/agreement-rate', [
        AuditController::class, 'agreementRate',
    ]);

    Route::get('/audit/scoring', [
        AuditController::class, 'scoring',
    ]);
    Route::post('/submissions/{id}/decision', [
        FinalDecisionController::class, 'store',
    ])->whereNumber('id');

    Route::get('/submissions/{id}/decision', [
        FinalDecisionController::class, 'show',
    ])->whereNumber('id');

    Route::get('/contractors/{id}/qualifications', [
        FinalDecisionController::class, 'qualifications',
    ])->whereNumber('id');

    Route::post('/submissions', [
        SubmissionController::class, 'store',
    ]);

    Route::get('/submissions', [
        SubmissionController::class, 'index',
    ]);

    Route::get('/submissions/{id}', [
        SubmissionController::class, 'show',
    ])->whereNumber('id');

    Route::put('/submissions/{id}', [
        SubmissionController::class, 'update',
    ])->whereNumber('id');

    Route::post('/submissions/{id}/documents', [
        SubmissionDocumentController::class, 'store',
    ])->whereNumber('id');

    Route::post('/submission-documents/{id}/versions', [
        SubmissionDocumentController::class, 'storeVersion',
    ])->whereNumber('id');

    Route::get('/submission-documents/{id}/versions', [
        SubmissionDocumentController::class, 'versions',
    ])->whereNumber('id');

    Route::get('/document-versions/{id}/download', [
        SubmissionDocumentController::class, 'download',
    ])->whereNumber('id');

    Route::get('/submissions/{id}/document-checklist', [
        SubmissionDocumentController::class, 'checklist',
    ])->whereNumber('id');

    Route::put('/submissions/{id}/submit', [
        SubmissionController::class, 'submit',
    ])->whereNumber('id');

    Route::get('/submissions/{id}/status-history', [
        SubmissionController::class, 'statusHistory',
    ])->whereNumber('id');

    Route::post('/plagiarism-checks', [
        PlagiarismCheckController::class, 'store',
    ]);

    Route::get('/plagiarism-checks/{id}', [
        PlagiarismCheckController::class, 'show',
    ])->whereNumber('id');

    Route::get('/submissions/{id}/plagiarism-checks', [
        PlagiarismCheckController::class, 'summary',
    ])->whereNumber('id');

    Route::post('/submissions/{id}/evaluations/ai', [
        EvaluationController::class, 'storeAi',
    ])->whereNumber('id');

    Route::put('/submission-documents/{id}/review', [
        SubmissionDocumentController::class, 'review',
    ])->whereNumber('id');

    Route::put('/submissions/{id}/request-revision', [
        SubmissionController::class, 'requestRevision',
    ])->whereNumber('id');
});
