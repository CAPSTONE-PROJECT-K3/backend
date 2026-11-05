<?php

use App\Http\Controllers\Api\SubmissionController;
use App\Http\Controllers\Api\SubmissionDocumentController;
use Illuminate\Http\Request;

it('routes document operations through the stored document workflow', function (string $method, string $path, string $action) {
    $route = app('router')->getRoutes()->match(Request::create('/api/'.$path, $method));
    expect($route->getActionName())->toBe($action)
        ->and($route->gatherMiddleware())->toContain('auth:api');
})->with([
    ['POST', 'submissions/1/documents', SubmissionDocumentController::class.'@store'],
    ['POST', 'submission-documents/1/versions', SubmissionDocumentController::class.'@storeVersion'],
    ['GET', 'submission-documents/1/versions', SubmissionDocumentController::class.'@versions'],
    ['GET', 'submissions/1/document-checklist', SubmissionDocumentController::class.'@checklist'],
    ['POST', 'submissions/1/submit', SubmissionController::class.'@submit'],
    ['GET', 'submissions/1/status', SubmissionController::class.'@status'],
    ['GET', 'document-versions/1/download', SubmissionDocumentController::class.'@download'],
]);
