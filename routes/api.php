
<?php

use App\Http\Controllers\Api\AuditorAssignmentController;
use App\Http\Controllers\Api\AuditorController;
use App\Http\Controllers\Api\ContractEvaluationTemplateController;
use App\Http\Controllers\Api\EvaluationCriterionController;
use App\Http\Controllers\Api\JobTypeController;
use App\Http\Controllers\Api\VerificationQueueController;
use Illuminate\Support\Facades\Route;

Route::get('/evaluation-criteria', [
    EvaluationCriterionController::class, 'index',
]);

Route::post('/evaluation-criteria', [
    EvaluationCriterionController::class, 'store',
]);

Route::put('/evaluation-criteria/{criterion}', [
    EvaluationCriterionController::class, 'update',
]);

Route::get('/job-types', [
    JobTypeController::class, 'index',
]);

Route::post('/job-types', [
    JobTypeController::class, 'store',
]);

Route::put('/job-types/{jobType}', [
    JobTypeController::class, 'update',
]);

Route::get('/evaluation-templates', [
    ContractEvaluationTemplateController::class, 'index',
]);

Route::post('/evaluation-templates', [
    ContractEvaluationTemplateController::class, 'store',
]);

Route::get('/evaluation-templates/{evaluationTemplate}', [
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

Route::get('/auditors/{auditor}', [
    AuditorController::class, 'show',
]);

Route::put('/auditors/{auditor}', [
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
