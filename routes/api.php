
<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\EvaluationCriterionController;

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
