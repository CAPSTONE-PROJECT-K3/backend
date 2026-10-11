
<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\EvaluationCriterionController;
use App\Http\Controllers\Api\JobTypeController;
use App\Http\Controllers\Api\EvaluationTemplateController;
use App\Http\Controllers\Api\SafetyPersonnelController;
use App\Http\Controllers\Api\PersonnelCertificationController;

Route::get('/evaluation-criteria', [
    EvaluationCriterionController::class, 'index'
]);

Route::post('/evaluation-criteria', [
    EvaluationCriterionController::class, 'store'
]);

Route::get('/evaluation-criteria/{criterion}', [
    EvaluationCriterionController::class, 'show'
]);

Route::patch('/evaluation-criteria/{criterion}', [
    EvaluationCriterionController::class, 'update'
]);

Route::get('/job-types', [
    JobTypeController::class, 'index'
]);

Route::post('/job-types', [
    JobTypeController::class, 'store'
]);

Route::get('/job-types/{jobType}', [
    JobTypeController::class, 'show'
]);

Route::patch('/job-types/{jobType}', [
    JobTypeController::class, 'update'
]);

Route::get('/evaluation-templates', [
    EvaluationTemplateController::class, 'index'
]);

Route::post('/evaluation-templates', [
    EvaluationTemplateController::class, 'store'
]);

Route::get('/evaluation-templates/{evaluationTemplate}', [
    EvaluationTemplateController::class, 'show'
]);

Route::patch('/evaluation-templates/{evaluationTemplate}', [
    EvaluationTemplateController::class, 'update'
]);

Route::patch('/evaluation-templates/{evaluationTemplate}/activate', [
    EvaluationTemplateController::class, 'activate'
]);

Route::patch('/evaluation-templates/{evaluationTemplate}/deactivate', [
    EvaluationTemplateController::class, 'deactivate'
]);

Route::get('/safety-personnel', [
    SafetyPersonnelController::class, 'index'
]);

Route::post('/safety-personnel', [
    SafetyPersonnelController::class, 'store'
]);

Route::get('/safety-personnel/{safetyPersonnel}', [
    SafetyPersonnelController::class, 'show'
]);

Route::patch('/safety-personnel/{safetyPersonnel}', [
    SafetyPersonnelController::class, 'update'
]);

Route::patch('/safety-personnel/{safetyPersonnel}/status', [
    SafetyPersonnelController::class, 'updateStatus'
]);

Route::get(
    '/safety-personnel/{safetyPersonnel}/certifications',
    [PersonnelCertificationController::class, 'index']
);

Route::post(
    '/safety-personnel/{safetyPersonnel}/certifications',
    [PersonnelCertificationController::class, 'store']
);

Route::get(
    '/safety-personnel/{safetyPersonnel}/certifications/{certification}',
    [PersonnelCertificationController::class, 'show']
);

Route::patch(
    '/safety-personnel/{safetyPersonnel}/certifications/{certification}',
    [PersonnelCertificationController::class, 'update']
);
