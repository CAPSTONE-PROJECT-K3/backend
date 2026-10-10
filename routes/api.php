
<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\EvaluationCriterionController;
use App\Http\Controllers\Api\JobTypeController;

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